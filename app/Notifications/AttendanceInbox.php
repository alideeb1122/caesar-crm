<?php

namespace App\Notifications;

use App\Identity\StaffSessions;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Personal attendance read marks in the existing inbox; a GET never acknowledges or resolves the shared event. */
final class AttendanceInbox
{
    public const KINDS = ['attendance_adjusted', 'attendance_auto_closed', 'attendance_missing_checkin'];

    public function __construct(private readonly StaffSessions $staff) {}

    public function unread(Session $session): int
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): int => $this->own($user)->whereNull('n.read_at')->count());
    }

    public function read(Session $session, int $id): string
    {
        return $this->staff->transactionAsCurrent($session, function (object $user) use ($id): string {
            $database = DB::connection('mariadb');
            $row = $this->own($user)->where('n.id', $id)->lockForUpdate()->first(['n.id', 'n.read_at']);
            if ($row === null) {
                return 'not_found';
            }
            if ($row->read_at !== null) {
                return 'already';
            }
            $database->table('user_notifications')->where('id', $id)->whereNull('read_at')
                ->update(['read_at' => DB::raw('GREATEST(created_at, UTC_TIMESTAMP(6))')]);

            return 'read';
        });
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
        $adjustments = $database->table('attendance_adjustments')->whereIn('id', $rows->pluck('attendance_adjustment_id')->filter()->all())
            ->where('user_id', $user->id)->get(['id', 'anchor_id'])->keyBy('id');
        $sessions = $database->table('attendance_sessions')->where('user_id', $user->id)
            ->where(fn (Builder $sources) => $sources->whereIn('anchor_id', $adjustments->pluck('anchor_id')->all())
                ->orWhereIn('end_event_id', $rows->pluck('attendance_event_id')->filter()->all()))
            ->get(['anchor_id', 'end_event_id', 'effective_work_date']);

        return $rows->map(function (object $row) use ($adjustments, $sessions, $readable, $user): object {
            $anchor = $adjustments->get($row->attendance_adjustment_id)?->anchor_id;
            $period = $row->kind === 'attendance_adjusted'
                ? $sessions->first(fn (object $period): bool => $anchor !== null && (int) $period->anchor_id === (int) $anchor)
                : $sessions->first(fn (object $period): bool => $period->end_event_id !== null && (int) $period->end_event_id === (int) $row->attendance_event_id);

            return (object) [
                'id' => (int) $row->id, 'type' => 'attendance', 'title_key' => $row->title_key, 'summary' => $row->safe_summary,
                'created_at' => $row->created_at, 'read_at' => $row->read_at, 'state' => $row->read_at === null ? 'unread' : 'read',
                'followed_at' => null, 'followable' => false, 'details' => null,
                // A missing clock-in reminder opens the person's own clock page; it names no session.
                'open' => ! $readable ? null : ($row->kind === 'attendance_missing_checkin' ? ['staff.attendance.index', []]
                    : ($period === null ? null : ['staff.attendance.day', ['user' => (int) $user->id, 'work_date' => $period->effective_work_date]])),
            ];
        });
    }

    private function own(object $user): Builder
    {
        return DB::connection('mariadb')->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
            ->where('n.recipient_user_id', $user->id)->where('e.attendance_user_id', $user->id)->whereIn('e.kind', self::KINDS);
    }
}
