<?php

namespace App\DepartmentFiles;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * FIN-WORKSPACE ONLYOFFICE editing (D-210), off unless configured with a server URL and a JWT secret after the live check.
 * Only the file's creator, still a current Finance member, opens the editor, and only on a clean current version. The Document
 * Server reaches CRM through short-lived signed URLs bound to one editor session; every fetch and callback is JWT-verified and
 * rechecks the opener's account, file scope and session state. A save becomes a new pending_scan version once per session.
 */
final class OnlyOfficeEditor
{
    private const TYPES = [
        DepartmentFileIntake::DOCX => ['docx', 'word'], DepartmentFileIntake::XLSX => ['xlsx', 'cell'], DepartmentFileIntake::PPTX => ['pptx', 'slide'],
    ];

    public function __construct(
        private readonly DepartmentFileAccess $access,
        private readonly DepartmentFileIntake $intake,
        private readonly DepartmentFiles $files,
    ) {}

    public function enabled(): bool
    {
        $server = config('department_files.onlyoffice.server_url');
        $secret = config('department_files.onlyoffice.jwt_secret');

        return config('department_files.onlyoffice.enabled') === true && is_string($server) && in_array(parse_url($server, PHP_URL_SCHEME), ['https', 'http'], true)
            && is_string(parse_url($server, PHP_URL_HOST)) && is_string($secret) && strlen($secret) >= 32;
    }

    public function supports(?string $mime): bool
    {
        return $this->enabled() && isset(self::TYPES[$mime]);
    }

    /** The signed editor configuration for the creator's own clean current version, joining an open session of it. */
    public function open(Session $session, int $fileId, string $locale): array
    {
        if (! $this->enabled()) {
            throw new AuthorizationException(__('department_files.editor_unavailable'));
        }

        return $this->access->asStaff($session, function (object $viewer) use ($fileId, $locale): array {
            $database = DB::connection('mariadb');
            $file = $this->access->visibleFiles($database->table('department_files as f'), $viewer)->where('f.id', $fileId)->lockForUpdate()->first(['f.*']);
            if ($file === null) {
                throw new NotFoundHttpException;
            }
            $this->access->change($viewer, $file);
            $version = $file->current_version_id === null ? null : $database->table('department_file_versions')->where('id', $file->current_version_id)
                ->where('scan_status', 'available')->first();
            if ($version === null || ! isset(self::TYPES[$version->mime_type]) || ! $this->intake->intact($version)) {
                throw new AuthorizationException(__('department_files.editor_not_ready'));
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now, UTC_TIMESTAMP(6) + INTERVAL ? MINUTE AS until', [(int) config('department_files.onlyoffice.session_minutes')]);
            $open = $database->table('department_file_edit_sessions')->where('department_file_id', $file->id)->where('state', 'active')->lockForUpdate()->first();
            if ($open !== null && ((int) $open->base_version_id !== (int) $version->id || (int) $open->opened_by_user_id !== $viewer->id)) {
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
            $expires = now()->addMinutes((int) config('department_files.onlyoffice.session_minutes'));
            [$extension, $type] = self::TYPES[$version->mime_type];
            $config = [
                'documentType' => $type,
                'document' => [
                    'fileType' => $extension, 'key' => $open->document_key, 'title' => $file->title.'.'.$extension,
                    'url' => URL::temporarySignedRoute('department-files.onlyoffice.document', $expires, ['session' => $open->id]),
                    'permissions' => ['edit' => true, 'download' => true, 'print' => true, 'comment' => false, 'review' => false],
                ],
                'editorConfig' => [
                    'mode' => 'edit', 'lang' => $locale,
                    'callbackUrl' => URL::temporarySignedRoute('department-files.onlyoffice.callback', $expires->copy()->addDay(), ['session' => $open->id]),
                    'user' => ['id' => (string) $viewer->id, 'name' => ($locale === 'ar' ? $user->display_name_ar : $user->display_name_en) ?: $user->display_name_ar],
                    'customization' => ['forcesave' => false],
                ],
            ];
            $config['token'] = OnlyOfficeJwt::encode($config, $this->secret());

            return ['config' => $config, 'api' => rtrim((string) config('department_files.onlyoffice.server_url'), '/').'/web-apps/apps/api/documents/api.js', 'file' => $file];
        });
    }

    /** The base version's private path for the Document Server fetch, or null when the call, session or scope is not valid now. */
    public function document(int $sessionId, #[SensitiveParameter] ?string $authorization): ?object
    {
        if (! $this->enabled() || $this->token($authorization) === null) {
            return null;
        }
        $opener = DB::connection('mariadb')->table('department_file_edit_sessions')->where('id', $sessionId)->value('opened_by_user_id');
        try {
            return $opener === null ? null : $this->access->asAccount((int) $opener, function (object $viewer) use ($sessionId): ?object {
                [$file, $edit] = $this->locked($sessionId);
                if ($edit === null || $edit->state !== 'active' || ! $this->access->canChange($viewer, $file)) {
                    return null;
                }
                $version = DB::connection('mariadb')->table('department_file_versions')->where('id', $edit->base_version_id)->where('scan_status', 'available')->first();

                return $version !== null && $this->intake->intact($version) ? (object) ['path' => $this->intake->path($version->storage_key),
                    'name' => $version->original_name, 'mime_type' => $version->mime_type, 'size_bytes' => (int) $version->size_bytes] : null;
            });
        } catch (AuthorizationException) {
            return null;
        }
    }

    /**
     * One Document Server callback. Returns false only for a call that is not authentic for this session (the server then
     * reports an error); every authentic call is acknowledged, including a refused or repeated save, which never retries into
     * a second version. A save is fetched only from the configured server, inspected as the same office kind and staged
     * before the opener's account, the file scope and the still-active session are rechecked under lock.
     */
    public function callback(int $sessionId, array $body, #[SensitiveParameter] ?string $authorization): bool
    {
        $data = $this->enabled() ? $this->callbackData($body, $authorization) : null;
        $edit = DB::connection('mariadb')->table('department_file_edit_sessions')->where('id', $sessionId)->first();
        if ($data === null || $edit === null || ! is_string($data['key'] ?? null) || ! hash_equals($edit->document_key, $data['key'])) {
            return false;
        }
        $status = $data['status'] ?? null;
        if (in_array($status, [3, 4, 7], true)) {
            $this->finish($sessionId, $status === 4 ? 'closed' : 'failed', $status === 4 ? null : 'editor_save_error');
        } elseif ($status === 2 && $edit->state === 'active') {
            $this->save($edit, $data['url'] ?? null);
        }

        return true;
    }

    private function save(object $edit, mixed $url): void
    {
        $base = DB::connection('mariadb')->table('department_file_versions')->where('id', $edit->base_version_id)->first(['original_name', 'mime_type']);
        $path = is_string($url) && $this->fromServer($url) ? $this->fetch($url) : null;
        $extension = self::TYPES[$base->mime_type][0] ?? null;
        $inspected = $path === null || $extension === null ? null
            : $this->intake->inspectPath($path, pathinfo($base->original_name, PATHINFO_FILENAME).'.'.$extension, $base->mime_type);
        if ($inspected === null) {
            $path === null || @unlink($path);
            $this->finish((int) $edit->id, 'failed', 'editor_result_refused');

            return;
        }
        try {
            $key = $this->intake->stage($inspected);
        } finally {
            @unlink($path);
        }
        try {
            $saved = $this->access->asAccount((int) $edit->opened_by_user_id, function (object $viewer) use ($edit, $inspected, $key): bool {
                [$file, $locked] = $this->locked((int) $edit->id);
                if ($locked === null || $locked->state !== 'active' || ! $this->access->canChange($viewer, $file)) {
                    return false;
                }
                $database = DB::connection('mariadb');
                $number = (int) $database->table('department_file_versions')->where('department_file_id', $file->id)->max('version_number') + 1;
                $this->files->addVersion($viewer, $file, $number, $inspected, $key, 'onlyoffice', (int) $locked->id);
                $database->table('department_file_edit_sessions')->where('id', $locked->id)
                    ->update(['state' => 'saved', 'closed_at' => $database->raw('UTC_TIMESTAMP(6)')]);

                return true;
            });
        } catch (AuthorizationException) {
            $saved = false;
        } catch (Throwable $error) {
            $this->intake->discardAfterFailure($key, $error);
        }
        if (! $saved) {
            // The opener lost access or the session ended: the edit is not published as anyone's version.
            $this->intake->discard($key);
            $this->finish((int) $edit->id, 'failed', 'editor_save_not_authorized');
        }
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

    private function finish(int $sessionId, string $state, ?string $code): void
    {
        DB::connection('mariadb')->table('department_file_edit_sessions')->where('id', $sessionId)->where('state', 'active')
            ->update(['state' => $state, 'closed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'safe_error_code' => $code]);
    }

    /** The body token (or the header token's payload) verified with the shared secret; an unsigned body is never trusted. */
    private function callbackData(array $body, ?string $authorization): ?array
    {
        if (is_string($body['token'] ?? null)) {
            return OnlyOfficeJwt::decode($body['token'], $this->secret());
        }
        $header = $this->token($authorization);

        return is_array($header['payload'] ?? null) ? $header['payload'] : null;
    }

    private function token(?string $authorization): ?array
    {
        return is_string($authorization) && str_starts_with($authorization, 'Bearer ') ? OnlyOfficeJwt::decode(substr($authorization, 7), $this->secret()) : null;
    }

    /** Only the configured Document Server's own scheme, host and port may hand back an edited file. */
    private function fromServer(string $url): bool
    {
        $server = parse_url((string) config('department_files.onlyoffice.server_url'));
        $target = parse_url($url);

        return is_array($server) && is_array($target) && ($target['scheme'] ?? null) === ($server['scheme'] ?? null)
            && strtolower((string) ($target['host'] ?? '')) === strtolower((string) ($server['host'] ?? '')) && ($target['port'] ?? null) === ($server['port'] ?? null)
            && ! isset($target['user']) && ! isset($target['pass']);
    }

    /** Downloads the edited file to a temporary path, refusing redirects and anything above the size limit. */
    private function fetch(string $url): ?string
    {
        $path = tempnam(sys_get_temp_dir(), 'crm-office-');
        $out = $path === false ? false : fopen($path, 'wb');
        if ($out === false) {
            return null;
        }
        try {
            $response = Http::timeout(30)->withOptions(['allow_redirects' => false, 'stream' => true])->get($url);
            if (! $response->successful()) {
                throw new RuntimeException('editor_fetch_status');
            }
            $stream = $response->toPsrResponse()->getBody();
            $written = 0;
            while (! $stream->eof()) {
                $chunk = $stream->read(1048576);
                $written += strlen($chunk);
                if ($written > (int) config('department_files.max_bytes') || fwrite($out, $chunk) === false) {
                    throw new RuntimeException('editor_fetch_size');
                }
            }
            fclose($out);

            return $path;
        } catch (Throwable $error) {
            Log::warning('department_file_editor_fetch_failed', ['exception' => $error::class]);
            is_resource($out) && fclose($out);
            @unlink($path);

            return null;
        }
    }

    private function secret(): string
    {
        return (string) config('department_files.onlyoffice.jwt_secret');
    }
}
