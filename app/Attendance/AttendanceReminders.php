<?php

namespace App\Attendance;

use App\Identity\UserSessionRows;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Missing clock-in reminders (D-121, D-138, D-272). Each employee has one reminder time per work date, 12:00 Damascus unless
 * an HR version says otherwise; a version applies from its effective work date on and never rewrites an earlier date. A
 * time before 06:00 belongs to the end of its work date, on the next civil date (D-272). The worker sends at most one
 * reminder per person and work date, only while that work date lasts, and only to a person who at that moment is an
 * active Employee or head of an active department (D-172: never the HR role or the Owner), has no session on the work date
 * and no open session from any date (approved 2026-11-02; evaluation resumes once it ends), and is not covered by an active exception for their current department or themselves, nor (while EMP-LEAVE is enabled,
 * D-110) by an approved leave. It is evaluated now, from the
 * locked current account, so it never asserts anything about past days. The reminder goes to the person's internal inbox
 * only: no mail, push or HR broadcast.
 */
final class AttendanceReminders
{
    public const DEFAULT_TIME = '12:00';

    private const SET = 'attendance.reminder.set';

    private const RECORDERS = ['employee', 'department_head'];

    private const HISTORY_SIZE = 100;

    public function __construct(
        private readonly AttendanceAccess $access,
        private readonly AttendanceExceptions $exceptions,
        private readonly AttendanceExceptionInput $input,
        private readonly UserSessionRows $digests,
    ) {}

    /** HR sets one dated version; the same key and payload replay the first result, a different payload is refused. */
    public function set(Session $session, string $key, array $input): array
    {
        $payload = $this->normalize($input);
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('attendance.idempotency_invalid')]]);
        }
        $hash = $this->digests->digest('caesar:command:'.self::SET.':v1', json_encode($payload, JSON_THROW_ON_ERROR));

        return $this->access->asHr($session, function (object $actor) use ($key, $hash, $payload): array {
            $database = DB::connection('mariadb');
            $prior = $database->table('command_attempts')->where('actor_user_id', $actor->id)->where('command_type', self::SET)
                ->where('scope_key', 'reminders')->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                return $this->replay($prior, $hash);
            }
            $target = $database->table('users')->join('roles', 'roles.id', '=', 'users.current_role_id')->where('users.id', $payload['user_id'])
                ->lockForUpdate()->first(['users.id', 'roles.key as role', 'roles.is_system']);
            if ($target === null || (int) $target->is_system !== 1 || ! in_array($target->role, self::RECORDERS, true)) {
                throw ValidationException::withMessages(['attendance_reminder' => [__('attendance.target_invalid')]]);
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            // D-138: never reinterpret a work date that already started.
            if ($payload['effective_from'] < WorkDate::of(AttendanceIntervals::instant($now))) {
                throw ValidationException::withMessages(['attendance_reminder' => [__('attendance_reminders.past_date')]]);
            }
            $before = $this->effective((int) $target->id, $payload['effective_from']);
            $attemptId = (int) $database->table('command_attempts')->insertGetId([
                'actor_user_id' => $actor->id, 'command_type' => self::SET, 'scope_key' => 'reminders',
                'idempotency_key' => $key, 'payload_hash' => $hash, 'state' => 'processing', 'created_at' => $now,
            ]);
            $id = (int) $database->table('attendance_reminder_settings')->insertGetId([
                'user_id' => $payload['user_id'], 'effective_from_work_date' => $payload['effective_from'], 'enabled' => $payload['enabled'] ? 1 : 0,
                'local_reminder_time' => $payload['time'] === null ? null : $payload['time'].':00', 'reason' => $payload['reason'],
                'changed_by_user_id' => $actor->id, 'command_attempt_id' => $attemptId, 'created_at' => $now,
            ]);
            $database->table('audit_events')->insert([
                'event_type' => 'attendance.reminder_setting_changed', 'actor_user_id' => $actor->id, 'actor_role_id' => $actor->role_id,
                'actor_department_id' => $actor->department_id, 'subject_type' => 'attendance_reminder_setting', 'subject_id' => $id,
                'before_json' => json_encode($before, JSON_THROW_ON_ERROR), 'after_json' => json_encode($payload, JSON_THROW_ON_ERROR),
                'result' => 'success', 'occurred_at' => $now,
            ]);
            $database->table('command_attempts')->where('id', $attemptId)->update([
                'state' => 'completed', 'result_kind' => 'attendance_reminder_setting', 'result_id' => $id, 'completed_at' => $now,
            ]);

            return ['id' => $id, 'replayed' => false];
        });
    }

    /** Only this HR account's original result; absent is not proof that a delayed request cannot still arrive. */
    public function attempt(Session $session, string $key): ?array
    {
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('attendance.idempotency_invalid')]]);
        }

        return $this->access->asHrViewer($session, function (object $actor) use ($key): ?array {
            $prior = DB::connection('mariadb')->table('command_attempts')->where('actor_user_id', $actor->id)->where('command_type', self::SET)
                ->where('scope_key', 'reminders')->where('idempotency_key', $key)->sharedLock()->first();

            return $prior === null ? null : $this->replay($prior, $prior->payload_hash);
        });
    }

    /** HR reads one person's versions, newest first and bounded, with the setting that applies to the current work date. */
    public function forHr(Session $session, array $query): array
    {
        if (count($query) !== 1 || ! array_key_exists('user_id', $query)) {
            throw ValidationException::withMessages(['attendance_reminder' => [__('attendance.input_invalid')]]);
        }
        $userId = $this->input->positive($query['user_id']);

        return $this->access->asHrViewer($session, function () use ($userId): array {
            $database = DB::connection('mariadb');
            $today = WorkDate::of(AttendanceIntervals::instant($database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now));
            $rows = $database->table('attendance_reminder_settings')->where('user_id', $userId)->orderByDesc('effective_from_work_date')->orderByDesc('id')
                ->limit(self::HISTORY_SIZE + 1)->get(['id', 'effective_from_work_date', 'enabled', 'local_reminder_time', 'reason', 'changed_by_user_id', 'created_at']);

            return ['user_id' => $userId, 'work_date' => $today, 'current' => $this->effective($userId, $today),
                'versions' => $rows->take(self::HISTORY_SIZE)->map(fn (object $row): array => ['id' => (int) $row->id, 'effective_from' => $row->effective_from_work_date,
                    'enabled' => (int) $row->enabled === 1, 'time' => $row->local_reminder_time === null ? null : substr($row->local_reminder_time, 0, 5),
                    'reason' => $row->reason, 'actor_user_id' => (int) $row->changed_by_user_id, 'created_at' => $row->created_at])->all(),
                'has_more' => $rows->count() > self::HISTORY_SIZE];
        });
    }

    /**
     * The scheduled worker: at most $limit due reminders of the current work date, each in its own transaction that locks the
     * user row first, like a clock command, and re-checks everything under that lock. A failure rolls back that person alone
     * and is counted with an opaque reference; nothing about the person or the query reaches the log. Scan contract: one
     * query selects at most $limit due, sendable people in user ID order; there is no cursor, because every sent person drops
     * out of the selection. Only a person who fails every run keeps a place (counted as failed, exit code 1), so $limit such
     * persistent failures would hold back later people until fixed; a durable skip would need a failure-tracking table.
     *
     * @return array{sent: int, skipped: int, failed: int, reference: string|null}
     */
    public function deliverDue(int $limit = 25): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('limit must be 1-100');
        }
        $database = DB::connection('mariadb');
        if ($database->transactionLevel() > 0) {
            throw new LogicException('Attendance reminders run outside any transaction.');
        }
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $workDate = WorkDate::of(AttendanceIntervals::instant($now));
        // One bounded query: only people who are due and sendable now fill the limit, so an exempt, disabled, not-yet-due or
        // working person can never hold a place. Each sent person leaves the set through the day's unique alert; a skip only
        // happens when a concurrent change wins the lock, and then that person also no longer matches.
        $due = $this->dueCandidates($workDate, $now)->limit($limit)->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all();
        $counts = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'reference' => null];
        foreach ($due as $userId) {
            try {
                $sent = $database->transaction(fn (): bool => $this->send($userId, $workDate));
                $counts[$sent ? 'sent' : 'skipped']++;
            } catch (Throwable $error) {
                $counts['failed']++;
                $counts['reference'] ??= bin2hex(random_bytes(8));
                Log::warning('attendance_reminder_failed', ['exception' => $error::class, 'reference' => $counts['reference']]);
            }
        }

        return $counts;
    }

    /** D-272: the UTC instant of a local reminder time within its work date; before 06:00 it is on the next civil date. */
    public static function dueAt(string $workDate, string $time): string
    {
        WorkDate::bounds($workDate);
        $civil = new DateTimeImmutable($workDate, new DateTimeZone('UTC'));
        $date = $time < '06:00' ? $civil->modify('+1 day') : $civil;
        $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date->format('Y-m-d').' '.$time, new DateTimeZone(WorkDate::TIMEZONE));

        return AttendanceIntervals::format($local);
    }

    /** One locked person: re-check eligibility, day, exception and uniqueness, then the alert, its event and the inbox row. */
    private function send(int $userId, string $workDate): bool
    {
        $database = DB::connection('mariadb');
        $user = $database->table('users')->where('id', $userId)->lockForUpdate()->first(['id']);
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $person = $user === null ? null : $this->candidates($workDate)->where('users.id', $userId)->sharedLock()
            ->first(['users.id', 'users.current_department_id', 'users.preferred_locale']);
        // The work date may have ended while waiting for the lock: a late reminder is never sent for a finished day.
        if ($person === null || WorkDate::of(AttendanceIntervals::instant($now)) !== $workDate) {
            return false;
        }
        $setting = $this->effective($userId, $workDate);
        $due = $setting['enabled'] ? self::dueAt($workDate, $setting['time']) : null;
        if ($due === null || $due > $now || $this->exceptions->coversRecordedDay($userId, (int) $person->current_department_id, $workDate)) {
            return false;
        }
        $alertId = (int) $database->table('attendance_missing_checkin_alerts')->insertGetId([
            'user_id' => $userId, 'department_id' => $person->current_department_id, 'work_date' => $workDate,
            'reminder_setting_id' => $setting['id'], 'due_at_utc' => $due, 'created_at' => $now,
        ]);
        $eventId = (int) $database->table('notification_events')->insertGetId([
            'event_key' => 'attendance:missing_checkin:'.$alertId, 'kind' => 'attendance_missing_checkin', 'source_module' => 'attendance',
            'department_id' => $person->current_department_id, 'attendance_user_id' => $userId, 'attendance_missing_checkin_id' => $alertId,
            'state' => 'open', 'occurred_at' => $now,
        ]);
        $database->table('user_notifications')->insert([
            'notification_event_id' => $eventId, 'recipient_user_id' => $userId, 'title_key' => 'attendance_notices.missing_checkin',
            'safe_summary' => __('attendance_notices.missing_checkin_summary', [], $person->preferred_locale === 'en' ? 'en' : 'ar'),
            'target_path' => '/staff/attendance', 'priority' => 'normal', 'read_at' => null, 'created_at' => $now,
        ]);

        return true;
    }

    /**
     * Active recorders in an active department, without a reminder or any session (original or effective) on the work date,
     * without any open session at all, even one started on an earlier work date (approved 2026-11-02), not covered by an
     * active exception for the company, their current department or themselves on the work date (as coversRecordedDay), and,
     * while leave is enabled, without an approved leave over the work date.
     */
    private function candidates(string $workDate): Builder
    {
        return DB::connection('mariadb')->table('users')
            ->join('roles', fn ($roles) => $roles->on('roles.id', '=', 'users.current_role_id')->where('roles.is_system', 1)->whereIn('roles.key', self::RECORDERS))
            ->join('departments', fn ($departments) => $departments->on('departments.id', '=', 'users.current_department_id')->where('departments.status', 'active'))
            ->where('users.status', 'active')
            ->whereNotExists(fn ($alerts) => $alerts->selectRaw('1')->from('attendance_missing_checkin_alerts as a')
                ->whereColumn('a.user_id', 'users.id')->where('a.work_date', $workDate))
            ->whereNotExists(fn ($sessions) => $sessions->selectRaw('1')->from('attendance_sessions as s')->whereColumn('s.user_id', 'users.id')
                ->where(fn ($day) => $day->where('s.work_date', $workDate)->orWhere('s.effective_work_date', $workDate)->orWhere('s.status', 'open')))
            ->whereNotExists(fn ($exceptions) => $exceptions->selectRaw('1')->from('attendance_calendar_exceptions as e')->whereNull('e.cancelled_at')
                ->where('e.start_work_date', '<=', $workDate)->where('e.end_work_date', '>=', $workDate)
                ->where(fn ($scope) => $scope->where('e.scope', 'company')
                    ->orWhereExists(fn ($departments) => $departments->selectRaw('1')->from('attendance_exception_departments as d')
                        ->whereColumn('d.exception_id', 'e.id')->whereColumn('d.department_id', 'users.current_department_id'))
                    ->orWhereExists(fn ($users) => $users->selectRaw('1')->from('attendance_exception_users as x')
                        ->whereColumn('x.exception_id', 'e.id')->whereColumn('x.user_id', 'users.id'))))
            // EMP-LEAVE: an approved leave over the work date suppresses the reminder, only while the feature is on (D-110).
            ->when(LeaveRequests::enabled(), fn (Builder $query) => $query->whereNotExists(fn (Builder $leaves) => LeaveRequests::approved($leaves, $workDate, new Expression('users.id'))))
            ->orderBy('users.id');
    }

    /**
     * Candidates whose effective setting for the work date (the effective() rule, as one correlated row) is enabled and due at
     * $now. Times run in work-day order: 06:00-23:59 on the work date, then 00:00-05:59 on the next civil date (D-272). send()
     * still re-checks the exact instant with dueAt() under the user lock.
     */
    private function dueCandidates(string $workDate, string $now): Builder
    {
        $local = AttendanceIntervals::instant($now)->setTimezone(new DateTimeZone(WorkDate::TIMEZONE));
        $clock = $local->format('H:i:s');
        $time = "COALESCE(rs.local_reminder_time, '".self::DEFAULT_TIME.":00')";

        return $this->candidates($workDate)
            ->leftJoin('attendance_reminder_settings as rs', fn ($setting) => $setting->whereRaw('rs.id = (SELECT r.id FROM attendance_reminder_settings r'
                .' WHERE r.user_id = users.id AND r.effective_from_work_date <= ? ORDER BY r.effective_from_work_date DESC, r.id DESC LIMIT 1)', [$workDate]))
            ->where(fn ($enabled) => $enabled->whereNull('rs.id')->orWhere('rs.enabled', 1))
            ->where(fn ($due) => $local->format('Y-m-d') === $workDate
                ? $due->whereRaw("$time >= '06:00:00'")->whereRaw("$time <= ?", [$clock])
                : $due->whereRaw("$time >= '06:00:00'")->orWhereRaw("$time <= ?", [$clock]));
    }

    /** The version that applies to a work date: the latest effective date not after it, then the latest version; else 12:00. */
    private function effective(int $userId, string $workDate): array
    {
        $row = DB::connection('mariadb')->table('attendance_reminder_settings')->where('user_id', $userId)->where('effective_from_work_date', '<=', $workDate)
            ->orderByDesc('effective_from_work_date')->orderByDesc('id')->first(['id', 'enabled', 'local_reminder_time']);

        return $row === null ? ['id' => null, 'enabled' => true, 'time' => self::DEFAULT_TIME]
            : ['id' => (int) $row->id, 'enabled' => (int) $row->enabled === 1, 'time' => $row->local_reminder_time === null ? null : substr($row->local_reminder_time, 0, 5)];
    }

    private function normalize(array $input): array
    {
        $keys = ['user_id', 'effective_from', 'enabled', 'time', 'reason'];
        if (array_diff($keys, array_keys($input)) !== [] || array_diff(array_keys($input), $keys) !== [] || ! is_bool($input['enabled'])) {
            $this->invalid();
        }
        $time = $input['time'];
        if ($input['enabled'] ? ! is_string($time) || preg_match('/\A([01][0-9]|2[0-3]):[0-5][0-9]\z/', $time) !== 1 : $time !== null) {
            $this->invalid();
        }

        return ['user_id' => $this->input->positive($input['user_id']), 'effective_from' => $this->input->date($input['effective_from']),
            'enabled' => $input['enabled'], 'time' => $time, 'reason' => $this->input->reason($input['reason'])];
    }

    private function replay(object $prior, string $hash): array
    {
        if (! hash_equals($prior->payload_hash, $hash) || $prior->state !== 'completed') {
            throw ValidationException::withMessages(['idempotency_key' => [__('attendance.idempotency_conflict')]]);
        }
        $row = DB::connection('mariadb')->table('attendance_reminder_settings')->where('command_attempt_id', $prior->id)->first(['id']);
        if ($row === null || (int) $row->id !== (int) $prior->result_id || $prior->result_kind !== 'attendance_reminder_setting') {
            throw new RuntimeException('Attendance reminder command result is inconsistent.');
        }

        return ['id' => (int) $row->id, 'replayed' => true];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['attendance_reminder' => [__('attendance.input_invalid')]]);
    }
}
