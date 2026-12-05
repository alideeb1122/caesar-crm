<?php

namespace App\DepartmentFiles;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * FIN-WORKSPACE administrative files: simple folders (a root folder and one level of subfolders), files with immutable
 * versions, and their reads. Every command and read goes through DepartmentFileAccess; a version becomes usable only after
 * DepartmentFileScans records a clean verdict, or, under the Staging exception only, when it was stored unscanned
 * (DepartmentFileReadiness). Bytes are validated and staged before the transaction and removed again if the transaction
 * fails, so a refused or failed save never leaves an orphan row or file.
 */
final class DepartmentFiles
{
    public const PER_PAGE = 25;

    public const BLANK = ['docx' => DepartmentFileIntake::DOCX, 'xlsx' => DepartmentFileIntake::XLSX];

    private const VERSION_COLUMNS = ['v.id', 'v.department_file_id', 'v.version_number', 'v.source', 'v.original_name', 'v.mime_type', 'v.size_bytes',
        'v.scan_status', 'v.scanned_at', 'v.unscanned_at', 'v.created_at', 'v.created_by_user_id', 'u.display_name_ar as creator_name_ar', 'u.display_name_en as creator_name_en'];

    public function __construct(
        private readonly DepartmentFileAccess $access,
        private readonly DepartmentFileIntake $intake,
        private readonly DepartmentFileReadiness $readiness,
    ) {}

    /** Whether new versions are stored unscanned and usable now (the Staging exception); screens and messages say so. */
    public function unscannedMode(): bool
    {
        return $this->readiness->unscannedActive();
    }

    /** The viewer's folders, the selected folder and its files (or the latest visible files when none is selected). */
    public function workspace(Session $session, ?int $folderId, int $page): array
    {
        return $this->access->asStaff($session, function (object $viewer) use ($folderId, $page): array {
            $folders = $this->access->visibleFolders($this->database()->table('department_file_folders as d'), $viewer)
                ->join('users as o', 'o.id', '=', 'd.owner_user_id')
                ->orderBy('o.id')->orderBy('d.parent_key')->orderBy('d.name')->orderBy('d.id')
                ->get(['d.id', 'd.parent_id', 'd.name', 'd.owner_user_id', 'o.display_name_ar as owner_name_ar', 'o.display_name_en as owner_name_en']);
            $current = $folderId === null ? null : $folders->firstWhere('id', $folderId);
            if ($folderId !== null && $current === null) {
                return ['viewer' => $viewer, 'missing' => true];
            }
            $files = $this->withState($this->files($this->access->visibleFiles($this->database()->table('department_files as f'), $viewer))
                ->when($current !== null, fn (Builder $query) => $query->where('f.folder_id', $current->id))
                ->paginate(self::PER_PAGE, ['*'], 'page', $page));

            return ['viewer' => $viewer, 'missing' => false, 'folders' => $folders, 'current' => $current, 'files' => $files];
        });
    }

    /** A folder of the viewer's own, at the root or directly under another root folder of theirs. */
    public function createFolder(Session $session, array $input): int
    {
        $data = Validator::make($input, ['name' => ['required', 'string', 'max:120'], 'parent_id' => ['nullable', 'integer', 'min:1']], [], [
            'name' => __('department_files.folder_name'), 'parent_id' => __('department_files.parent'),
        ])->validate();
        $name = $this->clean($data['name'], 'name', 'department_files.folder_name');

        try {
            return $this->access->asStaff($session, function (object $viewer) use ($name, $data): int {
                $database = $this->database();
                $parent = null;
                if (($data['parent_id'] ?? null) !== null) {
                    $parent = DepartmentFileAccess::withoutFinanceDailyFolders($database->table('department_file_folders as d'), 'd')->where('d.id', (int) $data['parent_id'])
                        ->where('d.department_id', $viewer->department_id)->where('d.owner_user_id', $viewer->id)->lockForUpdate()->first(['d.id', 'd.parent_id']);
                    if ($parent === null || $parent->parent_id !== null) {
                        throw ValidationException::withMessages(['parent_id' => __('department_files.parent_invalid')]);
                    }
                }
                $now = $this->now();
                $id = (int) $database->table('department_file_folders')->insertGetId([
                    'department_id' => $viewer->department_id, 'owner_user_id' => $viewer->id, 'parent_id' => $parent?->id, 'name' => $name,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $database->table('audit_events')->insert([
                    'event_type' => 'department_file.folder_created', 'actor_user_id' => $viewer->id, 'actor_role_id' => $viewer->role_id,
                    'actor_department_id' => $viewer->department_id, 'subject_type' => 'department_file_folder', 'subject_id' => $id, 'department_id' => $viewer->department_id,
                    'after_json' => json_encode(['name' => $name, 'parent_id' => $parent?->id], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'result' => 'success', 'occurred_at' => $now,
                ]);

                return $id;
            });
        } catch (QueryException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062 && str_contains($error->getMessage(), 'department_file_folders_name_unique')) {
                throw ValidationException::withMessages(['name' => __('department_files.folder_duplicate')]);
            }
            throw $error;
        }
    }

    /** A new file in one of the viewer's own folders, from an upload; its first version waits for the scan. */
    public function upload(Session $session, array $input, mixed $file): int
    {
        $data = $this->fileInput($input);
        $inspected = $this->intake->inspectUpload($file);

        return $this->store($session, $data, $inspected, 'upload');
    }

    /** A new blank DOCX/XLSX in one of the viewer's own folders, for editing in ONLYOFFICE; it also waits for the scan. */
    public function createBlank(Session $session, array $input): int
    {
        $data = $this->fileInput($input, true);
        $mime = self::BLANK[$data['kind']];
        $path = $this->intake->blank($mime);
        try {
            $inspected = $this->intake->inspectPath($path, $data['title'].'.'.$data['kind'], $mime)
                ?? throw new RuntimeException('The blank office template failed its own type check.');

            return $this->store($session, $data, $inspected, 'blank');
        } finally {
            @unlink($path);
        }
    }

    /** A new version of the viewer's own file from an upload of the same kind; the current version stays until it is clean. */
    public function uploadVersion(Session $session, int $fileId, mixed $file): int
    {
        $inspected = $this->intake->inspectUpload($file);
        $key = $this->intake->stage($inspected);
        try {
            return $this->access->asStaff($session, function (object $viewer) use ($fileId, $inspected, $key): int {
                $row = $this->access->visibleFiles($this->database()->table('department_files as f'), $viewer)->where('f.id', $fileId)->lockForUpdate()->first(['f.*']);
                if ($row === null) {
                    throw new NotFoundHttpException;
                }
                $this->access->change($viewer, $row);
                $latest = $this->database()->table('department_file_versions')->where('department_file_id', $fileId)->orderByDesc('version_number')->first(['version_number', 'mime_type']);
                if ($latest->mime_type !== $inspected['mime_type']) {
                    throw ValidationException::withMessages(['file' => __('department_files.version_kind')]);
                }

                return $this->addVersion($viewer, $row, (int) $latest->version_number + 1, $inspected, $key, 'upload', null);
            });
        } catch (Throwable $error) {
            $this->intake->discardAfterFailure($key, $error);
        }
    }

    /**
     * One visible file with all its versions; null when it does not exist or is out of scope. For the creator, the newest
     * version (the only one the editor may open) and the last editor session that ended without a save are named too.
     */
    public function detail(Session $session, int $fileId): ?array
    {
        return $this->access->asStaff($session, function (object $viewer) use ($fileId): ?array {
            $file = $this->files($this->access->visibleFiles($this->database()->table('department_files as f'), $viewer))->where('f.id', $fileId)->first();
            if ($file === null) {
                return null;
            }
            $this->state($file);
            $versions = $this->versions($fileId);
            $canChange = $this->access->canChange($viewer, $file);
            $edit = $canChange ? $this->database()->table('department_file_edit_sessions')->where('department_file_id', $fileId)->where('state', '<>', 'active')
                ->orderByDesc('id')->first(['state', 'safe_error_code', 'closed_at']) : null;

            return ['file' => $file, 'versions' => $versions, 'canChange' => $canChange, 'viewer' => $viewer, 'latest' => $versions[0] ?? null,
                'lastEditFailure' => $edit !== null && $edit->state === 'failed' ? $edit : null];
        });
    }

    /**
     * One usable, intact version of a visible file for download, after recording the access; null otherwise. A version that
     * still waits for its scan (outside the Staging exception), was rejected or whose stored copy no longer matches its hash
     * is never served. The result says when the version is unscanned.
     */
    public function download(Session $session, int $fileId, int $versionId): ?object
    {
        return $this->access->asStaff($session, fn (object $viewer): ?object => $this->servable(
            $this->access->visibleFiles($this->database()->table('department_files as f'), $viewer)->where('f.id', $fileId), $versionId, $viewer));
    }

    /**
     * The Owner's company view: every file, newest first within each department's display order, optionally narrowed to one
     * department and one creator. The filter choices list only departments and creators that have files.
     */
    public function ownerOverview(Session $session, int $page, ?int $departmentId = null, ?int $creatorId = null): array
    {
        return $this->access->asOwner($session, function () use ($page, $departmentId, $creatorId): array {
            $files = $this->withState($this->files(DepartmentFileAccess::withoutFinanceDaily($this->database()->table('department_files as f'), 'f'))
                ->join('departments as dep', 'dep.id', '=', 'f.department_id')->addSelect(['dep.name_ar as department_name_ar', 'dep.name_en as department_name_en'])
                ->when($departmentId !== null, fn (Builder $query) => $query->where('f.department_id', $departmentId))
                ->when($creatorId !== null, fn (Builder $query) => $query->where('f.owner_user_id', $creatorId))
                ->reorder()->orderBy('dep.display_order')->orderBy('dep.id')->orderByDesc('f.updated_at')->orderByDesc('f.id')
                ->paginate(self::PER_PAGE, ['*'], 'page', $page));
            $departments = $this->database()->table('departments as dep')->whereExists(fn (Builder $query) => DepartmentFileAccess::withoutFinanceDaily($query->from('department_files as df'), 'df')
                ->whereColumn('df.department_id', 'dep.id'))
                ->orderBy('dep.display_order')->orderBy('dep.id')->get(['dep.id', 'dep.name_ar', 'dep.name_en']);
            $creators = $this->database()->table('users as u')->whereExists(fn (Builder $query) => DepartmentFileAccess::withoutFinanceDaily($query->from('department_files as df'), 'df')
                ->whereColumn('df.owner_user_id', 'u.id')->when($departmentId !== null, fn (Builder $inner) => $inner->where('df.department_id', $departmentId)))
                ->orderBy('u.display_name_ar')->orderBy('u.id')->get(['u.id', 'u.display_name_ar', 'u.display_name_en']);

            return ['files' => $files, 'departments' => $departments, 'creators' => $creators];
        });
    }

    /** One file for the Owner with versions and its audit history; null when unknown. */
    public function ownerDetail(Session $session, int $fileId): ?array
    {
        return $this->access->asOwner($session, function () use ($fileId): ?array {
            $file = $this->files(DepartmentFileAccess::withoutFinanceDaily($this->database()->table('department_files as f'), 'f'))->join('departments as dep', 'dep.id', '=', 'f.department_id')
                ->addSelect(['dep.name_ar as department_name_ar', 'dep.name_en as department_name_en'])->where('f.id', $fileId)->first();
            if ($file === null) {
                return null;
            }
            $this->state($file);
            $audit = $this->database()->table('audit_events as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_user_id')
                ->where('a.subject_type', DepartmentFileAudit::SUBJECT)->where('a.subject_id', $fileId)
                ->orderByDesc('a.occurred_at')->orderByDesc('a.id')->limit(200)
                ->get(['a.id', 'a.event_type', 'a.occurred_at', 'a.after_json', 'u.display_name_ar as actor_name_ar', 'u.display_name_en as actor_name_en']);

            return ['file' => $file, 'versions' => $this->versions($fileId), 'audit' => $audit];
        });
    }

    public function ownerDownload(Session $session, int $fileId, int $versionId): ?object
    {
        return $this->access->asOwner($session, fn (object $owner): ?object => $this->servable(
            DepartmentFileAccess::withoutFinanceDaily($this->database()->table('department_files as f'), 'f')->where('f.id', $fileId), $versionId, $owner));
    }

    /** The shared write after validation and staging: file, version 1 and audit in one transaction. */
    private function store(Session $session, array $data, array $inspected, string $source): int
    {
        $key = $this->intake->stage($inspected);
        try {
            return $this->access->asStaff($session, function (object $viewer) use ($data, $inspected, $key, $source): int {
                $database = $this->database();
                $folder = DepartmentFileAccess::withoutFinanceDailyFolders($database->table('department_file_folders as d'), 'd')->where('d.id', $data['folder_id'])
                    ->where('d.department_id', $viewer->department_id)->where('d.owner_user_id', $viewer->id)->sharedLock()->first(['d.id']);
                if ($folder === null) {
                    throw ValidationException::withMessages(['folder_id' => __('department_files.folder_invalid')]);
                }
                $now = $this->now();
                // Without a typed title the file is named after the uploaded file, without its extension.
                $data['title'] ??= mb_substr(pathinfo($inspected['original_name'], PATHINFO_FILENAME) ?: $inspected['original_name'], 0, 190, 'UTF-8');
                $id = (int) $database->table('department_files')->insertGetId([
                    'department_id' => $viewer->department_id, 'owner_user_id' => $viewer->id, 'folder_id' => $folder->id, 'title' => $data['title'],
                    'creator_role_key' => $viewer->role, 'current_version_id' => null, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $row = $database->table('department_files')->where('id', $id)->first();
                DepartmentFileAudit::record($viewer, 'created', $id, $viewer->department_id, ['title' => $data['title'], 'folder_id' => (int) $folder->id, 'source' => $source], $now);
                $this->addVersion($viewer, $row, 1, $inspected, $key, $source, null);

                return $id;
            });
        } catch (Throwable $error) {
            $this->intake->discardAfterFailure($key, $error);
        }
    }

    /**
     * Inserts one pending_scan version of a locked file and its audit row; returns the version ID. Under the active Staging
     * exception the version is marked unscanned at its creation (never later), which is what makes it usable before a scan.
     */
    public function addVersion(object $actor, object $file, int $number, array $inspected, string $key, string $source, ?int $sessionId): int
    {
        $database = $this->database();
        $now = $this->now();
        $unscanned = $this->readiness->unscannedActive();
        $id = (int) $database->table('department_file_versions')->insertGetId([
            'department_file_id' => $file->id, 'version_number' => $number, 'created_by_user_id' => $actor->id, 'source' => $source, 'edit_session_id' => $sessionId,
            'storage_key' => $key, 'original_name' => $inspected['original_name'], 'mime_type' => $inspected['mime_type'], 'size_bytes' => $inspected['size_bytes'],
            'sha256' => $inspected['sha256'], 'scan_status' => 'pending_scan', 'scanned_at' => null, 'unscanned_at' => $unscanned ? $now : null, 'created_at' => $now,
        ]);
        $database->table('department_files')->where('id', $file->id)->update(['updated_at' => $now]);
        DepartmentFileAudit::record($actor, 'version_added', (int) $file->id, (int) $file->department_id, [
            'version' => $number, 'source' => $source, 'name' => $inspected['original_name'], 'size_bytes' => $inspected['size_bytes'], 'sha256' => $inspected['sha256'],
            ...($unscanned ? ['unscanned' => true] : []),
        ], $now);

        return $id;
    }

    private function servable(Builder $file, int $versionId, object $actor): ?object
    {
        $row = $file->first(['f.id', 'f.department_id', 'f.owner_user_id']);
        $version = $row === null ? null : $this->readiness->whereUsable($this->database()->table('department_file_versions as v'), 'v')->where('v.department_file_id', $row->id)
            ->where('v.id', $versionId)->first(['v.id', 'v.version_number', 'v.storage_key', 'v.original_name', 'v.mime_type', 'v.size_bytes', 'v.sha256', 'v.scan_status', 'v.unscanned_at']);
        if ($version === null || ! $this->intake->intact($version)) {
            return null;
        }
        $unscanned = $this->readiness->unscanned($version);
        DepartmentFileAudit::record($actor, 'downloaded', (int) $row->id, (int) $row->department_id, ['version' => (int) $version->version_number,
            ...($unscanned ? ['unscanned' => true] : [])], $this->now());
        $version->path = $this->intake->path($version->storage_key);
        $version->unscanned = $unscanned;
        unset($version->storage_key, $version->sha256, $version->scan_status, $version->unscanned_at);

        return $version;
    }

    /**
     * File list columns with the creator, the folder, the current clean version (scanner-owned), the newest usable version
     * and the latest version; pending_versions counts versions still waiting for a scan. Never a storage key.
     */
    private function files(Builder $files): Builder
    {
        return $files->join('users as c', 'c.id', '=', 'f.owner_user_id')->join('department_file_folders as fo', 'fo.id', '=', 'f.folder_id')
            ->leftJoin('department_file_versions as cv', 'cv.id', '=', 'f.current_version_id')
            ->select(['f.id', 'f.department_id', 'f.owner_user_id', 'f.folder_id', 'f.title', 'f.creator_role_key', 'f.created_at', 'f.updated_at', 'f.current_version_id',
                'c.display_name_ar as owner_name_ar', 'c.display_name_en as owner_name_en', 'fo.name as folder_name',
                'cv.version_number as current_version_number', 'cv.mime_type as current_mime_type'])
            ->selectSub(fn (Builder $query) => $query->from('department_file_versions as lv')->whereColumn('lv.department_file_id', 'f.id')->selectRaw('MAX(lv.version_number)'), 'latest_version_number')
            ->selectSub(fn (Builder $query) => $this->readiness->whereUsable($query->from('department_file_versions as uv'), 'uv')->whereColumn('uv.department_file_id', 'f.id')
                ->selectRaw('MAX(uv.version_number)'), 'usable_version_number')
            ->selectSub(fn (Builder $query) => $query->from('department_file_versions as pv')->whereColumn('pv.department_file_id', 'f.id')->where('pv.scan_status', 'pending_scan')
                ->when($this->readiness->unscannedActive(), fn (Builder $waiting) => $waiting->whereNull('pv.unscanned_at'))->selectRaw('COUNT(*)'), 'pending_versions')
            ->orderByDesc('f.updated_at')->orderByDesc('f.id');
    }

    /** Every version, newest first, each with its display state (available, unscanned, pending_scan or rejected). */
    private function versions(int $fileId): array
    {
        return $this->database()->table('department_file_versions as v')->join('users as u', 'u.id', '=', 'v.created_by_user_id')
            ->where('v.department_file_id', $fileId)->orderByDesc('v.version_number')->get(self::VERSION_COLUMNS)
            ->each(fn (object $version) => $version->state = $this->readiness->state($version))->all();
    }

    private function withState(LengthAwarePaginator $files): LengthAwarePaginator
    {
        $files->getCollection()->each(fn (object $file) => $this->state($file));

        return $files;
    }

    /**
     * A file row's display state from its newest usable version: available when that is the clean current version, unscanned
     * when it is newer than any clean one (Staging exception), else pending_scan while a version waits, or none.
     */
    private function state(object $file): void
    {
        $usable = $file->usable_version_number === null ? null : (int) $file->usable_version_number;
        $file->state = match (true) {
            $usable !== null && $usable === (int) $file->current_version_number => 'available',
            $usable !== null => 'unscanned',
            (int) $file->pending_versions > 0 => 'pending_scan',
            default => 'none',
        };
    }

    private function fileInput(array $input, bool $blank = false): array
    {
        $rules = ['folder_id' => ['required', 'integer', 'min:1'], 'title' => [$blank ? 'required' : 'nullable', 'string', 'max:190']];
        if ($blank) {
            $rules['kind'] = ['required', 'string', 'in:'.implode(',', array_keys(self::BLANK))];
        }
        $data = Validator::make($input, $rules, [], [
            'folder_id' => __('department_files.folder'), 'title' => __('department_files.title_field'), 'kind' => __('department_files.kind'),
        ])->validate();
        $data['folder_id'] = (int) $data['folder_id'];
        $data['title'] = ($data['title'] ?? null) === null ? null : $this->clean($data['title'], 'title', 'department_files.title_field');

        return $data;
    }

    private function clean(string $value, string $field, string $label): string
    {
        $value = preg_replace('/[\p{C}]+/u', ' ', $value);
        $value = is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value)) : '';
        if ($value === '') {
            throw ValidationException::withMessages([$field => __('validation.required', ['attribute' => __($label)])]);
        }

        return $value;
    }

    private function now(): string
    {
        return $this->database()->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
    }

    private function database(): ConnectionInterface
    {
        return DB::connection('mariadb');
    }
}
