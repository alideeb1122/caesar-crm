<?php

namespace App\Notifications;

use App\Calendar\CalendarAccess;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use App\Reservations\ReservationStorageHealth;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Calendar rows in the shared inbox: snapshots stay generic and every detail uses today's permission. The Owner's inbox, bell
 * badge and read marks also carry the RES-B2-30 storage alerts (ReservationStorageHealth::KINDS). They exist only for Owners,
 * staff queries never name those kinds, and they show only their stored title and summary, with no link.
 */
final class CalendarInbox
{
    public const KINDS = ['calendar_event', 'calendar_scope_removed'];

    public const OWNER_KINDS = [...self::KINDS, ...ReservationStorageHealth::KINDS];

    public function __construct(
        private readonly CalendarAccess $access,
        private readonly StaffSessions $staff,
        private readonly OwnerSessions $owners,
    ) {}

    public function pageForOwner(Session $session, array $filters): LengthAwarePaginator
    {
        return $this->owners->transactionAsCurrent($session, function (object $user) use ($filters): LengthAwarePaginator {
            $query = $this->own($user, self::OWNER_KINDS);
            if ($filters['type'] !== null) {
                $query->whereIn('e.kind', $filters['type'] === 'calendar' ? self::KINDS : []);
            }
            if ($filters['status'] !== null) {
                $filters['status'] === 'open' ? $query->whereNull('n.read_at') : $query->whereNotNull('n.read_at');
            }
            $page = $query->orderByDesc('n.created_at')->orderByDesc('n.id')->paginate(NotificationCenter::PER_PAGE, [
                'n.id', 'n.title_key', 'n.safe_summary', 'n.created_at', 'n.read_at', 'n.acknowledged_at',
                'e.kind', 'e.calendar_event_revision_id',
            ], 'page', $filters['page']);
            $page->setCollection($this->present($page->getCollection(), $user));

            return $page;
        });
    }

    public function unreadForStaff(Session $session): int
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): int => $this->own($user)->whereNull('n.read_at')->count());
    }

    public function unreadForOwner(Session $session): int
    {
        return $this->owners->transactionAsCurrent($session, fn (object $user): int => $this->own($user, self::OWNER_KINDS)->whereNull('n.read_at')->count());
    }

    public function readForStaff(Session $session, int $id): string
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): string => $this->read($user, $id));
    }

    public function readForOwner(Session $session, int $id): string
    {
        return $this->owners->transactionAsCurrent($session, fn (object $user): string => $this->read($user, $id, self::OWNER_KINDS));
    }

    public function readAllForOwner(Session $session): int
    {
        return $this->owners->transactionAsCurrent($session, function (object $user): int {
            return $this->own($user, self::OWNER_KINDS)->whereNull('n.read_at')
                ->update(['n.read_at' => DB::raw('GREATEST(n.created_at, UTC_TIMESTAMP(6))')]);
        });
    }

    /** Caller supplies only rows of this viewer's own inbox, already read under its current authenticated session. */
    public function present(Collection $rows, object $user): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }
        $viewer = $this->access->eligibleViewer($user);
        $revisions = DB::connection('mariadb')->table('calendar_event_revisions')
            ->whereIn('id', $rows->pluck('calendar_event_revision_id')->filter()->all())->get(['id', 'event_id', 'action'])->keyBy('id');
        $events = $viewer === null ? collect() : $this->access->visible(DB::connection('mariadb')->table('calendar_events'), $viewer)
            ->whereIn('id', $revisions->pluck('event_id')->all())->get(['id', 'title', 'status'])->keyBy('id');

        return $rows->map(function (object $row) use ($viewer, $revisions, $events): object {
            if (in_array($row->kind, ReservationStorageHealth::KINDS, true)) {
                return (object) ['id' => (int) $row->id, 'type' => 'storage', 'title_key' => $row->title_key, 'summary' => $row->safe_summary,
                    'created_at' => $row->created_at, 'read_at' => $row->read_at, 'followed_at' => null, 'followable' => false,
                    'state' => $row->read_at === null ? 'unread' : 'read', 'action' => null, 'details' => null, 'open' => null];
            }
            $removed = $row->kind === 'calendar_scope_removed';
            $revision = $revisions->get($row->calendar_event_revision_id);
            $event = $removed ? null : $events->get($revision?->event_id);

            return (object) [
                'id' => (int) $row->id, 'type' => 'calendar', 'title_key' => $removed ? 'calendar_inbox.removed_title' : 'calendar_inbox.title',
                'summary' => $row->safe_summary, 'created_at' => $row->created_at, 'read_at' => $row->read_at,
                'followed_at' => null, 'followable' => false, 'state' => $row->read_at === null ? 'unread' : 'read',
                'action' => $removed ? 'removed' : $revision?->action,
                'details' => $event === null ? null : ['title' => $event->title, 'status' => $event->status],
                'open' => $event === null ? null : [($viewer->role === 'owner' ? 'owner' : 'staff').'.calendar.show', ['id' => (int) $event->id]],
            ];
        });
    }

    private function own(object $user, array $kinds = self::KINDS): Builder
    {
        return DB::connection('mariadb')->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
            ->where('n.recipient_user_id', $user->id)->whereIn('e.kind', $kinds);
    }

    private function read(object $user, int $id, array $kinds = self::KINDS): string
    {
        $row = $this->own($user, $kinds)->where('n.id', $id)->lockForUpdate()->first(['n.id', 'n.read_at']);
        if ($row === null) {
            return 'not_found';
        }
        if ($row->read_at !== null) {
            return 'already';
        }
        DB::connection('mariadb')->table('user_notifications')->where('id', $id)->whereNull('read_at')
            ->update(['read_at' => DB::raw('GREATEST(created_at, UTC_TIMESTAMP(6))')]);

        return 'read';
    }
}
