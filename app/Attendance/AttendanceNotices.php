<?php

namespace App\Attendance;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * D-278 internal notices for one immutable attendance source, written inside the caller's locked user transaction, so a
 * failure rolls back the whole command. The subject of the record is the only recipient, whatever their account status: an
 * inactive account reads it after reactivation. A subject whose current role is Owner gets no personal inbox row, but the
 * shared event is still stored. Inbox rows carry fixed, generic text in the recipient's locale and a path that grants
 * nothing: never the reason, names or times. No HR broadcast (HR's queue is the sessions), mail, outbox or worker.
 */
final class AttendanceNotices
{
    /** Notice for one HR adjustment; returns the shared event ID, the same one on a replay. */
    public function adjusted(int $adjustmentId, string $now): int
    {
        $source = $this->database()->table('attendance_adjustments')->where('id', $adjustmentId)->first(['id', 'user_id', 'department_id']);
        if ($source === null) {
            throw new RuntimeException('Attendance notice source adjustment does not exist.');
        }

        return $this->publish('attendance_adjusted', [
            'attendance_user_id' => (int) $source->user_id, 'department_id' => (int) $source->department_id,
            'attendance_adjustment_id' => (int) $source->id, 'attendance_event_id' => null, 'attendance_event_type' => null, 'attendance_event_source' => null,
        ], $now);
    }

    /** Notice for one server_auto clock out; returns the shared event ID, the same one on a replay. */
    public function autoClosed(int $eventId, string $now): int
    {
        $source = $this->database()->table('attendance_events')->where('id', $eventId)->where('source', 'server_auto')->where('event_type', 'clock_out')
            ->first(['id', 'user_id', 'department_id', 'event_type', 'source']);
        if ($source === null) {
            throw new RuntimeException('Attendance notice source is not an automatic clock out.');
        }

        return $this->publish('attendance_auto_closed', [
            'attendance_user_id' => (int) $source->user_id, 'department_id' => (int) $source->department_id, 'attendance_adjustment_id' => null,
            'attendance_event_id' => (int) $source->id, 'attendance_event_type' => $source->event_type, 'attendance_event_source' => $source->source,
        ], $now);
    }

    /** @param array<string, int|string|null> $reference */
    private function publish(string $kind, array $reference, string $now): int
    {
        $database = $this->database();
        $key = 'attendance:'.$kind.':'.($reference['attendance_adjustment_id'] ?? $reference['attendance_event_id']);
        $existing = $database->table('notification_events')->where('event_key', $key)->first();
        if ($existing !== null) {
            return $this->replayed($existing, $kind, $reference);
        }
        $eventId = (int) $database->table('notification_events')->insertGetId($reference + [
            'event_key' => $key, 'kind' => $kind, 'source_module' => 'attendance', 'state' => 'open', 'occurred_at' => $now,
        ]);
        $this->deliver($eventId, $kind, (int) $reference['attendance_user_id'], $now);

        return $eventId;
    }

    /** A replay only succeeds for exactly the same source; anything else under that key is a collision, never a success. */
    private function replayed(object $existing, string $kind, array $reference): int
    {
        foreach (['kind' => $kind, 'source_module' => 'attendance'] + $reference as $column => $value) {
            if (($existing->{$column} === null) !== ($value === null) || (string) $existing->{$column} !== (string) $value) {
                throw new RuntimeException('Attendance notice key already belongs to a different source.');
            }
        }

        return (int) $existing->id;
    }

    /** The subject's own inbox row, unless their current role is Owner (D-278: Owner sees the calendar only). */
    private function deliver(int $eventId, string $kind, int $userId, string $now): void
    {
        $database = $this->database();
        $subject = $database->table('users')->join('roles', 'roles.id', '=', 'users.current_role_id')
            ->where('users.id', $userId)->first(['roles.key as role', 'users.preferred_locale as locale']);
        if ($subject === null) {
            throw new RuntimeException('Attendance notice subject has no current role.');
        }
        if ($subject->role === 'owner') {
            return;
        }
        $notice = substr($kind, strlen('attendance_'));
        $database->table('user_notifications')->insert([
            'notification_event_id' => $eventId, 'recipient_user_id' => $userId, 'title_key' => 'attendance_notices.'.$notice,
            'safe_summary' => __('attendance_notices.'.$notice.'_summary', [], $subject->locale === 'en' ? 'en' : 'ar'),
            'target_path' => '/staff/attendance', 'priority' => 'normal', 'read_at' => null, 'created_at' => $now,
        ]);
    }

    /** Every read and write belongs to the caller's transaction, which already holds the subject user's row lock. */
    private function database(): Connection
    {
        $database = DB::connection('mariadb');
        if ($database->transactionLevel() === 0) {
            throw new RuntimeException('Attendance notices require the caller\'s locked user transaction.');
        }

        return $database;
    }
}
