<?php

namespace App\Calendar;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CalendarFeed
{
    public function __construct(private readonly CalendarAccess $access) {}

    /** $filters requires from/until (local dates, exclusive until), optional label and page. */
    public function forStaff(Session $session, array $filters): LengthAwarePaginator
    {
        return $this->access->asStaff($session, fn (object $viewer): LengthAwarePaginator => $this->page($viewer, $filters));
    }

    public function forOwner(Session $session, array $filters): LengthAwarePaginator
    {
        return $this->access->asOwner($session, fn (object $viewer): LengthAwarePaginator => $this->page($viewer, $filters));
    }

    public function detailForStaff(Session $session, int $id): ?object
    {
        return $this->access->asStaff($session, fn (object $viewer): ?object => $this->detail($viewer, $id));
    }

    public function detailForOwner(Session $session, int $id): ?object
    {
        return $this->access->asOwner($session, fn (object $viewer): ?object => $this->detail($viewer, $id));
    }

    private function page(object $viewer, array $filters): LengthAwarePaginator
    {
        if (! is_string($filters['from'] ?? null) || ! is_string($filters['until'] ?? null)
            || (isset($filters['label']) && ! in_array($filters['label'], CalendarInput::LABELS, true))
            || (isset($filters['page']) && (! is_int($filters['page']) || $filters['page'] < 1 || $filters['page'] > 10000))) {
            throw ValidationException::withMessages(['range' => [__('calendar.range_invalid')]]);
        }
        $range = CalendarRange::normalize($filters['from'], $filters['until']);
        $query = $this->access->visible(DB::connection('mariadb')->table('calendar_events'), $viewer)->where('status', 'active')
            ->where(fn (Builder $timing) => $timing
                ->where(fn (Builder $days) => $days->where('all_day', 1)->where('start_date', '<', $range['until_date'])->where('end_date', '>=', $range['from_date']))
                ->orWhere(fn (Builder $times) => $times->where('all_day', 0)->where('starts_at_utc', '<', $range['until_utc'])->where('ends_at_utc', '>', $range['from_utc'])));
        if (isset($filters['label'])) {
            $query->where('label', $filters['label']);
        }

        return $query->orderBy('id')->paginate(100, ['id', 'title', 'label', 'all_day', 'start_date', 'end_date', 'starts_at_utc', 'ends_at_utc', 'version'], 'page', $filters['page'] ?? 1);
    }

    private function detail(object $viewer, int $id): ?object
    {
        $event = $this->access->visible(DB::connection('mariadb')->table('calendar_events'), $viewer)->where('id', $id)->first();
        if ($event !== null) {
            unset($event->creation_command_id);
            // Audience identifiers are management input, not an automatically public guest list.
            if ($viewer->role === 'owner' || (int) $event->creator_user_id === $viewer->id) {
                $event->department_ids = DB::connection('mariadb')->table('calendar_event_departments')->where('event_id', $id)->orderBy('department_id')->pluck('department_id')->map(fn ($id): int => (int) $id)->all();
                $event->user_ids = DB::connection('mariadb')->table('calendar_event_users')->where('event_id', $id)->orderBy('user_id')->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
            }
        }

        return $event;
    }
}
