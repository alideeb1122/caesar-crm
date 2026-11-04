<?php

namespace App\Notifications;

use App\Identity\StaffSessions;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * ATT6-INTEGRATION export readiness and failure notices in the existing staff inbox. Each event references its request
 * through attendance_export_request_id with the requester's actual department (never a scope, never attendance_user_id), at
 * most one per request and kind, and goes to the requester only. An Owner request never has a notice: the Owner follows its
 * exports on the reports pages, and its bell stays calendar-only. A summary names no report, period, person or error, and
 * the link is shown only while the reader still holds a staff attendance role; opening it re-authorizes.
 */
final class AttendanceExportInbox
{
    public const KINDS = ['attendance_export_ready', 'attendance_export_failed'];

    public function __construct(private readonly StaffSessions $staff) {}

    /**
     * Inside the caller's transaction, which holds the request row: the one notice of $kind for this staff request, if none
     * exists yet. A repeated outcome (a retried request failing again) is not notified twice.
     */
    public function deliver(object $request, string $kind, string $now): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new LogicException('Unknown attendance export notice.');
        }
        if ($request->requester_role === 'owner' || $request->requester_department_id === null) {
            return;
        }
        $database = DB::connection('mariadb');
        if ($database->table('notification_events')->where('attendance_export_request_id', $request->id)->where('kind', $kind)->exists()) {
            return;
        }
        $short = $kind === 'attendance_export_ready' ? 'ready' : 'failed';
        $locale = $database->table('users')->where('id', $request->requester_user_id)->value('preferred_locale') === 'en' ? 'en' : 'ar';
        $eventId = (int) $database->table('notification_events')->insertGetId([
            'event_key' => 'attendance:export:'.$request->id.':'.$short, 'kind' => $kind, 'source_module' => 'attendance',
            'department_id' => $request->requester_department_id, 'attendance_export_request_id' => $request->id, 'state' => 'open', 'occurred_at' => $now,
        ]);
        $database->table('user_notifications')->insert([
            'notification_event_id' => $eventId, 'recipient_user_id' => $request->requester_user_id, 'title_key' => 'attendance_exports.notice_'.$short,
            'safe_summary' => __('attendance_exports.notice_'.$short.'_summary', [], $locale),
            'target_path' => '/staff/attendance/exports/'.(int) $request->id, 'priority' => 'normal', 'read_at' => null, 'created_at' => $now,
        ]);
    }

    public function unread(Session $session): int
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): int => $this->own($user)->whereNull('n.read_at')->count());
    }

    public function read(Session $session, int $id): string
    {
        return $this->staff->transactionAsCurrent($session, function (object $user) use ($id): string {
            $row = $this->own($user)->where('n.id', $id)->lockForUpdate()->first(['n.id', 'n.read_at']);
            if ($row === null) {
                return 'not_found';
            }
            if ($row->read_at !== null) {
                return 'already';
            }
            DB::connection('mariadb')->table('user_notifications')->where('id', $id)->whereNull('read_at')
                ->update(['read_at' => DB::raw('GREATEST(created_at, UTC_TIMESTAMP(6))')]);

            return 'read';
        });
    }

    /** The requester-only condition on NotificationCenter's inbox query (aliases n and e). */
    public static function ownOnly(Builder $query, object $user): Builder
    {
        return $query->where(fn (Builder $scope) => $scope->whereNotIn('e.kind', self::KINDS)
            ->orWhereExists(fn (Builder $requests) => $requests->selectRaw('1')->from('attendance_export_requests as x')
                ->whereColumn('x.id', 'e.attendance_export_request_id')->where('x.requester_user_id', $user->id)));
    }

    /** Receives only the current user's own rows, within NotificationCenter's fresh session transaction. */
    public function present(Collection $rows, object $user): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->first(['key', 'is_system']);
        $department = $database->table('departments')->where('id', $user->current_department_id)->first(['code', 'status']);
        $readable = $role !== null && (int) $role->is_system === 1 && $department !== null && $department->status === 'active'
            && (in_array($role->key, ['employee', 'department_head'], true) || ($role->key === 'hr' && $department->code === 'HR'));

        return $rows->map(fn (object $row): object => (object) [
            'id' => (int) $row->id, 'type' => 'attendance', 'title_key' => $row->title_key, 'summary' => $row->safe_summary,
            'created_at' => $row->created_at, 'read_at' => $row->read_at, 'state' => $row->read_at === null ? 'unread' : 'read',
            'followed_at' => null, 'followable' => false, 'details' => null, 'open_key' => 'attendance_exports.open_request',
            'open' => $readable ? ['staff.attendance.exports.show', ['id' => (int) $row->attendance_export_request_id]] : null,
        ]);
    }

    private function own(object $user): Builder
    {
        return self::ownOnly(DB::connection('mariadb')->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
            ->where('n.recipient_user_id', $user->id)->whereIn('e.kind', self::KINDS), $user);
    }
}
