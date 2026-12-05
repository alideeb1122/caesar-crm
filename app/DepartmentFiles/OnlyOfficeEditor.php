<?php

namespace App\DepartmentFiles;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * FIN-WORKSPACE ONLYOFFICE editing (D-210), off unless configured with an HTTPS server URL and a JWT secret after the live
 * check. Only the file's creator, still a current member of its department, opens the editor, and only on the file's newest version once
 * it is usable (clean, or unscanned under the Staging exception of D-282). The Document Server reaches CRM through signed
 * URLs bound to one editor session; every fetch and callback is JWT-verified, from the body or either supported header, and
 * rechecks the opener's account, file scope and session state. CRM saves on close (status 2), at most one version per
 * session, and only when the session's base is still the newest version; a save that is not stored is never acknowledged.
 */
final class OnlyOfficeEditor
{
    /**
     * Prefixes every document key CRM hands to the shared Document Server, so CRM keys can never meet another application's
     * keys (the legacy attendance keys start with "af") on the same server.
     */
    public const KEY_PREFIX = 'crm-df-';

    private const TYPES = [
        DepartmentFileIntake::DOCX => ['docx', 'word'], DepartmentFileIntake::XLSX => ['xlsx', 'cell'], DepartmentFileIntake::PPTX => ['pptx', 'slide'],
    ];

    public function __construct(
        private readonly DepartmentFileAccess $access,
        private readonly DepartmentFileIntake $intake,
        private readonly DepartmentFiles $files,
        private readonly DepartmentFileReadiness $readiness,
    ) {}

    public function enabled(): bool
    {
        $server = config('department_files.onlyoffice.server_url');
        $secret = config('department_files.onlyoffice.jwt_secret');

        return config('department_files.onlyoffice.enabled') === true && is_string($server) && parse_url($server, PHP_URL_SCHEME) === 'https'
            && is_string(parse_url($server, PHP_URL_HOST)) && parse_url($server, PHP_URL_USER) === null && is_string($secret) && strlen($secret) >= 32;
    }

    public function supports(?string $mime): bool
    {
        return $this->enabled() && isset(self::TYPES[$mime]);
    }

    /**
     * The signed editor configuration for the creator's own newest usable version, joining an open session of it. With
     * $financeDaily the file is a Finance comprehensive report (FIN-DAILY-REPORT): any current Finance member opens it, and a
     * member joins the session another member already opened (the same document key, so the Document Server co-edits and
     * saves once on close) instead of replacing it, which would refuse the first member's save as stale.
     */
    public function open(Session $session, int $fileId, string $locale, bool $financeDaily = false): array
    {
        if (! $this->enabled()) {
            throw new AuthorizationException(__('department_files.editor_unavailable'));
        }

        return $this->access->asStaff($session, function (object $viewer) use ($fileId, $locale, $financeDaily): array {
            $database = DB::connection('mariadb');
            $scope = $financeDaily ? $this->access->financeDailyFiles($database->table('department_files as f'), $viewer)
                : $this->access->visibleFiles($database->table('department_files as f'), $viewer);
            $file = $scope->where('f.id', $fileId)->lockForUpdate()->first(['f.*']);
            if ($file === null) {
                throw new NotFoundHttpException;
            }
            $this->access->change($viewer, $file);
            // The newest version only: editing an older one while a newer upload waits would let the save replace it.
            $version = $database->table('department_file_versions')->where('department_file_id', $file->id)->orderByDesc('version_number')->first();
            if ($version === null || ! isset(self::TYPES[$version->mime_type]) || ! $this->readiness->usable($version) || ! $this->intake->intact($version)) {
                throw new AuthorizationException(__('department_files.editor_not_ready'));
            }
            $minutes = (int) config('department_files.onlyoffice.session_minutes');
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now, UTC_TIMESTAMP(6) + INTERVAL ? MINUTE AS until', [$minutes]);
            $open = $database->table('department_file_edit_sessions')->where('department_file_id', $file->id)->where('state', 'active')->lockForUpdate()->first();
            if ($open !== null && ((int) $open->base_version_id !== (int) $version->id || ((int) $open->opened_by_user_id !== $viewer->id && ! $financeDaily)
                || $open->expires_at <= $now->now)) {
                $database->table('department_file_edit_sessions')->where('id', $open->id)->update(['state' => 'closed', 'closed_at' => $now->now, 'safe_error_code' => 'replaced']);
                $open = null;
            }
            if ($open === null) {
                $id = (int) $database->table('department_file_edit_sessions')->insertGetId([
                    'department_file_id' => $file->id, 'base_version_id' => $version->id, 'opened_by_user_id' => $viewer->id,
                    'document_key' => bin2hex(random_bytes(20)), 'state' => 'active', 'opened_at' => $now->now, 'expires_at' => $now->until,
                ]);
                $open = $database->table('department_file_edit_sessions')->where('id', $id)->first();
                DepartmentFileAudit::record($viewer, 'editor_opened', (int) $file->id, (int) $file->department_id, ['version' => (int) $version->version_number], $now->now);
            } else {
                $database->table('department_file_edit_sessions')->where('id', $open->id)->update(['expires_at' => $now->until]);
            }
            $user = $database->table('users')->where('id', $viewer->id)->first(['display_name_ar', 'display_name_en']);
            [$extension, $type] = self::TYPES[$version->mime_type];
            $config = [
                'documentType' => $type,
                'document' => [
                    'fileType' => $extension, 'key' => self::KEY_PREFIX.$open->document_key, 'title' => $file->title.'.'.$extension,
                    'url' => URL::temporarySignedRoute('department-files.onlyoffice.document', now()->addMinutes(max(1, (int) config('department_files.onlyoffice.source_minutes', 10))), ['session' => $open->id]),
                    'permissions' => ['edit' => true, 'download' => true, 'print' => true, 'comment' => false, 'review' => false],
                ],
                'editorConfig' => [
                    'mode' => 'edit', 'lang' => $locale,
                    'callbackUrl' => URL::temporarySignedRoute('department-files.onlyoffice.callback', now()->addMinutes($minutes)->addDay(), ['session' => $open->id]),
                    'user' => ['id' => (string) $viewer->id, 'name' => ($locale === 'ar' ? $user->display_name_ar : $user->display_name_en) ?: $user->display_name_ar],
                    // Save on close (status 2) only; no force save, so no intermediate version is ever written.
                    'customization' => ['forcesave' => false],
                ],
            ];
            $config['token'] = OnlyOfficeJwt::encode($config, $this->secret());

            return ['config' => $config, 'api' => $this->api(), 'file' => $file, 'version' => $version, 'unscanned' => $this->readiness->unscanned($version)];
        });
    }

    /**
     * A signed read-only configuration for one version the caller has already authorized and proven usable and intact
     * (FIN-DAILY-REPORT Owner and history view). The token fixes mode "view" and edit off, there is no callback, so the
     * Document Server cannot save anything, and the key is CRM's own, derived from the version and its hash: separate from
     * every edit session's key, stable for caching, and different for every version.
     */
    public function viewConfig(object $version, string $title, string $locale, string $userId, string $userName): array
    {
        if (! $this->enabled() || ! isset(self::TYPES[$version->mime_type])) {
            throw new AuthorizationException(__('department_files.editor_unavailable'));
        }
        [$extension, $type] = self::TYPES[$version->mime_type];
        $config = [
            'documentType' => $type,
            'document' => [
                'fileType' => $extension, 'title' => $title.'.'.$extension,
                'key' => self::KEY_PREFIX.substr(hash_hmac('sha256', 'view:'.$version->id.':'.$version->sha256, $this->secret()), 0, 40),
                'url' => URL::temporarySignedRoute('department-files.onlyoffice.view', now()->addMinutes(max(1, (int) config('department_files.onlyoffice.source_minutes', 10))), ['version' => $version->id]),
                'permissions' => ['edit' => false, 'download' => true, 'print' => true, 'comment' => false, 'review' => false],
            ],
            'editorConfig' => ['mode' => 'view', 'lang' => $locale, 'user' => ['id' => $userId, 'name' => $userName]],
        ];
        $config['token'] = OnlyOfficeJwt::encode($config, $this->secret());

        return ['config' => $config, 'api' => $this->api()];
    }

    /**
     * The bytes of a read-only view for the Document Server: the signed URL (version-bound, short-lived) and the header token
     * are both required, and the version must still be usable and intact now.
     */
    public function viewDocument(int $versionId, array $headers, string $path): ?object
    {
        $token = $this->enabled() ? OnlyOfficeJwt::fromHeaders($headers, $this->secret()) : null;
        $signed = $token === null ? null : ($token['url'] ?? null);
        if ($token === null || ($signed !== null && (! is_string($signed) || parse_url($signed, PHP_URL_PATH) !== $path))) {
            return null;
        }
        $version = DB::connection('mariadb')->table('department_file_versions')->where('id', $versionId)->first();

        return $version !== null && isset(self::TYPES[$version->mime_type]) && $this->readiness->usable($version) && $this->intake->intact($version)
            ? (object) ['path' => $this->intake->path($version->storage_key), 'name' => $version->original_name, 'mime_type' => $version->mime_type] : null;
    }

    private function api(): string
    {
        return rtrim((string) config('department_files.onlyoffice.server_url'), '/').'/web-apps/apps/api/documents/api.js';
    }

    /**
     * The base version's private path for the Document Server fetch, or null when the call, session or scope is not valid now.
     * The header token is required; a URL it names must be this session's document path.
     */
    public function document(int $sessionId, array $headers, string $path): ?object
    {
        $token = $this->enabled() ? OnlyOfficeJwt::fromHeaders($headers, $this->secret()) : null;
        $signed = $token === null ? null : ($token['url'] ?? null);
        if ($token === null || ($signed !== null && (! is_string($signed) || parse_url($signed, PHP_URL_PATH) !== $path))) {
            return null;
        }
        $opener = DB::connection('mariadb')->table('department_file_edit_sessions')->where('id', $sessionId)->value('opened_by_user_id');
        try {
            return $opener === null ? null : $this->access->asAccount((int) $opener, function (object $viewer) use ($sessionId): ?object {
                [$file, $edit] = $this->locked($sessionId);
                $database = DB::connection('mariadb');
                if ($edit === null || $edit->state !== 'active' || $edit->expires_at <= $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now
                    || ! $this->access->canChange($viewer, $file)) {
                    return null;
                }
                $version = $database->table('department_file_versions')->where('id', $edit->base_version_id)->first();

                return $version !== null && $this->readiness->usable($version) && $this->intake->intact($version) ? (object) ['path' => $this->intake->path($version->storage_key),
                    'name' => $version->original_name, 'mime_type' => $version->mime_type, 'size_bytes' => (int) $version->size_bytes] : null;
            });
        } catch (AuthorizationException) {
            return null;
        }
    }

    /**
     * One Document Server callback: 'forbidden' for a call that is not authentic for this session, 'accepted' when CRM has
     * what the call reported (including a repeated save of this session), or 'not_saved' when a save was reported but no
     * version was stored now. The Document Server keeps the edit and retries a 'not_saved' answer, so a fetch or database
     * failure stays retryable while the session is active; a refused, conflicting or unauthorized save ends the session.
     */
    public function callback(int $sessionId, array $body, array $headers): string
    {
        $data = $this->enabled() ? $this->callbackData($body, $headers) : null;
        $edit = DB::connection('mariadb')->table('department_file_edit_sessions')->where('id', $sessionId)->first();
        if ($data === null || $edit === null || ! is_string($data['key'] ?? null) || ! hash_equals(self::KEY_PREFIX.$edit->document_key, $data['key'])) {
            return 'forbidden';
        }

        return match ($data['status'] ?? null) {
            2 => $edit->state === 'saved' ? 'accepted' : ($edit->state === 'active' ? $this->save($edit, $data['url'] ?? null) : 'not_saved'),
            3 => $this->finish($edit, 'failed', 'editor_save_error'),
            4 => $this->finish($edit, 'closed', null),
            // Force save is not enabled (status 6), and a force save error (7) does not end the session: the save on close
            // still follows with the whole document. Status 1 reports connections only.
            default => 'accepted',
        };
    }

    /** A status 2 save of an active session: 'accepted' once a version is stored (or the bytes are unchanged), else 'not_saved'. */
    private function save(object $edit, mixed $url): string
    {
        $base = DB::connection('mariadb')->table('department_file_versions')->where('id', $edit->base_version_id)->first(['version_number', 'original_name', 'mime_type', 'sha256']);
        $extension = self::TYPES[$base->mime_type][0] ?? null;
        if (! is_string($url) || ! $this->fromServer($url) || $extension === null) {
            return $this->refuse($edit, 'editor_result_refused');
        }
        $path = $this->fetch($url);
        if (! is_string($path)) {
            // A network or server failure keeps the session active: the Document Server retries and the next call fetches again.
            return $path === 'size' ? $this->refuse($edit, 'editor_result_refused') : 'not_saved';
        }
        try {
            $inspected = $this->intake->inspectPath($path, pathinfo($base->original_name, PATHINFO_FILENAME).'.'.$extension, $base->mime_type);
            if ($inspected === null) {
                return $this->refuse($edit, 'editor_result_refused');
            }
            if (hash_equals($base->sha256, $inspected['sha256'])) {
                return $this->finish($edit, 'closed', null);
            }
            $key = $this->intake->stage($inspected);
        } catch (Throwable $error) {
            Log::warning('department_file_editor_stage_failed', ['exception' => $error::class]);

            return 'not_saved';
        } finally {
            @unlink($path);
        }
        try {
            $outcome = $this->access->asAccount((int) $edit->opened_by_user_id, function (object $viewer) use ($edit, $base, $inspected, $key): string {
                [$file, $locked] = $this->locked((int) $edit->id);
                if ($locked === null || $locked->state !== 'active') {
                    return $locked?->state === 'saved' ? 'saved_before' : 'ended';
                }
                if (! $this->access->canChange($viewer, $file)) {
                    return 'editor_save_not_authorized';
                }
                $database = DB::connection('mariadb');
                $latest = (int) $database->table('department_file_versions')->where('department_file_id', $file->id)->max('version_number');
                if ($latest !== (int) $base->version_number) {
                    return 'editor_conflict';
                }
                $this->files->addVersion($viewer, $file, $latest + 1, $inspected, $key, 'onlyoffice', (int) $locked->id);
                $database->table('department_file_edit_sessions')->where('id', $locked->id)->update(['state' => 'saved', 'closed_at' => $database->raw('UTC_TIMESTAMP(6)')]);

                return 'saved';
            });
        } catch (AuthorizationException) {
            $outcome = 'editor_save_not_authorized';
        } catch (Throwable $error) {
            Log::warning('department_file_editor_save_failed', ['exception' => $error::class]);
            $this->intake->discard($key);

            return 'not_saved';
        }
        if ($outcome === 'saved') {
            return 'accepted';
        }
        $this->intake->discard($key);

        return match ($outcome) {
            'saved_before' => 'accepted',
            'ended' => 'not_saved',
            default => $this->refuse($edit, $outcome),
        };
    }

    /** The file and session rows under lock, file first (the command lock order). */
    private function locked(int $sessionId): array
    {
        $database = DB::connection('mariadb');
        $fileId = $database->table('department_file_edit_sessions')->where('id', $sessionId)->value('department_file_id');
        $file = $fileId === null ? null : $database->table('department_files')->where('id', $fileId)->lockForUpdate()->first();
        $edit = $file === null ? null : $database->table('department_file_edit_sessions')->where('id', $sessionId)->lockForUpdate()->first();

        return [$file, $edit];
    }

    /** Ends an active session; returns 'accepted' (the reported close or failure is recorded). */
    private function finish(object $edit, string $state, ?string $code): string
    {
        DB::connection('mariadb')->table('department_file_edit_sessions')->where('id', $edit->id)->where('state', 'active')
            ->update(['state' => $state, 'closed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'safe_error_code' => $code]);

        return 'accepted';
    }

    /** Ends an active session whose save cannot be stored, with an audit row; the save is never acknowledged. */
    private function refuse(object $edit, string $code): string
    {
        $database = DB::connection('mariadb');
        $database->transaction(function () use ($database, $edit, $code): void {
            $ended = $database->table('department_file_edit_sessions')->where('id', $edit->id)->where('state', 'active')
                ->update(['state' => 'failed', 'closed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'safe_error_code' => $code]);
            if ($ended === 1) {
                $file = $database->table('department_files')->where('id', $edit->department_file_id)->first(['id', 'department_id']);
                $number = $database->table('department_file_versions')->where('id', $edit->base_version_id)->value('version_number');
                DepartmentFileAudit::record(null, 'editor_save_failed', (int) $file->id, (int) $file->department_id, ['version' => (int) $number, 'reason' => $code],
                    $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now);
            }
        }, 3);

        return 'not_saved';
    }

    /** The body token, or the header token's payload, verified with the shared secret; an unsigned body is never trusted. */
    private function callbackData(array $body, array $headers): ?array
    {
        if (array_key_exists('token', $body)) {
            return is_string($body['token']) ? OnlyOfficeJwt::decode($body['token'], $this->secret()) : null;
        }

        return OnlyOfficeJwt::fromHeaders($headers, $this->secret());
    }

    /** Only the configured Document Server's own HTTPS scheme, host and port may hand back an edited file. */
    public function fromServer(string $url): bool
    {
        $server = parse_url((string) config('department_files.onlyoffice.server_url'));
        $target = parse_url($url);

        return is_array($server) && is_array($target) && ($target['scheme'] ?? null) === 'https' && ($server['scheme'] ?? null) === 'https'
            && strtolower((string) ($target['host'] ?? '')) === strtolower((string) ($server['host'] ?? '')) && ($target['host'] ?? '') !== ''
            && ($target['port'] ?? 443) === ($server['port'] ?? 443) && ! isset($target['user']) && ! isset($target['pass']);
    }

    /**
     * Downloads the edited file to a temporary path, refusing redirects and anything above the size limit. Returns the path,
     * 'size' when the file is too large (a refusal) or 'failed' for a network or server error (retryable).
     */
    private function fetch(string $url): string
    {
        $path = tempnam(sys_get_temp_dir(), 'crm-office-');
        $out = $path === false ? false : fopen($path, 'wb');
        if ($out === false) {
            return 'failed';
        }
        try {
            $response = Http::timeout(30)->withOptions(['allow_redirects' => false, 'stream' => true])->get($url);
            if ($response->status() !== 200) {
                throw new RuntimeException('editor_fetch_status');
            }
            $stream = $response->toPsrResponse()->getBody();
            $written = 0;
            while (! $stream->eof()) {
                $chunk = $stream->read(1048576);
                $written += strlen($chunk);
                if ($written > (int) config('department_files.max_bytes')) {
                    throw new RuntimeException('editor_fetch_size');
                }
                if (fwrite($out, $chunk) === false) {
                    throw new RuntimeException('editor_fetch_write');
                }
            }
            fclose($out);

            return $path;
        } catch (Throwable $error) {
            Log::warning('department_file_editor_fetch_failed', ['exception' => $error::class, 'reason' => $error instanceof RuntimeException ? $error->getMessage() : null]);
            is_resource($out) && fclose($out);
            @unlink($path);

            return $error instanceof RuntimeException && $error->getMessage() === 'editor_fetch_size' ? 'size' : 'failed';
        }
    }

    private function secret(): string
    {
        return (string) config('department_files.onlyoffice.jwt_secret');
    }
}
