<?php

namespace App\Attendance;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A session open for 24 hours from its effective start (D-274: an HR-corrected start when there is one) gets a server_auto
 * clock_out at exactly that start plus 24 hours and waits for HR review (pending_review counts zero approved time). The
 * basis is frozen with its HR source, so a later correction never moves the recorded closure. It never becomes completed
 * through a later manual clock out. The caller must already hold the user's row lock in its transaction; repeating it is a
 * no-op. Its internal notice is part of this same transaction; the scheduled worker calls this same reconciler.
 */
final class AttendanceAutoClose
{
    public function __construct(private readonly AttendanceIntervals $intervals, private readonly AttendanceNotices $notices) {}

    /** @return array{session_id: int, version: int}|null */
    public function reconcile(int $userId, string $now): ?array
    {
        $database = DB::connection('mariadb');
        if ($database->transactionLevel() === 0) {
            throw new RuntimeException('Attendance auto close requires the caller\'s locked user transaction.');
        }
        $session = $this->intervals->dueOpen($userId, $now);
        if ($session === null) {
            return null;
        }
        $boundary = AttendanceIntervals::autoCloseAt($session->effective_start_at_utc);
        // The movement keeps the session's original work date, department and type; reads group it by the effective day.
        $eventId = (int) $database->table('attendance_events')->insertGetId([
            'user_id' => $session->user_id, 'department_id' => $session->department_id, 'work_date' => $session->work_date,
            'session_type' => $session->session_type, 'event_type' => 'clock_out', 'occurred_at_utc' => $boundary,
            'source' => 'server_auto', 'command_attempt_id' => null, 'created_at' => $now,
        ]);
        $version = (int) $session->version + 1;
        $updated = $database->table('attendance_sessions')->where('id', $session->id)->where('status', 'open')->where('version', $session->version)
            ->update(['status' => 'pending_review', 'end_event_id' => $eventId, 'end_event_type' => 'clock_out', 'original_end_at_utc' => $boundary,
                'auto_closed_at_utc' => $boundary, 'auto_close_basis_adjustment_id' => $session->start_adjustment_id,
                'auto_close_basis_at_utc' => $session->adj_start_at_utc, 'version' => $version, 'updated_at' => $now]);
        if ($updated !== 1) {
            throw new RuntimeException('Attendance session changed under its user lock.');
        }
        // A system action: the audit schema records it without an actor, never as a fake user or session.
        $database->table('audit_events')->insert([
            'event_type' => 'attendance.auto_closed', 'subject_type' => 'attendance_session', 'subject_id' => $session->id,
            'department_id' => $session->department_id, 'after_json' => json_encode([
                'status' => 'pending_review', 'version' => $version, 'session_type' => $session->session_type,
                'work_date' => $session->work_date, 'effective_work_date' => $session->effective_work_date,
                'auto_closed_at_utc' => $boundary, 'auto_close_basis_at_utc' => $session->effective_start_at_utc,
            ], JSON_THROW_ON_ERROR), 'result' => 'success', 'occurred_at' => $now,
        ]);

        $this->notices->autoClosed($eventId, $now);

        return ['session_id' => (int) $session->id, 'version' => $version];
    }
}
