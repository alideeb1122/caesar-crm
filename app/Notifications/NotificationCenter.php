<?php

namespace App\Notifications;

use App\Identity\StaffSessions;
use App\Reservations\GroundReminders;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one shared staff notification center (D-041, D-258) over notification_events and user_notifications. It lists only the
 * current staff user's own inbox rows for finance delivery failure, ground trip reminders and calendar changes,
 * through a fresh locked session read. Details beyond the stored safe summary, and every link, are derived from the viewer's
 * current role and department, never from the stored path. A GET never marks anything read or followed; calendar read marks
 * use a separate, personal CSRF POST and never resolve a finance event or follow a ground reminder.
 *
 * Following is the recipient's own mark on a reminder row only: it never resolves the shared event, never changes the order,
 * finance or another recipient's row, and a finance failure can never be followed here (D-187/D-189 resolve it by delivery).
 * Lock order is the staff session's: the user and session rows, then the user's own inbox row.
 */
final class NotificationCenter
{
    public const PER_PAGE = 25;

    /** Filter value => stored event kind. */
    public const TYPES = ['ground_trip' => GroundReminders::KIND, 'finance_failure' => 'finance_delivery_failed', 'calendar' => 'calendar_event', 'attendance' => 'attendance_adjusted', 'announcement' => 'announcement_published', 'argo_report' => 'argo_report_submitted'];

    public const STATUSES = ['open', 'done'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly CalendarInbox $calendar,
        private readonly AttendanceInbox $attendance,
        private readonly AttendanceExportInbox $exports,
        private readonly AnnouncementInbox $announcements,
        private readonly ArgoReportInbox $reports,
    ) {}

    /**
     * Newest first with a stable id tie-break. "open" is an unfollowed current/future reminder or an unresolved finance failure;
     * "done" includes followed, superseded and past-trip reminders, and resolved or superseded finance notices.
     *
     * @param  array{type: ?string, status: ?string, page: int}  $filters
     */
    public function page(Session $session, array $filters): LengthAwarePaginator
    {
        return $this->sessions->transactionAsCurrent($session, function (object $user) use ($filters): LengthAwarePaginator {
            $viewer = GroundReminders::viewer($user);
            $now = DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $query = $this->own($user);
            if ($filters['type'] !== null) {
                $query->whereIn('e.kind', match ($filters['type']) {
                    'calendar' => CalendarInbox::KINDS, 'attendance' => [...AttendanceInbox::KINDS, ...AttendanceExportInbox::KINDS], 'announcement' => AnnouncementInbox::KINDS, 'argo_report' => ArgoReportInbox::KINDS, default => [self::TYPES[$filters['type']]],
                });
            }
            if ($filters['status'] !== null) {
                $open = $filters['status'] === 'open';
                $query->where(fn (Builder $where) => $where
                    ->where(fn (Builder $ground) => $ground->where('e.kind', GroundReminders::KIND)
                        ->whereRaw('(n.acknowledged_at IS NULL AND r.order_version = g.version AND r.trip_at_utc = g.trip_at_utc AND r.offset_hours = g.reminder_offset_hours AND r.trip_at_utc > ?) = ?', [$now, $open ? 1 : 0]))
                    ->orWhere(fn (Builder $finance) => $finance->where('e.kind', self::TYPES['finance_failure'])
                        ->when($open, fn (Builder $query) => $query->where('e.state', 'open')->where('f.status', '<>', 'superseded_by_correction'),
                            fn (Builder $query) => $query->where(fn (Builder $done) => $done->where('e.state', 'resolved')->orWhere('f.status', 'superseded_by_correction'))))
                    ->orWhere(fn (Builder $calendar) => $calendar->whereIn('e.kind', CalendarInbox::KINDS)
                        ->when($open, fn (Builder $query) => $query->whereNull('n.read_at'), fn (Builder $query) => $query->whereNotNull('n.read_at')))
                    ->orWhere(fn (Builder $attendance) => $attendance->whereIn('e.kind', [...AttendanceInbox::KINDS, ...AttendanceExportInbox::KINDS, ...AnnouncementInbox::KINDS, ...ArgoReportInbox::KINDS])
                        ->when($open, fn (Builder $query) => $query->whereNull('n.read_at'), fn (Builder $query) => $query->whereNotNull('n.read_at'))));
            }
            $items = $query->orderByDesc('n.created_at')->orderByDesc('n.id')->paginate(self::PER_PAGE, [
                'n.id', 'n.title_key', 'n.safe_summary', 'n.created_at', 'n.acknowledged_at', 'n.read_at',
                'e.kind', 'e.state', 'e.finance_notification_id', 'e.ground_trip_reminder_id', 'e.calendar_event_revision_id',
                'e.attendance_adjustment_id', 'e.attendance_event_id', 'e.attendance_export_request_id', 'e.announcement_id', 'e.argo_report_id',
            ], 'page', $filters['page']);
            $items->setCollection($this->present($items->getCollection(), $viewer, $now, $user));

            return $items;
        });
    }

    /** The user's unfollowed reminders of the order's current version whose trip has not started yet. */
    public function pendingReminders(Session $session): int
    {
        return $this->sessions->transactionAsCurrent($session, fn (object $user): int => $this->own($user)->where('e.kind', GroundReminders::KIND)->whereNull('n.acknowledged_at')
            ->whereColumn('r.order_version', 'g.version')->whereColumn('r.trip_at_utc', 'g.trip_at_utc')->whereColumn('r.offset_hours', 'g.reminder_offset_hours')
            ->where('r.trip_at_utc', '>', DB::raw('UTC_TIMESTAMP(6)'))->count());
    }

    /**
     * Staff bell includes only personal calendar, attendance, announcement and Argo report unread marks (export notices count as attendance;
     * every announcement notice in the total, unread active publications for the Announcements menu); Owner keeps its
     * calendar-only endpoint.
     */
    public function summary(Session $session): array
    {
        $calendar = $this->calendar->unreadForStaff($session);
        $attendance = $this->attendance->unread($session) + $this->exports->unread($session);
        $announcements = $this->announcements->unread($session);
        $published = $this->announcements->attention($session);

        return ['unread_calendar' => $calendar, 'unread_attendance' => $attendance, 'unread_total' => $calendar + $attendance + $announcements + $this->reports->unread($session),
            'unread_announcements' => $published['unread'], 'latest_announcement' => $published['latest']];
    }

    /** Reuse the inbox's current permission-derived links; opening this list never marks or follows anything. */
    public function menu(Session $session): Collection
    {
        return $this->page($session, ['type' => null, 'status' => null, 'page' => 1])->getCollection()->take(5);
    }

    /** Only personal read marks; finance state and trip acknowledgement deliberately remain independent. */
    public function readAll(Session $session): int
    {
        return $this->sessions->transactionAsCurrent($session, fn (object $user): int => $this->own($user)
            ->whereIn('e.kind', [...CalendarInbox::KINDS, ...AttendanceInbox::KINDS, ...AttendanceExportInbox::KINDS, ...AnnouncementInbox::KINDS, ...ArgoReportInbox::KINDS])
            ->whereNull('n.read_at')->update(['n.read_at' => DB::raw('GREATEST(n.created_at, UTC_TIMESTAMP(6))')]));
    }

    /** No action badge after a department/role change, even though the personal inbox history remains. */
    public function financeAttentionForHead(Session $session): ?int
    {
        return $this->sessions->transactionAsCurrent($session, function (object $user): ?int {
            $viewer = GroundReminders::viewer($user);
            if (! $viewer->role_is_system || $viewer->role !== 'department_head' || ! $viewer->department_active
                || ! in_array($viewer->department_code, ['VISA', 'RESERVATIONS'], true)) {
                return null;
            }

            return $this->financeAttention($user)->where('f.department_id', $viewer->current_department_id)->count();
        });
    }

    public function read(Session $session, int $id): string
    {
        $status = $this->attendance->read($session, $id);
        if ($status === 'not_found') {
            $status = $this->exports->read($session, $id);
        }
        if ($status === 'not_found') {
            $status = $this->announcements->read($session, $id);
            if ($status !== 'not_found') {
                return 'announcement_'.$status;
            }
            $status = $this->reports->read($session, $id);

            return $status === 'not_found' ? $this->calendar->readForStaff($session, $id) : 'argo_report_'.$status;
        }

        return $status === 'not_found' ? $this->calendar->readForStaff($session, $id) : 'attendance_'.$status;
    }

    /** Open finance attention events in this recipient's own inbox, never all events of the department. */
    public function pendingFinanceAttention(Session $session): int
    {
        // This financial count also runs in the finance-only schema rollback gate, before ground reminder columns exist.
        return $this->sessions->transactionAsCurrent($session, fn (object $user): int => $this->financeAttention($user)->count());
    }

    private function financeAttention(object $user): Builder
    {
        return DB::connection('mariadb')
            ->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
            ->join('finance_notifications as f', 'f.id', '=', 'e.finance_notification_id')->where('n.recipient_user_id', $user->id)
            ->where('e.kind', self::TYPES['finance_failure'])->where('e.state', 'open')->where('f.status', '<>', 'superseded_by_correction');
    }

    /**
     * Marks the user's own reminder row followed once. Another user's row, a missing row and a finance row are all 'not_found',
     * so nothing about them leaks; a row already followed keeps its first time.
     *
     * @return string followed, already, not_current or not_found
     */
    public function follow(Session $session, int $id): string
    {
        return $this->sessions->transactionAsCurrent($session, function (object $user) use ($id): string {
            $database = DB::connection('mariadb');
            $row = $database->table('user_notifications')->where('id', $id)->where('recipient_user_id', $user->id)->lockForUpdate()->first(['id', 'notification_event_id', 'acknowledged_at']);
            if ($row === null || $database->table('notification_events')->where('id', $row->notification_event_id)->value('kind') !== GroundReminders::KIND) {
                return 'not_found';
            }
            if ($row->acknowledged_at !== null) {
                return 'already';
            }
            $reminder = $database->table('notification_events as e')->join('ground_trip_reminders as r', 'r.id', '=', 'e.ground_trip_reminder_id')
                ->join('ground_transport_orders as g', 'g.id', '=', 'r.ground_transport_order_id')->where('e.id', $row->notification_event_id)->lockForUpdate()
                ->first(['r.order_version', 'r.trip_at_utc', 'r.offset_hours', 'g.version', 'g.trip_at_utc as current_trip_at_utc', 'g.reminder_offset_hours as current_offset_hours']);
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            if (! $this->current($reminder) || $reminder->trip_at_utc <= $now) {
                return 'not_current';
            }
            $database->table('user_notifications')->where('id', $id)->whereNull('acknowledged_at')
                ->update(['acknowledged_at' => DB::raw('GREATEST(created_at, UTC_TIMESTAMP(6))')]);

            return 'followed';
        });
    }

    private function own(object $user): Builder
    {
        return AttendanceExportInbox::ownOnly(DB::connection('mariadb')->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
            ->leftJoin('finance_notifications as f', 'f.id', '=', 'e.finance_notification_id')
            ->leftJoin('ground_trip_reminders as r', 'r.id', '=', 'e.ground_trip_reminder_id')->leftJoin('ground_transport_orders as g', 'g.id', '=', 'r.ground_transport_order_id')
            ->where('n.recipient_user_id', $user->id)->whereIn('e.kind', [...array_values(self::TYPES), 'calendar_scope_removed', 'attendance_auto_closed', 'attendance_missing_checkin', ...AttendanceExportInbox::KINDS, ...AnnouncementInbox::KINDS, ...ArgoReportInbox::KINDS])
            ->where(fn (Builder $scope) => $scope->whereNotIn('e.kind', AttendanceInbox::KINDS)->orWhere('e.attendance_user_id', $user->id)), $user);
    }

    /**
     * Display rows. A reminder shows passenger, route and the order link only while the viewer may read the order now; a
     * finance failure links its tracking page for a current head of its department, the record page for its creator still in
     * that department, and nothing otherwise.
     */
    private function present(Collection $rows, object $viewer, string $now, object $user): Collection
    {
        $database = DB::connection('mariadb');
        $reminders = $database->table('ground_trip_reminders as r')->join('ground_transport_orders as g', 'g.id', '=', 'r.ground_transport_order_id')
            ->whereIn('r.id', $rows->pluck('ground_trip_reminder_id')->filter()->all())
            ->get(['r.id', 'r.order_version', 'r.trip_at_utc', 'r.offset_hours', 'g.public_id', 'g.version', 'g.department_id', 'g.creator_user_id',
                'g.passenger_name', 'g.origin_location', 'g.destination_location', 'g.trip_at_utc as current_trip_at_utc', 'g.reminder_offset_hours as current_offset_hours'])->keyBy('id');
        $notices = $database->table('finance_notifications as f')->leftJoin('visa_requests as v', 'v.id', '=', 'f.visa_request_id')
            ->leftJoin('air_tickets as t', 't.id', '=', 'f.air_ticket_id')->leftJoin('ground_transport_orders as g', 'g.id', '=', 'f.ground_transport_order_id')
            ->whereIn('f.id', $rows->pluck('finance_notification_id')->filter()->all())
            ->get(['f.id', 'f.department_id', 'f.creator_user_id', 'f.status', 'v.public_id as visa_id', 't.public_id as ticket_id', 'g.public_id as ground_id'])->keyBy('id');

        $calendar = $this->calendar->present($rows->whereIn('kind', CalendarInbox::KINDS), $user)->keyBy('id');
        $attendance = $this->attendance->present($rows->whereIn('kind', AttendanceInbox::KINDS), $user)->keyBy('id');
        $exports = $this->exports->present($rows->whereIn('kind', AttendanceExportInbox::KINDS), $user)->keyBy('id');
        $announcements = $this->announcements->present($rows->whereIn('kind', AnnouncementInbox::KINDS), $user)->keyBy('id');
        $reports = $this->reports->present($rows->whereIn('kind', ArgoReportInbox::KINDS), $user)->keyBy('id');

        return $rows->map(function (object $row) use ($reminders, $notices, $viewer, $now, $calendar, $attendance, $exports, $announcements, $reports): object {
            if (in_array($row->kind, CalendarInbox::KINDS, true)) {
                return $calendar->get($row->id);
            }
            if (in_array($row->kind, AttendanceInbox::KINDS, true)) {
                return $attendance->get($row->id);
            }
            if (in_array($row->kind, AttendanceExportInbox::KINDS, true)) {
                return $exports->get($row->id);
            }
            if (in_array($row->kind, AnnouncementInbox::KINDS, true)) {
                return $announcements->get($row->id);
            }
            if (in_array($row->kind, ArgoReportInbox::KINDS, true)) {
                return $reports->get($row->id);
            }
            $item = (object) ['id' => (int) $row->id, 'title_key' => $row->title_key, 'summary' => $row->safe_summary, 'created_at' => $row->created_at,
                'followed_at' => $row->acknowledged_at, 'open' => null, 'details' => null];
            if ($row->kind === GroundReminders::KIND) {
                $reminder = $reminders->get($row->ground_trip_reminder_id);
                $item->type = 'ground_trip';
                $item->trip_local = GroundReminders::local($reminder->trip_at_utc);
                $item->offset_hours = (int) $reminder->offset_hours;
                $item->timing = match (true) {
                    ! $this->current($reminder) => 'outdated',
                    $reminder->trip_at_utc <= $now => 'trip_passed',
                    default => 'upcoming',
                };
                $item->followable = $row->acknowledged_at === null && $item->timing === 'upcoming';
                if ($item->timing !== 'outdated' && GroundReminders::readable($viewer, $reminder)) {
                    $item->details = ['public_id' => $reminder->public_id, 'passenger' => $reminder->passenger_name,
                        'origin' => $reminder->origin_location, 'destination' => $reminder->destination_location];
                    $item->open = ['staff.reservation-ground.show', ['publicId' => $reminder->public_id]];
                }

                return $item;
            }
            if ($row->kind !== self::TYPES['finance_failure']) {
                throw new \LogicException('Unsupported notification kind.');
            }
            $notice = $notices->get($row->finance_notification_id);
            $item->type = 'finance_failure';
            $item->state = $notice->status === 'superseded_by_correction' ? 'superseded' : ($row->state === 'resolved' ? 'resolved' : 'open');
            $item->followable = false;
            $sameDepartment = $viewer->department_active && $viewer->current_department_id === (int) $notice->department_id;
            if ($sameDepartment && $viewer->role_is_system && $viewer->role === 'department_head') {
                $item->open = ['staff.finance-delivery.show', ['id' => (int) $notice->id]];
            } elseif ($sameDepartment && $viewer->id === (int) $notice->creator_user_id) {
                $item->open = match (true) {
                    $notice->ticket_id !== null => ['staff.reservation-tickets.show', ['publicId' => $notice->ticket_id]],
                    $notice->ground_id !== null => ['staff.reservation-ground.show', ['publicId' => $notice->ground_id]],
                    default => ['staff.visa-requests.show', ['publicId' => $notice->visa_id]],
                };
            }

            return $item;
        });
    }

    /** An inbox snapshot must never combine its old trip time with a corrected order's current route. */
    private function current(object $reminder): bool
    {
        return (int) $reminder->order_version === (int) $reminder->version && $reminder->trip_at_utc === $reminder->current_trip_at_utc
            && (int) $reminder->offset_hours === (int) $reminder->current_offset_hours;
    }
}
