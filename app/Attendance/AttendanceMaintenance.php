<?php

namespace App\Attendance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * The scheduled side of D-274: takes at most $limit users whose open session reached 24 hours from its effective start,
 * oldest first, and closes each through AttendanceAutoClose in its own transaction. Like every attendance command it locks
 * the user row first and reads the server time only after that lock. It needs no login, current role or active department:
 * it records no staff action, and the closure keeps the session's own work date and department. A user a clock, HR change
 * or another worker already reconciled is a quiet no-op; a failure rolls back that user alone and is counted, never hidden.
 */
final class AttendanceMaintenance
{
    public function __construct(private readonly AttendanceAutoClose $autoClose) {}

    /** @return array{closed: int, skipped: int, failed: int, reference: string|null} */
    public function closeDue(int $limit = 25): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('limit must be 1-100');
        }
        $database = DB::connection('mariadb');
        // Each closure must commit on its own; inside a caller's transaction a failure could not be isolated.
        if ($database->transactionLevel() > 0) {
            throw new LogicException('Attendance maintenance runs outside any transaction.');
        }
        $users = $database->table('attendance_sessions')->where('status', 'open')
            ->whereRaw('effective_start_at_utc <= UTC_TIMESTAMP(6) - INTERVAL 24 HOUR')
            ->orderBy('effective_start_at_utc')->orderBy('user_id')->limit($limit)->pluck('user_id')->unique();
        $counts = ['closed' => 0, 'skipped' => 0, 'failed' => 0, 'reference' => null];
        foreach ($users as $userId) {
            try {
                $closed = $database->transaction(function () use ($database, $userId): bool {
                    if ($database->table('users')->where('id', $userId)->lockForUpdate()->first(['id']) === null) {
                        return false;
                    }
                    $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;

                    return $this->autoClose->reconcile((int) $userId, $now) !== null;
                });
                $counts[$closed ? 'closed' : 'skipped']++;
            } catch (Throwable $error) {
                // Only the class and an opaque reference: no SQL, user or session data reaches the log.
                $counts['failed']++;
                $counts['reference'] ??= bin2hex(random_bytes(8));
                Log::warning('attendance_auto_close_failed', ['exception' => $error::class, 'reference' => $counts['reference']]);
            }
        }

        return $counts;
    }
}
