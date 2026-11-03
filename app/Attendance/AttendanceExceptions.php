<?php

namespace App\Attendance;

use App\Identity\UserSessionRows;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** HR-only exemptions, separate from appointments and movements. A cancellation preserves the original scope and reason. */
final class AttendanceExceptions
{
    private const CREATE = 'attendance.exception.create';

    private const CANCEL = 'attendance.exception.cancel';

    public function __construct(
        private readonly AttendanceAccess $access,
        private readonly AttendanceExceptionInput $input,
        private readonly UserSessionRows $digests,
    ) {}

    public function create(Session $session, string $key, array $input): array
    {
        $draft = $this->input->normalize($input);

        return $this->command($session, self::CREATE, $key, $draft);
    }

    public function cancel(Session $session, string $key, array $input): array
    {
        if (count($input) !== 2 || ! array_key_exists('id', $input) || ! array_key_exists('reason', $input)) {
            throw ValidationException::withMessages(['attendance_exception' => [__('attendance.input_invalid')]]);
        }

        return $this->command($session, self::CANCEL, $key, ['id' => $this->input->positive($input['id']), 'reason' => $this->input->reason($input['reason'])]);
    }

    /** Only this HR account's original command result; absent is not proof that a delayed request cannot still arrive. */
    public function attempt(Session $session, string $command, string $key): ?array
    {
        $type = match ($command) {
            'create_exception' => self::CREATE, 'cancel_exception' => self::CANCEL,
            default => throw ValidationException::withMessages(['attendance_exception' => [__('attendance.input_invalid')]]),
        };
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('attendance.idempotency_invalid')]]);
        }

        return $this->access->asHrViewer($session, function (object $actor) use ($type, $key): ?array {
            $prior = DB::connection('mariadb')->table('command_attempts')->where('actor_user_id', $actor->id)->where('command_type', $type)
                ->where('scope_key', 'exceptions')->where('idempotency_key', $key)->sharedLock()->first();

            return $prior === null ? null : $this->replay($prior, $type, $prior->payload_hash);
        });
    }

    /** Only HR sees the operational reasons and cancellation history, with a bounded work-date window. */
    public function forHr(Session $session, array $query): array
    {
        if (count($query) !== 2 || ! isset($query['from'], $query['to'])) {
            throw ValidationException::withMessages(['attendance_exception' => [__('attendance.input_invalid')]]);
        }
        $from = $this->input->date($query['from']);
        $to = $this->input->date($query['to']);
        if ($from > $to || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > 366) {
            throw ValidationException::withMessages(['attendance_exception' => [__('attendance.range_invalid')]]);
        }

        return $this->access->asHrViewer($session, function () use ($from, $to): array {
            $rows = DB::connection('mariadb')->table('attendance_calendar_exceptions')
                ->where('start_work_date', '<=', $to)->where('end_work_date', '>=', $from)->orderByDesc('id')->limit(201)->get();

            $shown = $rows->take(200);
            $ids = $shown->pluck('id')->all();
            $departments = DB::connection('mariadb')->table('attendance_exception_departments as x')->join('departments as d', 'd.id', '=', 'x.department_id')
                ->whereIn('x.exception_id', $ids)->orderBy('d.code')->get(['x.exception_id', 'd.code', 'd.name_ar', 'd.name_en'])->groupBy('exception_id');
            $users = DB::connection('mariadb')->table('attendance_exception_users as x')->join('users as u', 'u.id', '=', 'x.user_id')
                ->whereIn('x.exception_id', $ids)->orderBy('u.account_code')->get(['x.exception_id', 'u.account_code', 'u.display_name_ar', 'u.display_name_en'])->groupBy('exception_id');

            return ['rows' => $shown->all(), 'has_more' => $rows->count() > 200, 'departments' => $departments->all(), 'users' => $users->all()];
        });
    }

    /** Internal predicate: the caller must supply the historical department proved for this work date, never today's guess. */
    public function coversRecordedDay(int $userId, int $historicalDepartmentId, string $workDate): bool
    {
        return $this->coversRecordedDepartments($userId, [$historicalDepartmentId], $workDate);
    }

    /** A partial department holiday cannot exempt a person's whole recorded day. Empty history proves no eligibility. */
    public function coversRecordedDepartments(int $userId, array $departmentIds, string $workDate): bool
    {
        $this->input->date($workDate);
        $departmentIds = array_values(array_unique($departmentIds));
        if ($departmentIds === []) {
            return false;
        }
        $covered = DB::connection('mariadb')->table('departments as historical_department')->whereIn('historical_department.id', $departmentIds)
            ->whereExists(fn (Builder $exceptions) => self::active($exceptions, $workDate, 'historical_department.id', $userId))->count();

        return $covered === count($departmentIds);
    }

    /**
     * The one active-exemption rule, as the subquery $exceptions: an uncancelled exemption over the work date for the whole
     * company, the department in $departmentColumn or the person. Work date and person are bound values or trusted columns.
     */
    public static function active(Builder $exceptions, Expression|string $workDate, string $departmentColumn, Expression|int $userId): Builder
    {
        return $exceptions->selectRaw('1')->from('attendance_calendar_exceptions as e')->whereNull('e.cancelled_at')
            ->where('e.start_work_date', '<=', $workDate)->where('e.end_work_date', '>=', $workDate)
            ->where(function (Builder $scope) use ($departmentColumn, $userId): void {
                $scope->where('e.scope', 'company')
                    ->orWhereExists(fn (Builder $departments) => $departments->selectRaw('1')->from('attendance_exception_departments as ed')
                        ->whereColumn('ed.exception_id', 'e.id')->whereColumn('ed.department_id', $departmentColumn))
                    ->orWhereExists(fn (Builder $users) => $users->selectRaw('1')->from('attendance_exception_users as eu')
                        ->whereColumn('eu.exception_id', 'e.id')->where('eu.user_id', $userId));
            });
    }

    private function command(Session $session, string $type, string $key, array $payload): array
    {
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('attendance.idempotency_invalid')]]);
        }
        $hash = $this->digests->digest('caesar:command:'.$type.':v1', json_encode($payload, JSON_THROW_ON_ERROR));

        return $this->access->asHr($session, function (object $actor) use ($type, $key, $hash, $payload): array {
            $database = DB::connection('mariadb');
            $prior = $database->table('command_attempts')->where('actor_user_id', $actor->id)->where('command_type', $type)
                ->where('scope_key', 'exceptions')->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                return $this->replay($prior, $type, $hash);
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $attemptId = (int) $database->table('command_attempts')->insertGetId([
                'actor_user_id' => $actor->id, 'command_type' => $type, 'scope_key' => 'exceptions',
                'idempotency_key' => $key, 'payload_hash' => $hash, 'state' => 'processing', 'created_at' => $now,
            ]);
            $id = $type === self::CREATE ? $this->insert($actor->id, $attemptId, $payload, $now) : $this->cancelRow($actor->id, $attemptId, $payload, $now);
            $database->table('audit_events')->insert([
                'event_type' => $type === self::CREATE ? 'attendance.exception_created' : 'attendance.exception_cancelled',
                'actor_user_id' => $actor->id, 'actor_role_id' => $actor->role_id, 'actor_department_id' => $actor->department_id,
                'subject_type' => 'attendance_exception', 'subject_id' => $id,
                'before_json' => $type === self::CANCEL ? json_encode(['cancelled_at' => null, 'cancelled_by_user_id' => null, 'cancel_reason' => null], JSON_THROW_ON_ERROR) : null,
                'after_json' => json_encode($type === self::CREATE ? $payload : ['cancelled_at' => $now, 'cancelled_by_user_id' => $actor->id,
                    'cancel_reason' => $payload['reason']], JSON_THROW_ON_ERROR), 'result' => 'success', 'occurred_at' => $now,
            ]);
            $database->table('command_attempts')->where('id', $attemptId)->update([
                'state' => 'completed', 'result_kind' => 'attendance_exception', 'result_id' => $id, 'completed_at' => $now,
            ]);

            return ['id' => $id, 'cancelled' => $type === self::CANCEL, 'replayed' => false];
        });
    }

    private function replay(object $prior, string $type, string $hash): array
    {
        if (! hash_equals($prior->payload_hash, $hash) || $prior->state !== 'completed') {
            throw ValidationException::withMessages(['idempotency_key' => [__('attendance.idempotency_conflict')]]);
        }
        $column = $type === self::CREATE ? 'creation_command_id' : 'cancellation_command_id';
        $row = DB::connection('mariadb')->table('attendance_calendar_exceptions')->where($column, $prior->id)->first(['id']);
        if ($row === null || (int) $row->id !== (int) $prior->result_id || $prior->result_kind !== 'attendance_exception') {
            throw new RuntimeException('Attendance exception command result is inconsistent.');
        }

        return ['id' => (int) $row->id, 'cancelled' => $type === self::CANCEL, 'replayed' => true];
    }

    private function insert(int $actorId, int $attemptId, array $draft, string $now): int
    {
        $database = DB::connection('mariadb');
        foreach (['departments' => $draft['department_ids'], 'users' => $draft['user_ids']] as $table => $ids) {
            if ($ids !== [] && $database->table($table)->whereIn('id', $ids)->sharedLock()->get(['id'])->count() !== count($ids)) {
                throw ValidationException::withMessages(['attendance_exception' => [__('attendance.target_invalid')]]);
            }
        }
        $id = (int) $database->table('attendance_calendar_exceptions')->insertGetId(array_diff_key($draft, ['department_ids' => true, 'user_ids' => true]) + [
            'created_by_user_id' => $actorId, 'creation_command_id' => $attemptId, 'created_at' => $now,
        ]);
        foreach (['departments' => 'department', 'users' => 'user'] as $scope => $subject) {
            foreach ($draft[$subject.'_ids'] as $targetId) {
                $database->table('attendance_exception_'.$scope)->insert(['exception_id' => $id, 'scope' => $scope, $subject.'_id' => $targetId]);
            }
        }

        return $id;
    }

    private function cancelRow(int $actorId, int $attemptId, array $payload, string $now): int
    {
        $database = DB::connection('mariadb');
        $exception = $database->table('attendance_calendar_exceptions')->where('id', $payload['id'])->lockForUpdate()->first();
        if ($exception === null || $exception->cancelled_at !== null) {
            throw ValidationException::withMessages(['attendance_exception' => [__('attendance_exceptions.unavailable')]]);
        }
        $database->table('attendance_calendar_exceptions')->where('id', $exception->id)->update([
            'cancelled_by_user_id' => $actorId, 'cancellation_command_id' => $attemptId, 'cancelled_at' => $now, 'cancel_reason' => $payload['reason'],
        ]);

        return (int) $exception->id;
    }
}
