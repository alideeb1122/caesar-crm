<?php

namespace App\Notifications;

use App\Announcements\AnnouncementAccess;
use App\Announcements\Announcements;
use App\Identity\StaffSessions;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ADMIN-ANNOUNCEMENTS notices in the staff inbox. Stored summaries are generic; the title and the link are shown only while
 * the announcement is still active and the reader is still an eligible recipient of it, so a withdrawn announcement is never
 * reopened from an old notice. Marking a notice read (alone or with read-all) never records that the announcement itself
 * was opened: only Announcements::open does.
 */
final class AnnouncementInbox
{
    public const KINDS = Announcements::KINDS;

    public function __construct(
        private readonly StaffSessions $staff,
        private readonly AnnouncementAccess $access,
    ) {}

    public function unread(Session $session): int
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): int => $this->own($user)->whereNull('n.read_at')->count());
    }

    /**
     * The Announcements menu badge: unread publication notices of announcements still active, and the newest such notice id
     * (the browser's sound cue only plays for an id above the last one it saw). Withdrawal notices count in the bell only.
     *
     * @return array{unread: int, latest: ?int}
     */
    public function attention(Session $session): array
    {
        return $this->staff->transactionAsCurrent($session, function (object $user): array {
            $row = $this->own($user)->join('announcements as a', 'a.id', '=', 'e.announcement_id')->where('e.kind', 'announcement_published')
                ->where('a.status', 'active')->whereNull('n.read_at')->selectRaw('COUNT(*) AS unread, MAX(n.id) AS latest')->first();

            return ['unread' => (int) $row->unread, 'latest' => $row->latest === null ? null : (int) $row->latest];
        });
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

    /** Receives only the current user's own rows, within NotificationCenter's fresh session transaction. */
    public function present(Collection $rows, object $user): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }
        $viewer = $this->access->viewer($user);
        $open = $viewer === null || $viewer->role === 'owner' ? collect() : $this->access->received(DB::connection('mariadb')->table('announcements as a'), $viewer)
            ->whereIn('a.id', $rows->pluck('announcement_id')->filter()->all())->pluck('a.title', 'a.id');

        return $rows->map(function (object $row) use ($open): object {
            $title = $row->kind === 'announcement_published' ? $open->get($row->announcement_id) : null;

            return (object) [
                'id' => (int) $row->id, 'type' => 'announcement', 'title_key' => $row->title_key, 'summary' => $row->safe_summary,
                'created_at' => $row->created_at, 'read_at' => $row->read_at, 'state' => $row->read_at === null ? 'unread' : 'read',
                'followed_at' => null, 'followable' => false, 'open_key' => 'announcements.open',
                'details' => $title === null ? null : ['title' => $title],
                'open' => $title === null ? null : ['staff.announcements.show', ['id' => (int) $row->announcement_id]],
            ];
        });
    }

    private function own(object $user): Builder
    {
        return DB::connection('mariadb')->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
            ->where('n.recipient_user_id', $user->id)->whereIn('e.kind', self::KINDS);
    }
}
