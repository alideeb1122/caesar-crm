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
 * ATT2-HRa HR attendance commands (D-135, D-271, D-273 to D-277). Every command is an append-only adjustment with its
 * reason, actor and exact before/after snapshot; original movements are never edited and the session keeps its original
 * start and end references for replay. Inputs are explicit UTC instants; the target user, then the session, are locked
 * after the HR correction lock and validated against the shared effective intervals. Adjustment, anchor, session, audit
 * and ledger commit together; a refusal leaves no attempt, but an auto close it reconciled first stays committed.
 */
final class AttendanceCorrections
{
    public const CORRECT_TIME = 'attendance.correct_time';

    public const ADD_SESSION = 'attendance.add_session';

    public const ADD_EXIT = 'attendance.add_exit';

    public const APPROVE_AUTO_CLOSE = 'attendance.approve_auto_close';

    public const VOID_SESSION = 'attendance.void_session';

    private const COMMANDS = ['correct_time' => self::CORRECT_TIME, 'add_session' => self::ADD_SESSION, 'add_exit' => self::ADD_EXIT,
        'approve_auto_close' => self::APPROVE_AUTO_CLOSE, 'void_session' => self::VOID_SESSION];

    private const AUDIT = [self::CORRECT_TIME => 'attendance.time_corrected', self::ADD_SESSION => 'attendance.session_added',
        self::ADD_EXIT => 'attendance.exit_added', self::APPROVE_AUTO_CLOSE => 'attendance.auto_close_approved', self::VOID_SESSION => 'attendance.session_voided'];

    private const SCOPE = 'hr';

    public function __construct(
        private readonly AttendanceAccess $access,
        private readonly AttendanceAutoClose $autoClose,
        private readonly AttendanceIntervals $intervals,
        private readonly UserSessionRows $digests,
    ) {}

    /** D-273/D-274: a new start and/or end for an open, completed or pending session; the status never changes. */
    public function correctTime(Session $session, string $key, array $input): array
    {
        $this->key($key);
        $this->fields($input, ['session_id', 'version', 'reason'], ['start_at_utc', 'end_at_utc']);
        $payload = ['session_id' => $this->positive($input['session_id']), 'version' => $this->positive($input['version']),
            'start_at_utc' => array_key_exists('start_at_utc', $input) ? $this->instant($input['start_at_utc']) : null,
            'end_at_utc' => array_key_exists('end_at_utc', $input) ? $this->instant($input['end_at_utc']) : null, 'reason' => $this->reason($input['reason'])];
        if ($payload['start_at_utc'] === null && $payload['end_at_utc'] === null) {
            $this->invalid();
        }

        return $this->run($session, self::CORRECT_TIME, $key, $payload);
    }

    /** D-277: a missing period without any original movement, on HR's explicit attestation for that period only. */
    public function addSession(Session $session, string $key, array $input): array
    {
        $this->key($key);
        $this->fields($input, ['user_id', 'department_id', 'type', 'start_at_utc', 'eligible_attestation', 'reason'], ['end_at_utc']);
        if ($input['eligible_attestation'] !== true) {
            throw ValidationException::withMessages(['eligible_attestation' => [__('attendance.attestation_required')]]);
        }
        $type = $input['type'];

        return $this->run($session, self::ADD_SESSION, $key, [
            'user_id' => $this->positive($input['user_id']), 'department_id' => $this->positive($input['department_id']),
            'type' => is_string($type) && in_array($type, ['regular', 'overtime'], true) ? $type : $this->invalid(),
            'start_at_utc' => $this->instant($input['start_at_utc']),
            'end_at_utc' => array_key_exists('end_at_utc', $input) ? $this->instant($input['end_at_utc']) : null,
            'eligible_attestation' => true, 'reason' => $this->reason($input['reason']),
        ]);
    }

    /** The forgotten exit of an open session, without a fabricated employee clock out. */
    public function addExit(Session $session, string $key, array $input): array
    {
        $this->key($key);
        $this->fields($input, ['session_id', 'version', 'end_at_utc', 'reason']);

        return $this->run($session, self::ADD_EXIT, $key, ['session_id' => $this->positive($input['session_id']), 'version' => $this->positive($input['version']),
            'end_at_utc' => $this->instant($input['end_at_utc']), 'reason' => $this->reason($input['reason'])]);
    }

    /** D-275: HR confirms the actual exit of an auto-closed session; the automatic closure itself stays recorded. */
    public function approveAutoClose(Session $session, string $key, array $input): array
    {
        $this->key($key);
        $this->fields($input, ['session_id', 'version', 'actual_end_at_utc', 'reason']);

        return $this->run($session, self::APPROVE_AUTO_CLOSE, $key, ['session_id' => $this->positive($input['session_id']),
            'version' => $this->positive($input['version']), 'end_at_utc' => $this->instant($input['actual_end_at_utc']), 'reason' => $this->reason($input['reason'])]);
    }

    /** D-276: the session counts nothing and blocks nothing; other sessions, overtime included, are untouched. */
    public function voidSession(Session $session, string $key, array $input): array
    {
        $this->key($key);
        $this->fields($input, ['session_id', 'version', 'reason']);

        return $this->run($session, self::VOID_SESSION, $key, ['session_id' => $this->positive($input['session_id']),
            'version' => $this->positive($input['version']), 'reason' => $this->reason($input['reason'])]);
    }

    /** The HR actor's own attempt outcome; null means not applied yet, not proof a delayed request cannot arrive. Never mutates. */
    public function attempt(Session $session, string $command, string $key): ?array
    {
        $this->key($key);
        $type = self::COMMANDS[$command] ?? $this->invalid();

        return $this->access->asHrViewer($session, function (object $actor) use ($type, $key): ?array {
            $attempt = $this->ledger($actor->id, $type, $key)->sharedLock()->first();

            return $attempt === null ? null : $this->outcome($actor->id, $attempt, true);
        });
    }

    private function run(Session $session, string $command, string $key, array $payload): array
    {
        $hash = $this->digests->digest('caesar:command:'.$command.':v1', json_encode($payload, JSON_THROW_ON_ERROR));
        $outcome = $this->access->asHr($session, function (object $actor) use ($command, $key, $payload, $hash): array {
            $database = DB::connection('mariadb');
            $prior = $this->ledger($actor->id, $command, $key)->lockForUpdate()->first();
            if ($prior !== null) {
                return hash_equals($prior->payload_hash, $hash) && $prior->state === 'completed'
                    ? $this->outcome($actor->id, $prior, true) : ['refused' => 'idempotency_conflict', 'field' => 'idempotency_key'];
            }
            $userId = $command === self::ADD_SESSION ? $payload['user_id']
                : $database->table('attendance_sessions')->where('id', $payload['session_id'])->value('user_id');
            // The target's row lock is the recorder's own lock: clock commands and this correction serialize on it.
            if ($userId === null || $database->table('users')->where('id', $userId)->lockForUpdate()->first(['id']) === null) {
                return ['refused' => $command === self::ADD_SESSION ? 'target_invalid' : 'session_stale', 'field' => 'attendance'];
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $this->autoClose->reconcile((int) $userId, $now);
            $plan = $command === self::ADD_SESSION ? $this->newSession($payload, $now) : $this->change($command, (int) $userId, $payload, $now);
            if (isset($plan['refused'])) {
                return $plan + ['field' => 'attendance'];
            }
            $attempt = $this->write($actor, $now, ['command' => $command, 'key' => $key, 'hash' => $hash], $payload, $plan);

            return $this->outcome($actor->id, $attempt, false);
        });
        if (isset($outcome['refused'])) {
            throw ValidationException::withMessages([$outcome['field'] => [__('attendance.'.$outcome['refused'])]]);
        }

        return $outcome;
    }

    /** The validated change to an existing session: its locked row, the values set and the resulting state. */
    private function change(string $command, int $userId, array $payload, string $now): array
    {
        $target = DB::connection('mariadb')->table('attendance_sessions')->where('id', $payload['session_id'])->where('user_id', $userId)->lockForUpdate()->first();
        $allowed = match ($command) {
            self::ADD_EXIT => ['open'], self::APPROVE_AUTO_CLOSE => ['pending_review'], default => ['open', 'completed', 'pending_review'],
        };
        if ($target === null || (int) $target->version !== $payload['version'] || ! in_array($target->status, $allowed, true)) {
            return ['refused' => 'session_stale'];
        }
        $start = $payload['start_at_utc'] ?? null;
        $end = $payload['end_at_utc'] ?? null;
        if ($command === self::CORRECT_TIME && $end !== null && $target->status === 'open') {
            return ['refused' => 'exit_requires_add_exit'];
        }
        if ($command === self::CORRECT_TIME && ($start ?? $target->effective_start_at_utc) === $target->effective_start_at_utc
            && ($end ?? $target->effective_end_at_utc) === $target->effective_end_at_utc) {
            return ['refused' => 'correction_unchanged'];
        }
        $after = ['status' => match ($command) {
            self::ADD_EXIT, self::APPROVE_AUTO_CLOSE => 'completed', self::VOID_SESSION => 'voided', default => $target->status,
        }, 'start' => $start ?? $target->effective_start_at_utc, 'end' => $end ?? $target->effective_end_at_utc,
            'work_date' => $start === null ? $target->effective_work_date : WorkDate::of(AttendanceIntervals::instant($start))];
        if ($command !== self::VOID_SESSION) {
            $refusal = $this->intervalRefusal($userId, $target->session_type, $after, $now, (int) $target->id, $start !== null);
            if ($refusal !== null) {
                return ['refused' => $refusal];
            }
        }

        return ['target' => $target, 'start' => $start, 'end' => $end, 'after' => $after];
    }

    private function newSession(array $payload, string $now): array
    {
        $database = DB::connection('mariadb');
        if (! $database->table('departments')->where('id', $payload['department_id'])->sharedLock()->exists()) {
            return ['refused' => 'department_invalid'];
        }
        $start = $payload['start_at_utc'];
        $end = $payload['end_at_utc'];
        if ($end === null && $database->table('attendance_sessions')->where('user_id', $payload['user_id'])->where('status', 'open')->lockForUpdate()->exists()) {
            return ['refused' => 'already_open'];
        }
        $after = ['status' => $end === null ? 'open' : 'completed', 'start' => $start, 'end' => $end, 'work_date' => WorkDate::of(AttendanceIntervals::instant($start))];
        $refusal = $this->intervalRefusal($payload['user_id'], $payload['type'], $after, $now, null, true);

        return $refusal === null ? ['target' => null, 'start' => $start, 'end' => $end, 'after' => $after] : ['refused' => $refusal];
    }

    /** One rule set for every HR time: not in the future, D-275 cap, no overlap, and D-270 for an overtime start. */
    private function intervalRefusal(int $userId, string $type, array $after, string $now, ?int $except, bool $startChanged): ?string
    {
        if ($after['start'] > $now || ($after['end'] !== null && $after['end'] > $now)) {
            return 'time_future';
        }
        if ($after['end'] !== null && ! AttendanceIntervals::withinCap($after['start'], $after['end'])) {
            return 'duration_invalid';
        }
        if ($this->intervals->overlaps($userId, $after['start'], $after['end'], $except)) {
            return 'overlap';
        }

        return $startChanged && $type === 'overtime' && ! $this->intervals->overtimeAllowed($userId, $after['start']) ? 'overtime_requires_regular' : null;
    }

    private function write(object $actor, string $now, array $intent, array $payload, array $plan): object
    {
        $database = DB::connection('mariadb');
        $command = $intent['command'];
        $attemptId = (int) $database->table('command_attempts')->insertGetId([
            'actor_user_id' => $actor->id, 'command_type' => $command, 'scope_key' => self::SCOPE, 'idempotency_key' => $intent['key'],
            'payload_hash' => $intent['hash'], 'state' => 'processing', 'created_at' => $now,
        ]);
        $target = $plan['target'];
        $after = $plan['after'];
        $anchor = $target === null ? $this->anchor($payload, $after, 'hr', $now) : $this->anchorOf($target, $now);
        $before = $target === null ? null : ['status' => $target->status, 'version' => (int) $target->version, 'work_date' => $target->effective_work_date,
            'start' => $target->effective_start_at_utc, 'end' => $target->effective_end_at_utc];
        $version = $before === null ? 1 : $before['version'] + 1;
        $sequence = (int) $database->table('attendance_adjustments')->where('anchor_id', $anchor->id)->max('sequence') + 1;
        $kind = $command === self::VOID_SESSION ? 'void' : substr($command, strlen('attendance.'));
        $adjustmentId = (int) $database->table('attendance_adjustments')->insertGetId([
            'anchor_id' => $anchor->id, 'user_id' => $anchor->user_id, 'department_id' => $anchor->department_id, 'session_type' => $anchor->session_type,
            'anchor_origin' => $anchor->origin, 'sequence' => $sequence, 'previous_sequence' => $sequence === 1 ? null : $sequence - 1, 'kind' => $kind,
            'set_start_at_utc' => $plan['start'], 'set_work_date' => $plan['start'] === null ? null : $after['work_date'], 'set_end_at_utc' => $plan['end'],
            'eligible_attestation' => $command === self::ADD_SESSION ? 1 : null, 'reason' => $payload['reason'],
            'before_status' => $before['status'] ?? null, 'before_version' => $before['version'] ?? null, 'before_work_date' => $before['work_date'] ?? null,
            'before_start_at_utc' => $before['start'] ?? null, 'before_end_at_utc' => $before['end'] ?? null,
            'after_status' => $after['status'], 'after_version' => $version, 'after_work_date' => $after['work_date'],
            'after_start_at_utc' => $after['start'], 'after_end_at_utc' => $after['end'],
            'actor_user_id' => $actor->id, 'actor_role_id' => $actor->role_id, 'actor_department_id' => $actor->department_id,
            'command_attempt_id' => $attemptId, 'created_at' => $now,
        ]);
        $pointers = array_filter([
            'start_adjustment_id' => $plan['start'] === null || $target === null ? null : $adjustmentId,
            'adj_start_at_utc' => $target === null ? null : $plan['start'], 'adj_work_date' => $plan['start'] === null || $target === null ? null : $after['work_date'],
            'end_adjustment_id' => $plan['end'] === null ? null : $adjustmentId, 'adj_end_at_utc' => $plan['end'],
            'approval_adjustment_id' => $command === self::APPROVE_AUTO_CLOSE ? $adjustmentId : null,
            'approval_kind' => $command === self::APPROVE_AUTO_CLOSE ? 'approve_auto_close' : null,
            'void_adjustment_id' => $command === self::VOID_SESSION ? $adjustmentId : null, 'void_kind' => $command === self::VOID_SESSION ? 'void' : null,
        ], fn ($value): bool => $value !== null);
        if ($target === null) {
            $sessionId = (int) $database->table('attendance_sessions')->insertGetId($pointers + [
                'user_id' => $anchor->user_id, 'department_id' => $anchor->department_id, 'work_date' => $anchor->work_date, 'session_type' => $anchor->session_type,
                'status' => $after['status'], 'start_event_id' => null, 'start_event_type' => 'clock_in', 'opened_at_utc' => $after['start'], 'version' => 1,
                'anchor_id' => $anchor->id, 'anchor_origin' => 'hr', 'origin_adjustment_id' => $adjustmentId, 'origin_kind' => 'add_session',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        } else {
            $sessionId = (int) $target->id;
            $updated = $database->table('attendance_sessions')->where('id', $sessionId)->where('status', $target->status)->where('version', $target->version)
                ->update($pointers + ['status' => $after['status'], 'anchor_id' => $anchor->id, 'anchor_origin' => $anchor->origin, 'version' => $version, 'updated_at' => $now]);
            if ($updated !== 1) {
                throw new RuntimeException('Attendance session changed under its user lock.');
            }
        }
        $database->table('audit_events')->insert([
            'event_type' => self::AUDIT[$command], 'actor_user_id' => $actor->id, 'actor_role_id' => $actor->role_id, 'actor_department_id' => $actor->department_id,
            'subject_type' => 'attendance_session', 'subject_id' => $sessionId, 'department_id' => $anchor->department_id, 'reason' => $payload['reason'],
            'before_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_json' => json_encode($after + ['version' => $version, 'adjustment_id' => $adjustmentId, 'kind' => $kind, 'user_id' => (int) $anchor->user_id,
                'session_type' => $anchor->session_type] + ($command === self::ADD_SESSION ? ['eligible_attestation' => true] : []), JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => $now,
        ]);
        app(AttendanceNotices::class)->adjusted($adjustmentId, $now);
        // D-274: a start corrected or added far enough back is already due; it closes now, with this adjustment as its basis.
        if ($after['status'] === 'open') {
            $this->autoClose->reconcile((int) $anchor->user_id, $now);
        }
        $database->table('command_attempts')->where('id', $attemptId)->update([
            'state' => 'completed', 'result_kind' => 'attendance_adjustment', 'result_id' => $adjustmentId, 'completed_at' => $now,
        ]);

        return $database->table('command_attempts')->where('id', $attemptId)->first();
    }

    /** The session's anchor, created on HR's first touch of an employee session from its own original clock in. */
    private function anchorOf(object $target, string $now): object
    {
        $database = DB::connection('mariadb');
        if ($target->anchor_id !== null) {
            return $database->table('attendance_session_anchors')->where('id', $target->anchor_id)->sole();
        }
        $start = $database->table('attendance_events')->where('id', $target->start_event_id)->sole();

        return $this->anchor(['user_id' => (int) $target->user_id, 'department_id' => (int) $target->department_id, 'type' => $target->session_type],
            ['work_date' => $target->work_date], 'employee', $now, $start);
    }

    private function anchor(array $identity, array $after, string $origin, string $now, ?object $start = null): object
    {
        $database = DB::connection('mariadb');
        $id = (int) $database->table('attendance_session_anchors')->insertGetId([
            'user_id' => $identity['user_id'], 'department_id' => $identity['department_id'], 'work_date' => $after['work_date'],
            'session_type' => $identity['type'], 'origin' => $origin, 'original_start_event_id' => $start?->id,
            'original_start_event_type' => $start?->event_type, 'original_opened_at_utc' => $start?->occurred_at_utc, 'created_at' => $now,
        ]);

        return $database->table('attendance_session_anchors')->where('id', $id)->sole();
    }

    /** The frozen adjustment of the attempt, kept apart from the session's current state. */
    private function outcome(int $actorId, object $attempt, bool $replayed): array
    {
        $database = DB::connection('mariadb');
        $adjustment = $attempt->state !== 'completed' || $attempt->result_kind !== 'attendance_adjustment' ? null
            : $database->table('attendance_adjustments')->where('id', $attempt->result_id)->where('command_attempt_id', $attempt->id)
                ->where('actor_user_id', $actorId)->first();
        $current = $adjustment === null ? null
            : $database->table('attendance_sessions')->where('anchor_id', $adjustment->anchor_id)->first(['id', 'status', 'version']);
        if ($current === null || (int) $attempt->actor_user_id !== $actorId) {
            throw new RuntimeException('Attendance command result is inconsistent.');
        }

        return [
            'adjustment' => ['id' => (int) $adjustment->id, 'kind' => $adjustment->kind, 'sequence' => (int) $adjustment->sequence,
                'start_at_utc' => $adjustment->set_start_at_utc, 'work_date' => $adjustment->set_work_date, 'end_at_utc' => $adjustment->set_end_at_utc,
                'created_at' => $adjustment->created_at],
            'session' => ['id' => (int) $current->id, 'status' => $current->status, 'version' => (int) $current->version],
            'replayed' => $replayed,
        ];
    }

    private function ledger(int $actorId, string $command, string $key): Builder
    {
        return DB::connection('mariadb')->table('command_attempts')->where('actor_user_id', $actorId)
            ->where('command_type', $command)->where('scope_key', self::SCOPE)->where('idempotency_key', $key);
    }

    private function key(string $key): void
    {
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('attendance.idempotency_invalid')]]);
        }
    }

    private function fields(array $input, array $required, array $optional = []): void
    {
        $keys = array_keys($input);
        if (array_diff($required, $keys) !== [] || array_diff($keys, [...$required, ...$optional]) !== []) {
            $this->invalid();
        }
    }

    /** An explicit UTC instant "Y-m-d H:i:s" with up to six fraction digits, normalized to the stored form. */
    private function instant(mixed $value): string
    {
        if (! is_string($value) || preg_match('/\A([1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.([0-9]{1,6}))?\z/', $value, $parts) !== 1) {
            $this->invalid();
        }
        $normalized = $parts[1].'.'.str_pad($parts[2] ?? '', 6, '0');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $normalized, new DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d H:i:s.u') !== $normalized || $parts[1] >= '9999-12-31') {
            $this->invalid();
        }

        return $normalized;
    }

    private function reason(mixed $value): string
    {
        $reason = is_string($value) ? trim($value) : '';
        if ($reason === '' || mb_strlen($reason) > 1000 || ! mb_check_encoding($reason, 'UTF-8')) {
            throw ValidationException::withMessages(['reason' => [__('attendance.reason_invalid')]]);
        }

        return $reason;
    }

    private function positive(mixed $value): int
    {
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,17}\z/', $value) === 1) {
            return (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : $this->invalid();
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['attendance' => [__('attendance.input_invalid')]]);
    }
}
