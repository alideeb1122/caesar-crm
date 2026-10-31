<?php

namespace App\Calendar;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Selected recipients are locked as currently eligible inside the caller's command transaction; no permission of its own. */
final class CalendarAudience
{
    /** A head may only target users of its current department; HR and the Owner may target any eligible user. */
    public function requireAudience(object $viewer, array $draft): void
    {
        $database = DB::connection('mariadb');
        $departments = $database->table('departments')->whereIn('id', $draft['department_ids'])->where('status', 'active')
            ->orderBy('id')->sharedLock()->get(['id']);
        if ($departments->count() !== count($draft['department_ids'])) {
            throw ValidationException::withMessages(['department_ids' => [__('calendar.audience_unavailable')]]);
        }
        $users = $database->table('users as u')->join('roles as r', 'r.id', '=', 'u.current_role_id')
            ->leftJoin('departments as d', 'd.id', '=', 'u.current_department_id')
            ->whereIn('u.id', $draft['user_ids'])->where('u.status', 'active')->where('r.is_system', 1)
            ->where(fn ($eligible) => $eligible->where('r.key', 'owner')->orWhere(fn ($staff) => $staff->where('d.status', 'active')
                ->whereIn('r.key', ['employee', 'department_head', 'hr'])))
            ->when($viewer->role === 'department_head', fn ($query) => $query->where('u.current_department_id', $viewer->department_id))
            ->orderBy('u.id')->sharedLock()->get(['u.id']);
        if ($users->count() !== count($draft['user_ids'])) {
            throw ValidationException::withMessages(['user_ids' => [__('calendar.audience_unavailable')]]);
        }
    }

    /**
     * D-266 boundary after a change to an existing event. An unchanged audience (type and canonical IDs) keeps the current
     * boundary, so a content edit never releases it for a recipient who has since moved. A new audience of a head-origin
     * event stays bounded to the creation department only when it is exactly that department or users all currently in it
     * (rows locked with their eligibility by requireAudience); any broader Owner retarget clears it. HR/Owner origins stay NULL.
     */
    public function boundary(object $event, array $draft): ?int
    {
        $database = DB::connection('mariadb');
        $current = [
            'department_ids' => $database->table('calendar_event_departments')->where('event_id', $event->id)->orderBy('department_id')->pluck('department_id')->map(fn ($id): int => (int) $id)->all(),
            'user_ids' => $database->table('calendar_event_users')->where('event_id', $event->id)->orderBy('user_id')->pluck('user_id')->map(fn ($id): int => (int) $id)->all(),
        ];
        if ($draft['audience'] === $event->audience && $draft['department_ids'] === $current['department_ids'] && $draft['user_ids'] === $current['user_ids']) {
            return $event->audience_department_id === null ? null : (int) $event->audience_department_id;
        }
        $department = $event->owner_department_id === null ? null : (int) $event->owner_department_id;
        $bounded = $department !== null && match ($draft['audience']) {
            'departments' => $draft['department_ids'] === [$department],
            'users' => $database->table('users')->whereIn('id', $draft['user_ids'])->where('current_department_id', $department)
                ->sharedLock()->count() === count($draft['user_ids']),
            default => false,
        };

        return $bounded ? $department : null;
    }

    /**
     * The actual current audience of an event, as recipient ID => preferred locale in ID order (D-265, D-268). Only active
     * users the calendar viewer accepts: the Owner, or staff of an active current department (HR only inside HR). Read
     * rights are not a subscription: the Owner is included only by company or by explicit selection, never by departments,
     * and no creator or observer is added for being one. A current boundary also limits explicit users. Plain reads: user
     * rows are not locked, so a company-wide notice never queues behind every user's session lock.
     *
     * @return array<int, string>
     */
    public function recipients(int $eventId): array
    {
        $database = DB::connection('mariadb');
        $event = $database->table('calendar_events')->where('id', $eventId)->first(['id', 'audience', 'audience_department_id']);

        return $database->table('users as u')->join('roles as r', 'r.id', '=', 'u.current_role_id')
            ->leftJoin('departments as d', 'd.id', '=', 'u.current_department_id')
            ->where('u.status', 'active')->where('r.is_system', 1)
            ->where(fn ($eligible) => $eligible->where('r.key', 'owner')->orWhere(fn ($staff) => $staff->where('d.status', 'active')
                ->where(fn ($role) => $role->whereIn('r.key', ['employee', 'department_head'])
                    ->orWhere(fn ($hr) => $hr->where('r.key', 'hr')->whereRaw("BINARY d.code = 'HR'")))))
            ->when($event->audience_department_id !== null, fn ($query) => $query->where('u.current_department_id', $event->audience_department_id))
            ->when($event->audience === 'departments', fn ($query) => $query->where('r.key', '<>', 'owner')
                ->whereIn('u.current_department_id', fn ($target) => $target->select('department_id')->from('calendar_event_departments')->where('event_id', $eventId)))
            ->when($event->audience === 'users', fn ($query) => $query
                ->whereIn('u.id', fn ($target) => $target->select('user_id')->from('calendar_event_users')->where('event_id', $eventId)))
            ->orderBy('u.id')->pluck('u.preferred_locale', 'u.id')->mapWithKeys(fn ($locale, $id): array => [(int) $id => $locale])->all();
    }

    /** Replaces the current recipients; earlier recipients stay in the immutable revision snapshots. */
    public function saveAudience(int $eventId, array $draft): void
    {
        foreach (['department_ids' => ['calendar_event_departments', 'department_id'], 'user_ids' => ['calendar_event_users', 'user_id']] as $field => [$table, $column]) {
            DB::connection('mariadb')->table($table)->where('event_id', $eventId)->delete();
            if ($draft[$field] !== []) {
                DB::connection('mariadb')->table($table)->insert(array_map(fn (int $targetId): array => ['event_id' => $eventId, $column => $targetId], $draft[$field]));
            }
        }
    }
}
