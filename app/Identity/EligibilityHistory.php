<?php

namespace App\Identity;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/**
 * ATT5 dated eligibility history. A leaf of the Identity lifecycle layer that imports only the framework: Identity and
 * Organization lifecycle commands and the Attendance activation command call it. Before the explicit activation every capture
 * is inert; activation snapshots the state at its own instant only and never backfills an earlier day. Lock contract: the
 * activation row is the first lock of every participating transaction. Writers share-lock it before any domain lock (an
 * Owner command through OwnerSessions::transactionAsCurrentEligibilityFirst(), on every attempt before the Owner row);
 * activation locks it exclusively before its foreign keys take their implicit shared locks, so no cycle forms.
 */
final class EligibilityHistory
{
    /** A company-sized bound: activation refuses rather than writing a partial snapshot. */
    public const SNAPSHOT_LIMIT = 5000;

    private const CHUNK = 500;

    /** Share-locks the activation row (a no-op wait when already held). Null while the history is not activated. */
    public function activatedAt(): ?string
    {
        $this->assertInTransaction();
        $row = DB::connection('mariadb')->table('attendance_eligibility_activation')->where('id', 1)->sharedLock()->first(['activated_at']);
        if ($row === null) {
            throw new RuntimeException('The attendance eligibility activation row is missing.');
        }

        return $row->activated_at;
    }

    /**
     * $activatedAt is what activatedAt() returned as the first lock of this same transaction attempt. The marker stays
     * share-locked until commit, so it cannot change; no read follows the caller's audit insert.
     */
    public function recordUser(int $userId, int $roleId, ?int $departmentId, string $status, string $source, int $auditEventId, string $now, ?string $activatedAt): void
    {
        $this->assertInTransaction();
        if ($activatedAt !== null) {
            DB::connection('mariadb')->table('attendance_user_eligibility_changes')->insert([
                'user_id' => $userId, 'role_id' => $roleId, 'department_id' => $departmentId, 'status' => $status,
                'source' => $source, 'source_audit_event_id' => $auditEventId, 'effective_at' => max($now, $activatedAt),
            ]);
        }
    }

    /** As recordUser: $activatedAt comes from this transaction attempt's first-lock activatedAt(). */
    public function recordDepartment(int $departmentId, string $status, string $source, int $auditEventId, string $now, ?string $activatedAt): void
    {
        $this->assertInTransaction();
        if ($activatedAt !== null) {
            DB::connection('mariadb')->table('attendance_department_status_changes')->insert([
                'department_id' => $departmentId, 'status' => $status, 'source' => $source,
                'source_audit_event_id' => $auditEventId, 'effective_at' => max($now, $activatedAt),
            ]);
        }
    }

    /**
     * Explicit operator activation; idempotent. Never run by a migration or a schedule.
     *
     * @return array{activated: bool, activated_at: string, users: int, departments: int}
     */
    public function activate(): array
    {
        $database = $this->outermost();

        return $database->transaction(function () use ($database): array {
            // The first statement: a locking read creates no read view, so the consistent snapshot below starts only after
            // every writer that held the shared lock has committed, and later writers wait and then see it activated.
            $marker = $database->table('attendance_eligibility_activation')->where('id', 1)->lockForUpdate()->first();
            if ($marker === null) {
                throw new RuntimeException('The attendance eligibility activation row is missing.');
            }
            if ($marker->activated_at !== null) {
                return ['activated' => false, 'activated_at' => $marker->activated_at, 'users' => 0, 'departments' => 0];
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            // Non-locking reads: shared locks here would wait on writers' domain locks while holding the marker.
            $departments = $database->table('departments')->orderBy('id')->limit(self::SNAPSHOT_LIMIT + 1)->get(['id', 'status']);
            $users = $database->table('users')->orderBy('id')->limit(self::SNAPSHOT_LIMIT + 1)
                ->get(['id', 'current_role_id', 'current_department_id', 'status']);
            if ($departments->count() > self::SNAPSHOT_LIMIT || $users->count() > self::SNAPSHOT_LIMIT) {
                throw new RuntimeException('Attendance eligibility activation refuses a snapshot above '.self::SNAPSHOT_LIMIT.' rows.');
            }
            $auditId = (int) $database->table('audit_events')->insertGetId([
                'event_type' => 'attendance.eligibility_activated', 'after_json' => json_encode([
                    'users' => $users->count(), 'departments' => $departments->count(),
                ], JSON_THROW_ON_ERROR), 'result' => 'success', 'occurred_at' => $now,
            ]);
            foreach ($departments->chunk(self::CHUNK) as $chunk) {
                $database->table('attendance_department_status_changes')->insert($chunk->map(fn (object $department): array => [
                    'department_id' => $department->id, 'status' => $department->status, 'source' => 'activation_snapshot',
                    'source_audit_event_id' => $auditId, 'effective_at' => $now,
                ])->values()->all());
            }
            foreach ($users->chunk(self::CHUNK) as $chunk) {
                $database->table('attendance_user_eligibility_changes')->insert($chunk->map(fn (object $user): array => [
                    'user_id' => $user->id, 'role_id' => $user->current_role_id, 'department_id' => $user->current_department_id,
                    'status' => $user->status, 'source' => 'activation_snapshot', 'source_audit_event_id' => $auditId, 'effective_at' => $now,
                ])->values()->all());
            }
            if ($database->table('attendance_eligibility_activation')->where('id', 1)->whereNull('activated_at')
                ->update(['activated_at' => $now, 'audit_event_id' => $auditId]) !== 1) {
                throw new RuntimeException('The attendance eligibility activation row changed under its lock.');
            }

            return ['activated' => true, 'activated_at' => $now, 'users' => $users->count(), 'departments' => $departments->count()];
        }, 3);
    }

    private function assertInTransaction(): void
    {
        if (DB::connection('mariadb')->transactionLevel() === 0) {
            throw new LogicException('Eligibility capture must run inside the lifecycle transaction.');
        }
    }

    private function outermost(): ConnectionInterface
    {
        $database = DB::connection('mariadb');
        // An outer transaction may already hold domain locks or a read view established before the marker.
        if ($database->transactionLevel() !== 0) {
            throw new LogicException('Attendance eligibility locking must own the outermost transaction.');
        }

        return $database;
    }
}
