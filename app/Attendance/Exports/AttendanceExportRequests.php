<?php

namespace App\Attendance\Exports;

use App\Attendance\AttendanceAccess;
use App\Attendance\AttendanceDailyReport;
use App\Attendance\AttendanceIntervals;
use App\Attendance\AttendanceScreens;
use App\Attendance\WorkDate;
use App\Identity\UserSessionRows;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * ATT6-INTEGRATION manual export requests through the real current session. A request is one idempotent command: the same
 * key and payload return the same request, another payload is refused; the request, its command attempt and its audit
 * event are written together. The requester's role and actual department at that moment are stored as the ceiling every
 * later step rechecks. Each request is its requester's only: listing, detail, retry and download are refused to anyone
 * else, including the Owner and HR, and to the requester itself once its role or department changed.
 */
final class AttendanceExportRequests
{
    private const COMMAND = 'attendance.export.request';

    public const PAGE_SIZE = 25;

    public const MAX_RETRIES = 3;

    /** Direct download: at most this many rows, and a cost within the same budget (rows times the weight below). */
    public const DIRECT_ROWS = 500;

    private const WEIGHTS = ['daily' => ['xlsx' => 1, 'pdf' => 3], 'monthly' => ['xlsx' => 10, 'pdf' => 12]];

    /** Seconds a request left to its creating HTTP request is not taken by the worker. */
    private const DIRECT_GRACE = 120;

    public function __construct(
        private readonly AttendanceAccess $access,
        private readonly AttendanceDailyReport $report,
        private readonly AttendanceScreens $screens,
        private readonly AttendanceExportFiles $files,
        private readonly UserSessionRows $digests,
    ) {}

    /**
     * Records one export request. 'direct' is true when it is small enough (rows and cost) to be worked within this HTTP
     * request; otherwise the scheduled worker takes it at once. A replay returns the first request and is never direct.
     *
     * @return array{id: int, replayed: bool, direct: bool}
     */
    public function request(Session $session, bool $asOwner, string $key, array $input): array
    {
        $payload = $this->normalize($input);
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('attendance.idempotency_invalid')]]);
        }
        $hash = $this->digests->digest('caesar:command:'.self::COMMAND.':v1', json_encode($payload, JSON_THROW_ON_ERROR));

        return $this->as($session, $asOwner, function (object $viewer) use ($key, $hash, $payload): array {
            $database = DB::connection('mariadb');
            $prior = $database->table('command_attempts')->where('actor_user_id', $viewer->id)->where('command_type', self::COMMAND)
                ->where('scope_key', 'exports')->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                if (! hash_equals($prior->payload_hash, $hash) || $prior->state !== 'completed' || $prior->result_kind !== 'attendance_export_request') {
                    throw ValidationException::withMessages(['idempotency_key' => [__('attendance.idempotency_conflict')]]);
                }
                $id = $database->table('attendance_export_requests')->where('command_attempt_id', $prior->id)->value('id');
                if ($id === null || (int) $id !== (int) $prior->result_id) {
                    throw new RuntimeException('Attendance export command result is inconsistent.');
                }

                return ['id' => (int) $id, 'replayed' => true, 'direct' => false];
            }
            $subject = $this->subject($viewer, $payload);
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $rows = $payload['kind'] === 'daily'
                ? count($this->report->cohortAfter($viewer, $payload['work_date'], $now, null, self::DIRECT_ROWS + 1)) : $this->monthDays($payload['month'], $now);
            $direct = $rows <= self::DIRECT_ROWS && $rows * self::WEIGHTS[$payload['kind']][$payload['format']] <= self::DIRECT_ROWS;
            $attemptId = (int) $database->table('command_attempts')->insertGetId([
                'actor_user_id' => $viewer->id, 'command_type' => self::COMMAND, 'scope_key' => 'exports',
                'idempotency_key' => $key, 'payload_hash' => $hash, 'state' => 'processing', 'created_at' => $now,
            ]);
            $id = (int) $database->table('attendance_export_requests')->insertGetId([
                'requester_user_id' => $viewer->id, 'requester_role_id' => $viewer->role_id, 'requester_role' => $viewer->role,
                'requester_department_id' => $viewer->department_id, 'report_kind' => $payload['kind'], 'work_date' => $payload['work_date'],
                'month' => $payload['month'], 'subject_user_id' => $subject, 'format' => $payload['format'], 'locale' => $payload['locale'],
                'command_attempt_id' => $attemptId, 'state' => 'queued', 'attempts' => 0, 'retries' => 0,
                'available_at' => $direct ? AttendanceIntervals::format(AttendanceIntervals::instant($now)->modify('+'.self::DIRECT_GRACE.' seconds')) : $now,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $database->table('audit_events')->insert([
                'event_type' => 'attendance.export_requested', 'actor_user_id' => $viewer->id, 'actor_role_id' => $viewer->role_id,
                'actor_department_id' => $viewer->department_id, 'subject_type' => 'attendance_export_request', 'subject_id' => $id,
                'department_id' => $viewer->department_id, 'after_json' => json_encode(['kind' => $payload['kind'], 'format' => $payload['format'],
                    'locale' => $payload['locale']], JSON_THROW_ON_ERROR), 'result' => 'success', 'occurred_at' => $now,
            ]);
            $database->table('command_attempts')->where('id', $attemptId)->update([
                'state' => 'completed', 'result_kind' => 'attendance_export_request', 'result_id' => $id, 'completed_at' => $now,
            ]);

            return ['id' => $id, 'replayed' => false, 'direct' => $direct];
        });
    }

    /** The requester's own requests, newest first, one bounded page. @return array{rows: list<array>, page: int, has_more: bool} */
    public function page(Session $session, bool $asOwner, int $page): array
    {
        if ($page < 1 || $page > 1000) {
            throw ValidationException::withMessages(['page' => [__('attendance_ui.page_invalid')]]);
        }

        return $this->as($session, $asOwner, function (object $viewer) use ($page): array {
            $database = DB::connection('mariadb');
            $rows = $database->table('attendance_export_requests')->where('requester_user_id', $viewer->id)
                ->orderByDesc('created_at')->orderByDesc('id')->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE + 1)->get();
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $shown = $rows->take(self::PAGE_SIZE);

            return ['rows' => $this->present($viewer, $shown->all(), $now), 'page' => $page, 'has_more' => $rows->count() > self::PAGE_SIZE];
        });
    }

    /** One of the requester's own requests; anyone else's is not confirmed to exist. */
    public function show(Session $session, bool $asOwner, int $id): array
    {
        return $this->as($session, $asOwner, function (object $viewer) use ($id): array {
            $database = DB::connection('mariadb');
            $row = $this->own($viewer, $id, false);

            return $this->present($viewer, [$row], $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now)[0];
        });
    }

    /**
     * Queues a failed request again for its requester, under the same ceiling, at most MAX_RETRIES times; the read instant
     * will be the new attempt's. A request already queued or working again is left as it is.
     *
     * @return string queued or already
     */
    public function retry(Session $session, bool $asOwner, int $id): string
    {
        return $this->as($session, $asOwner, function (object $viewer) use ($id): string {
            $database = DB::connection('mariadb');
            $row = $this->own($viewer, $id, true);
            if (in_array($row->state, ['queued', 'processing'], true)) {
                return 'already';
            }
            if (! $this->retryable($viewer, $row)) {
                throw ValidationException::withMessages(['export' => [__('attendance_exports.retry_unavailable')]]);
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $database->table('attendance_export_requests')->where('id', $id)->update([
                'state' => 'queued', 'attempts' => 0, 'retries' => (int) $row->retries + 1, 'failure_code' => null, 'finished_at' => null,
                'available_at' => $now, 'updated_at' => $now,
            ]);
            $database->table('audit_events')->insert([
                'event_type' => 'attendance.export_retried', 'actor_user_id' => $viewer->id, 'actor_role_id' => $viewer->role_id,
                'actor_department_id' => $viewer->department_id, 'subject_type' => 'attendance_export_request', 'subject_id' => $id,
                'department_id' => $row->requester_department_id, 'result' => 'success', 'occurred_at' => $now,
            ]);

            return 'queued';
        });
    }

    /**
     * The requester's ready file, after its current authority and the request's ceiling, state and expiry are rechecked and
     * the download is audited; then the exact file is verified against its recorded size and digest outside the transaction.
     *
     * @return array{path: string, name: string, format: string, bytes: int}
     */
    public function download(Session $session, bool $asOwner, int $id): array
    {
        $file = $this->as($session, $asOwner, function (object $viewer) use ($id): object {
            $database = DB::connection('mariadb');
            $row = $this->own($viewer, $id, false);
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            if (! $this->current($viewer, $row)) {
                throw new AuthorizationException(__('attendance.forbidden'));
            }
            $file = $database->table('attendance_export_files')->where('request_id', $id)->where('state', 'published')->first();
            if ($row->state !== 'ready' || $row->expires_at <= $now || $file === null) {
                throw new AttendanceExportUnavailable($row->state === 'ready' || $row->state === 'expired' ? 'expired' : 'not_ready');
            }
            $database->table('audit_events')->insert([
                'event_type' => 'attendance.export_downloaded', 'actor_user_id' => $viewer->id, 'actor_role_id' => $viewer->role_id,
                'actor_department_id' => $viewer->department_id, 'subject_type' => 'attendance_export_request', 'subject_id' => $id,
                'department_id' => $row->requester_department_id, 'result' => 'success', 'occurred_at' => $now,
            ]);

            return (object) ['key' => $file->file_key, 'format' => $file->format, 'bytes' => (int) $file->bytes, 'sha256' => $file->sha256, 'name' => self::filename($row)];
        });
        $path = $this->files->path($file->key, $file->format);
        clearstatcache(true, $path);
        if (! is_file($path)) {
            throw new AttendanceExportUnavailable('expired');
        }
        $this->files->owned($path, $file->format);
        if (filesize($path) !== $file->bytes || ! hash_equals($file->sha256, (string) hash_file('sha256', $path))) {
            throw new RuntimeException('An attendance export file does not match its record.');
        }

        return ['path' => $path, 'name' => $file->name, 'format' => $file->format, 'bytes' => $file->bytes];
    }

    /** A generated download name; nothing a person typed, no name and no account code. */
    public static function filename(object $row): string
    {
        return 'caesar-attendance-'.$row->report_kind.'-'.($row->report_kind === 'daily' ? $row->work_date : $row->month).'.'.$row->format;
    }

    private function as(Session $session, bool $asOwner, callable $action): mixed
    {
        return $asOwner ? $this->access->asOwner($session, $action) : $this->access->asStaffViewer($session, $action);
    }

    private function own(object $viewer, int $id, bool $lock): object
    {
        $query = DB::connection('mariadb')->table('attendance_export_requests')->where('id', $id)->where('requester_user_id', $viewer->id);
        $row = ($lock ? $query->lockForUpdate() : $query->sharedLock())->first();
        if ($row === null) {
            throw new AuthorizationException(__('attendance.forbidden'));
        }

        return $row;
    }

    /** The request's ceiling still matches the requester's current role and department exactly. */
    private function current(object $viewer, object $row): bool
    {
        return (int) $row->requester_role_id === $viewer->role_id && $row->requester_role === $viewer->role
            && ($row->requester_department_id === null ? null : (int) $row->requester_department_id) === $viewer->department_id;
    }

    private function retryable(object $viewer, object $row): bool
    {
        return $row->state === 'failed' && (int) $row->retries < self::MAX_RETRIES && $this->current($viewer, $row);
    }

    /** Display rows: the request, its state and what its requester may do now; person names only within the reader's scope. */
    private function present(object $viewer, array $rows, string $now): array
    {
        $subjects = array_values(array_unique(array_filter(array_map(fn (object $row): ?int => $row->subject_user_id === null ? null : (int) $row->subject_user_id, $rows))));
        $names = $subjects === [] ? [] : $this->screens->namesFor($viewer, false, array_slice($subjects, 0, 100), [], [], $now)['users'];

        return array_map(fn (object $row): array => [
            'id' => (int) $row->id, 'kind' => $row->report_kind, 'period' => $row->report_kind === 'daily' ? $row->work_date : $row->month,
            'subject' => $row->subject_user_id === null ? null : ['id' => (int) $row->subject_user_id, 'row' => $names[(int) $row->subject_user_id] ?? null],
            'format' => $row->format, 'locale' => $row->locale, 'state' => $row->state === 'ready' && $row->expires_at <= $now ? 'expired' : $row->state,
            'attempts' => (int) $row->attempts, 'retries' => (int) $row->retries, 'failure' => $row->failure_code, 'created_at' => $row->created_at,
            'read_at_utc' => $row->read_at_utc, 'rows' => $row->row_count === null ? null : (int) $row->row_count, 'ready_at' => $row->ready_at, 'expires_at' => $row->expires_at,
            'current' => $this->current($viewer, $row), 'downloadable' => $row->state === 'ready' && $row->expires_at > $now && $this->current($viewer, $row),
            'retryable' => $this->retryable($viewer, $row), 'name' => self::filename($row),
        ], $rows);
    }

    /** The month's person: an Employee only its own (stored as null); other roles default to self as the month reader does. */
    private function subject(object $viewer, array $payload): ?int
    {
        if ($payload['kind'] === 'daily') {
            if ($viewer->role === 'employee') {
                throw new AuthorizationException(__('attendance.forbidden'));
            }

            return null;
        }
        if ($viewer->role === 'employee') {
            if ($payload['user_id'] !== null && $payload['user_id'] !== $viewer->id) {
                throw new AuthorizationException(__('attendance.forbidden'));
            }

            return null;
        }

        return $payload['user_id'] ?? $viewer->id;
    }

    /** Work days of the month already started at $now, as the month read lists them. */
    private function monthDays(string $month, string $now): int
    {
        $today = WorkDate::of(AttendanceIntervals::instant($now));
        $days = 0;
        for ($date = new DateTimeImmutable($month.'-01'); $date->format('Y-m') === $month && $date->format('Y-m-d') <= $today; $date = $date->modify('+1 day')) {
            $days++;
        }

        return $days;
    }

    /** @return array{kind: string, work_date: ?string, month: ?string, user_id: ?int, format: string, locale: string} */
    private function normalize(array $input): array
    {
        $kind = $input['kind'] ?? null;
        $required = ['kind', $kind === 'daily' ? 'work_date' : 'month', 'format', 'locale'];
        $allowed = [...$required, ...($kind === 'monthly' ? ['user_id'] : [])];
        if (! in_array($kind, ['daily', 'monthly'], true) || array_diff($required, array_keys($input)) !== [] || array_diff(array_keys($input), $allowed) !== []
            || ! in_array($input['format'], ['pdf', 'xlsx'], true) || ! in_array($input['locale'], ['ar', 'en'], true)) {
            $this->invalid();
        }
        $period = $kind === 'daily' ? $input['work_date'] : $input['month'];
        if (! is_string($period) || ($kind === 'monthly' && preg_match('/\A[1-9][0-9]{3}-(0[1-9]|1[0-2])\z/', $period) !== 1)) {
            $this->invalid();
        }
        try {
            WorkDate::bounds($kind === 'daily' ? $period : $period.'-01');
        } catch (InvalidArgumentException) {
            $this->invalid();
        }
        $user = $input['user_id'] ?? null;
        if ($user !== null && ! (is_int($user) && $user > 0) && ! (is_string($user) && preg_match('/\A[1-9][0-9]{0,17}\z/', $user) === 1)) {
            $this->invalid();
        }

        return ['kind' => $kind, 'work_date' => $kind === 'daily' ? $period : null, 'month' => $kind === 'monthly' ? $period : null,
            'user_id' => $user === null ? null : (int) $user, 'format' => $input['format'], 'locale' => $input['locale']];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['export' => [__('attendance_exports.input_invalid')]]);
    }
}
