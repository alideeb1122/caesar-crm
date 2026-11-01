<?php

namespace App\Attendance;

use App\Identity\UserSessionRows;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * ATT1b clock commands. The only inputs are the fixed intent (type, and for a close the target session and its expected
 * version); the time is UTC_TIMESTAMP(6) read after the user lock. A clock out inherits the session's original work date,
 * department and type even after 06:00 or a transfer. Movement, session, audit and replay ledger commit together; a
 * refusal leaves no attempt row. A refusal after a 24-hour auto close is returned out of the transaction so the closure
 * stays committed.
 */
final class AttendanceClock
{
    public const CLOCK_IN = 'attendance.clock_in';

    public const CLOCK_OUT = 'attendance.clock_out';

    private const TYPES = ['regular', 'overtime'];

    public function __construct(
        private readonly AttendanceAccess $access,
        private readonly AttendanceAutoClose $autoClose,
        private readonly UserSessionRows $digests,
    ) {}

    public function clockIn(Session $session, string $key, array $input): array
    {
        $this->key($key);
        $this->fields($input, ['type']);

        return $this->run($session, self::CLOCK_IN, $key, ['type' => $this->type($input['type'])]);
    }

    public function clockOut(Session $session, string $key, array $input): array
    {
        $this->key($key);
        $this->fields($input, ['session_id', 'version', 'type']);

        return $this->run($session, self::CLOCK_OUT, $key, [
            'session_id' => $this->positive($input['session_id']), 'version' => $this->positive($input['version']), 'type' => $this->type($input['type']),
        ]);
    }

    /** The actor's own attempt outcome after an unknown network result; null means it was never applied. Never mutates. */
    public function attempt(Session $session, string $command, string $key): ?array
    {
        $this->key($key);
        $type = ['clock_in' => self::CLOCK_IN, 'clock_out' => self::CLOCK_OUT][$command] ?? null;
        if ($type === null) {
            throw ValidationException::withMessages(['attendance' => [__('attendance.input_invalid')]]);
        }

        return $this->access->asRecorder($session, function (object $actor) use ($type, $key): ?array {
            $attempt = $this->ledger($actor->id, $type, $key)->sharedLock()->first();

            return $attempt === null ? null : $this->outcome($actor->id, $attempt, true);
        });
    }

    /** D-115/D-270: overtime follows a completed regular session of the same work date or one that ended inside it. */
    public function overtimeAllowed(int $userId, string $now): bool
    {
        $workDate = WorkDate::of(new DateTimeImmutable($now, new DateTimeZone('UTC')));
        [$start, $end] = array_map(fn (DateTimeImmutable $at): string => $at->format('Y-m-d H:i:s.u'), WorkDate::bounds($workDate));

        return DB::connection('mariadb')->table('attendance_sessions')
            ->join('attendance_events as ended', 'ended.id', '=', 'attendance_sessions.end_event_id')
            ->where('attendance_sessions.user_id', $userId)->where('attendance_sessions.session_type', 'regular')
            ->where('attendance_sessions.status', 'completed')
            ->where(fn ($day) => $day->where('attendance_sessions.work_date', $workDate)
                ->orWhere(fn ($ended) => $ended->where('ended.occurred_at_utc', '>=', $start)->where('ended.occurred_at_utc', '<', $end)))
            ->sharedLock()->exists();
    }

    private function run(Session $session, string $command, string $key, array $payload): array
    {
        $hash = $this->digests->digest('caesar:command:'.$command.':v1', json_encode($payload, JSON_THROW_ON_ERROR));
        $outcome = $this->access->asRecorder($session, function (object $actor) use ($command, $key, $payload, $hash): array {
            $now = DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $prior = $this->ledger($actor->id, $command, $key)->lockForUpdate()->first();
            if ($prior !== null) {
                return hash_equals($prior->payload_hash, $hash) && $prior->state === 'completed'
                    ? $this->outcome($actor->id, $prior, true) : ['refused' => 'idempotency_conflict', 'field' => 'idempotency_key'];
            }
            $this->autoClose->reconcile($actor->id, $now);
            $refusal = $command === self::CLOCK_IN ? $this->startRefusal($actor, $now, $payload) : $this->closeRefusal($actor, $now, $payload);
            if ($refusal !== null) {
                return ['refused' => $refusal, 'field' => 'attendance'];
            }
            $attempt = $this->write($actor, $now, ['command' => $command, 'key' => $key, 'hash' => $hash], $payload);

            return $this->outcome($actor->id, $attempt, false);
        });
        if (isset($outcome['refused'])) {
            throw ValidationException::withMessages([$outcome['field'] => [__('attendance.'.$outcome['refused'])]]);
        }

        return $outcome;
    }

    private function startRefusal(object $actor, string $now, array $payload): ?string
    {
        $database = DB::connection('mariadb');
        if ($database->table('attendance_sessions')->where('user_id', $actor->id)->where('status', 'open')->lockForUpdate()->exists()) {
            return 'already_open';
        }
        if ($payload['type'] === 'overtime' && ! $this->overtimeAllowed($actor->id, $now)) {
            return 'overtime_requires_regular';
        }
        // Half-open intervals: an earlier session ending exactly now is adjacent, not overlapping.
        $overlap = $database->table('attendance_sessions')->join('attendance_events as ended', 'ended.id', '=', 'attendance_sessions.end_event_id')
            ->where('attendance_sessions.user_id', $actor->id)->where('attendance_sessions.status', '<>', 'voided')
            ->where('ended.occurred_at_utc', '>', $now)->sharedLock()->exists();

        return $overlap ? 'overlap' : null;
    }

    private function closeRefusal(object $actor, string $now, array $payload): ?string
    {
        $target = DB::connection('mariadb')->table('attendance_sessions')->where('id', $payload['session_id'])
            ->where('user_id', $actor->id)->lockForUpdate()->first();
        if ($target !== null && $target->status === 'pending_review' && (int) $target->version === $payload['version'] + 1
            && $target->auto_closed_at_utc !== null && $target->session_type === $payload['type']) {
            return 'session_auto_closed';
        }
        if ($target === null || $target->status !== 'open' || (int) $target->version !== $payload['version'] || $target->session_type !== $payload['type']) {
            return 'session_stale';
        }

        return $target->opened_at_utc < $now ? null : 'time_invalid';
    }

    private function write(object $actor, string $now, array $intent, array $payload): object
    {
        $database = DB::connection('mariadb');
        $command = $intent['command'];
        $attemptId = (int) $database->table('command_attempts')->insertGetId([
            'actor_user_id' => $actor->id, 'command_type' => $command, 'scope_key' => 'self', 'idempotency_key' => $intent['key'],
            'payload_hash' => $intent['hash'], 'state' => 'processing', 'created_at' => $now,
        ]);
        $target = $command === self::CLOCK_OUT ? $database->table('attendance_sessions')->where('id', $payload['session_id'])->first() : null;
        $identity = $target === null
            ? ['department_id' => $actor->department_id, 'work_date' => WorkDate::of(new DateTimeImmutable($now, new DateTimeZone('UTC'))), 'session_type' => $payload['type']]
            : ['department_id' => (int) $target->department_id, 'work_date' => $target->work_date, 'session_type' => $target->session_type];
        $eventId = (int) $database->table('attendance_events')->insertGetId($identity + [
            'user_id' => $actor->id, 'event_type' => $target === null ? 'clock_in' : 'clock_out', 'occurred_at_utc' => $now,
            'source' => 'employee', 'command_attempt_id' => $attemptId, 'created_at' => $now,
        ]);
        if ($target === null) {
            $sessionId = (int) $database->table('attendance_sessions')->insertGetId($identity + [
                'user_id' => $actor->id, 'status' => 'open', 'start_event_id' => $eventId, 'start_event_type' => 'clock_in',
                'opened_at_utc' => $now, 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $after = ['status' => 'open', 'version' => 1];
        } else {
            $sessionId = (int) $target->id;
            $after = ['status' => 'completed', 'version' => $payload['version'] + 1];
            $updated = $database->table('attendance_sessions')->where('id', $sessionId)->where('status', 'open')->where('version', $payload['version'])
                ->update(['status' => 'completed', 'end_event_id' => $eventId, 'end_event_type' => 'clock_out', 'version' => $after['version'], 'updated_at' => $now]);
            if ($updated !== 1) {
                throw new RuntimeException('Attendance session changed under its user lock.');
            }
        }
        $database->table('audit_events')->insert([
            'event_type' => $target === null ? 'attendance.clocked_in' : 'attendance.clocked_out',
            'actor_user_id' => $actor->id, 'actor_role_id' => $actor->role_id, 'actor_department_id' => $actor->department_id,
            'subject_type' => 'attendance_session', 'subject_id' => $sessionId, 'department_id' => $identity['department_id'],
            'after_json' => json_encode($after + ['session_type' => $identity['session_type'], 'work_date' => $identity['work_date'], 'event_id' => $eventId], JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => $now,
        ]);
        $database->table('command_attempts')->where('id', $attemptId)->update([
            'state' => 'completed', 'result_kind' => 'attendance_event', 'result_id' => $eventId, 'completed_at' => $now,
        ]);

        return $database->table('command_attempts')->where('id', $attemptId)->first();
    }

    /** The frozen movement of the attempt, kept apart from the session's current state. */
    private function outcome(int $actorId, object $attempt, bool $replayed): array
    {
        $database = DB::connection('mariadb');
        $eventType = $attempt->command_type === self::CLOCK_IN ? 'clock_in' : 'clock_out';
        $event = $attempt->state !== 'completed' || $attempt->result_kind !== 'attendance_event' ? null
            : $database->table('attendance_events')->where('id', $attempt->result_id)->where('command_attempt_id', $attempt->id)
                ->where('user_id', $actorId)->where('event_type', $eventType)->where('source', 'employee')->first();
        $current = $event === null ? null : $database->table('attendance_sessions')
            ->where($eventType === 'clock_in' ? 'start_event_id' : 'end_event_id', $event->id)->where('user_id', $actorId)->first(['id', 'status', 'version']);
        if ($current === null || (int) $attempt->actor_user_id !== $actorId) {
            throw new RuntimeException('Attendance command result is inconsistent.');
        }

        return [
            'event' => ['id' => (int) $event->id, 'event_type' => $event->event_type, 'session_type' => $event->session_type,
                'work_date' => $event->work_date, 'occurred_at_utc' => $event->occurred_at_utc],
            'session' => ['id' => (int) $current->id, 'status' => $current->status, 'version' => (int) $current->version],
            'replayed' => $replayed,
        ];
    }

    private function ledger(int $actorId, string $command, string $key): Builder
    {
        return DB::connection('mariadb')->table('command_attempts')->where('actor_user_id', $actorId)
            ->where('command_type', $command)->where('scope_key', 'self')->where('idempotency_key', $key);
    }

    private function key(string $key): void
    {
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('attendance.idempotency_invalid')]]);
        }
    }

    private function fields(array $input, array $fields): void
    {
        $keys = array_keys($input);
        sort($keys);
        sort($fields);
        if ($keys !== $fields) {
            throw ValidationException::withMessages(['attendance' => [__('attendance.input_invalid')]]);
        }
    }

    private function type(mixed $type): string
    {
        return is_string($type) && in_array($type, self::TYPES, true) ? $type
            : throw ValidationException::withMessages(['attendance' => [__('attendance.input_invalid')]]);
    }

    private function positive(mixed $value): int
    {
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,17}\z/', $value) === 1) {
            return (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : throw ValidationException::withMessages(['attendance' => [__('attendance.input_invalid')]]);
    }
}
