<?php

namespace App\Calendar;

use Illuminate\Support\Facades\DB;

/**
 * CAL2a internal notices for one accepted calendar revision, written inside the caller's command transaction, so a failure
 * rolls back the whole change. Recipients come from CalendarAudience::recipients; the actor never receives a notice about
 * their own action (D-269). Inbox rows carry fixed, generic text in the recipient's locale and a constant path that grants
 * nothing: never the title, place, description, link, reason or recipients. No mail, outbox or worker.
 */
final class CalendarNotifications
{
    private const CHUNK = 500;

    /**
     * Current recipients get one calendar_event notice for the action. Previous recipients outside the new audience get only
     * the generic calendar_scope_removed notice (D-267, D-269), whoever narrowed it. An empty set writes no shared event.
     *
     * @param  array<int, string>  $recipients  current recipient ID => locale after the change
     * @param  array<int, string>  $previous  recipient ID => locale before the change (empty on creation)
     */
    public function record(int $revisionId, string $action, int $actorId, array $recipients, array $previous, string $now): void
    {
        $this->publish($revisionId, 'calendar_event', $action, array_diff_key($recipients, [$actorId => true]), $now);
        $this->publish($revisionId, 'calendar_scope_removed', 'scope_removed', array_diff_key($previous, $recipients, [$actorId => true]), $now);
    }

    /** @param array<int, string> $recipients */
    private function publish(int $revisionId, string $kind, string $notice, array $recipients, string $now): void
    {
        if ($recipients === []) {
            return;
        }
        $database = DB::connection('mariadb');
        $eventId = (int) $database->table('notification_events')->insertGetId([
            'event_key' => 'calendar:'.$revisionId.':'.$kind, 'kind' => $kind, 'source_module' => 'calendar', 'department_id' => null,
            'calendar_event_revision_id' => $revisionId, 'state' => 'open', 'occurred_at' => $now,
        ]);
        $rows = [];
        foreach ($recipients as $userId => $locale) {
            $rows[] = [
                'notification_event_id' => $eventId, 'recipient_user_id' => $userId, 'title_key' => 'calendar_notices.'.$notice,
                'safe_summary' => __('calendar_notices.'.$notice.'_summary', [], $locale === 'en' ? 'en' : 'ar'),
                'target_path' => '/', 'priority' => 'normal', 'read_at' => null, 'created_at' => $now,
            ];
        }
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $database->table('user_notifications')->insert($chunk);
        }
    }
}
