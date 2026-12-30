<?php

namespace App\Finance;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * FIN-V5-29: each Finance account's own working workbooks. Every read and command runs as the current Finance member
 * (FinanceWorkspaceAccess, the account row locked) and sees only workbooks it created in its current department; any other
 * workbook is simply not found. The browser opens, edits and imports; the server keeps the accepted content privately
 * (FinanceWorkbookFiles) and the revision it is at. A save names the revision it started from: a newer stored revision
 * refuses it (FinanceWorkbookConflict) instead of overwriting another tab's or device's work. Nothing is kept in the browser.
 */
final class FinanceWorkbooks
{
    private const COLUMNS = ['id', 'title', 'source_format', 'revision', 'storage_key', 'size_bytes', 'sha256', 'sheet_count', 'active_sheet',
        'import_notes_json', 'macro_removed', 'created_at', 'updated_at'];

    public function __construct(private readonly FinanceWorkspaceAccess $access, private readonly FinanceWorkbookFiles $files) {}

    public static function enabled(): bool
    {
        return (bool) config('finance_workspace.enabled');
    }

    /** The member and their own workbooks, the most recently saved first. */
    public function index(Session $session): array
    {
        return $this->access->asMember($session, fn (object $viewer): array => ['viewer' => $viewer, 'workbooks' => $this->own($viewer)
            ->orderByDesc('updated_at')->orderByDesc('id')->limit((int) config('finance_workspace.max_workbooks'))->get(self::COLUMNS)
            ->map(fn (object $row): array => self::summary($row))->all()]);
    }

    /** A new workbook from {title, source, snapshot, notes?, sheet?, macro?}: a blank one or an import the browser read. */
    public function create(Session $session, array $input): array
    {
        $title = FinanceWorkbookSnapshot::title($input['title'] ?? null);
        $source = FinanceWorkbookSnapshot::source($input['source'] ?? null);
        $notes = FinanceWorkbookSnapshot::notes($input['notes'] ?? null);
        $snapshot = FinanceWorkbookSnapshot::check($input['snapshot'] ?? null);
        $sheet = FinanceWorkbookSnapshot::sheet($input['sheet'] ?? null, $snapshot['ids']);
        $macro = $source === 'xlsm' || ($input['macro'] ?? null) === '1';
        $file = $this->files->write($snapshot['json']);
        try {
            return $this->access->asMember($session, function (object $viewer) use ($title, $source, $notes, $snapshot, $sheet, $macro, $file): array {
                // The account row is locked by asMember, so two creations of one account cannot both pass the limit.
                if ($this->own($viewer)->count() >= (int) config('finance_workspace.max_workbooks')) {
                    throw ValidationException::withMessages(['title' => __('finance_workspace.errors.too_many', ['max' => (int) config('finance_workspace.max_workbooks')])]);
                }
                $now = $this->now();
                $id = (int) $this->database()->table('finance_workbooks')->insertGetId([
                    'department_id' => $viewer->department_id, 'owner_user_id' => $viewer->id, 'title' => $title, 'source_format' => $source,
                    'revision' => 1, 'storage_key' => $file['key'], 'size_bytes' => $file['size'], 'sha256' => $file['sha256'],
                    'sheet_count' => $snapshot['sheets'], 'active_sheet' => $sheet, 'import_notes_json' => $notes, 'macro_removed' => $macro ? 1 : 0,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->audit($viewer, 'created', $id, ['title' => $title, 'source' => $source, 'revision' => 1], $now);

                return self::summary($this->own($viewer)->where('id', $id)->first(self::COLUMNS));
            });
        } catch (Throwable $error) {
            $this->forget($file['key']);
            throw $error;
        }
    }

    /** @return array{workbook: array, snapshot: string} an own workbook and its stored snapshot text, read under a shared lock */
    public function open(Session $session, int $id): array
    {
        return $this->access->asMember($session, function (object $viewer) use ($id): array {
            $row = $this->own($viewer)->where('id', $id)->sharedLock()->first(self::COLUMNS) ?? throw self::missing();

            return ['workbook' => self::summary($row), 'snapshot' => $this->files->read($row->storage_key, $row->sha256, (int) $row->size_bytes)];
        });
    }

    /**
     * Saves {revision, snapshot, sheet?} over an own workbook still at that revision and returns its new summary. The same
     * content keeps the revision. The previous content file is removed only after the new one is committed.
     */
    public function save(Session $session, int $id, array $input): array
    {
        $base = $input['revision'] ?? null;
        if ((! is_string($base) && ! is_int($base)) || preg_match('/\A[1-9][0-9]{0,8}\z/', (string) $base) !== 1) {
            throw ValidationException::withMessages(['revision' => __('finance_workspace.errors.revision_invalid')]);
        }
        $base = (int) $base;
        $snapshot = FinanceWorkbookSnapshot::check($input['snapshot'] ?? null);
        $sheet = FinanceWorkbookSnapshot::sheet($input['sheet'] ?? null, $snapshot['ids']);
        $file = $this->files->write($snapshot['json']);
        try {
            $result = $this->access->asMember($session, function (object $viewer) use ($id, $base, $snapshot, $sheet, $file): array {
                $row = $this->own($viewer)->where('id', $id)->lockForUpdate()->first(self::COLUMNS) ?? throw self::missing();
                if ((int) $row->revision !== $base) {
                    throw new FinanceWorkbookConflict((int) $row->revision, self::instant($row->updated_at));
                }
                $table = $this->database()->table('finance_workbooks')->where('id', $row->id);
                if (hash_equals($row->sha256, $file['sha256'])) {
                    if ($sheet !== null && $sheet !== $row->active_sheet) {
                        $table->update(['active_sheet' => $sheet]);
                    }

                    return ['unused' => $file['key'], 'summary' => self::summary($this->own($viewer)->where('id', $id)->first(self::COLUMNS))];
                }
                $table->update(['revision' => $base + 1, 'storage_key' => $file['key'], 'size_bytes' => $file['size'], 'sha256' => $file['sha256'],
                    'sheet_count' => $snapshot['sheets'], 'active_sheet' => $sheet, 'updated_at' => $this->now()]);

                return ['unused' => $row->storage_key, 'summary' => self::summary($this->own($viewer)->where('id', $id)->first(self::COLUMNS))];
            });
        } catch (Throwable $error) {
            $this->forget($file['key']);
            throw $error;
        }
        $this->forget($result['unused']);

        return $result['summary'];
    }

    public function rename(Session $session, int $id, mixed $title): array
    {
        $title = FinanceWorkbookSnapshot::title($title);

        return $this->access->asMember($session, function (object $viewer) use ($id, $title): array {
            $row = $this->own($viewer)->where('id', $id)->lockForUpdate()->first(self::COLUMNS) ?? throw self::missing();
            if ($row->title !== $title) {
                $this->database()->table('finance_workbooks')->where('id', $row->id)->update(['title' => $title]);
                $this->audit($viewer, 'renamed', (int) $row->id, ['title' => $title], $this->now(), ['title' => $row->title]);
            }

            return self::summary($this->own($viewer)->where('id', $id)->first(self::COLUMNS));
        });
    }

    /** What the browser may know of one workbook: never its storage key or hash. */
    public static function summary(object $row): array
    {
        return ['id' => (int) $row->id, 'title' => (string) $row->title, 'source' => (string) $row->source_format, 'revision' => (int) $row->revision,
            'size' => (int) $row->size_bytes, 'sheets' => (int) $row->sheet_count, 'sheet' => $row->active_sheet, 'macro' => (int) $row->macro_removed === 1,
            'notes' => $row->import_notes_json === null ? [] : json_decode($row->import_notes_json, true, 4, JSON_THROW_ON_ERROR),
            'created_at' => self::instant($row->created_at), 'updated_at' => self::instant($row->updated_at)];
    }

    /** A stored UTC instant as ISO 8601 for the browser to show in local time. */
    public static function instant(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }

    /** The member's own workbooks in their current department. */
    private function own(object $viewer): Builder
    {
        return $this->database()->table('finance_workbooks')->where('owner_user_id', $viewer->id)->where('department_id', $viewer->department_id);
    }

    private static function missing(): AuthorizationException
    {
        return new AuthorizationException(__('finance_workspace.errors.not_found'), 404);
    }

    /** Removes a content file no row points to; a failure is logged and never undoes the committed command. */
    private function forget(string $key): void
    {
        try {
            $this->files->discard($key);
        } catch (Throwable $error) {
            Log::warning('finance_workbook_file_not_removed', ['exception' => $error::class]);
        }
    }

    private function audit(object $viewer, string $event, int $id, array $after, string $now, ?array $before = null): void
    {
        $this->database()->table('audit_events')->insert([
            'event_type' => 'finance_workbook.'.$event, 'actor_user_id' => $viewer->id, 'actor_role_id' => $viewer->role_id, 'actor_department_id' => $viewer->department_id,
            'subject_type' => 'finance_workbook', 'subject_id' => $id, 'department_id' => $viewer->department_id,
            'before_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'result' => 'success', 'occurred_at' => $now,
        ]);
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
