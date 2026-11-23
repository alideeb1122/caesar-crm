<?php

namespace App\Calendar\GoogleMeet;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The CRM side of a meeting link. record() runs inside the calendar command transaction and only notes the version Google must
 * reflect; no Google call ever happens inside that transaction (GoogleMeetSync does it after the commit). New meetings get a
 * link only while Google Meet is configured; an existing link record always follows later updates and the cancellation.
 */
final class GoogleMeetLinks
{
    public const LABEL = 'meeting';

    public function __construct(private readonly GoogleOAuthClient $oauth) {}

    /** Called after the calendar row holds $version; $label is the label of that version. */
    public function record(int $eventId, string $label, int $version, string $now, bool $directJoin = false): void
    {
        $database = DB::connection('mariadb');
        $row = $database->table('google_meet_events')->where('calendar_event_id', $eventId)->lockForUpdate()->first(['calendar_event_id']);
        if ($row !== null) {
            if ($label !== self::LABEL) {
                // Relabelling would orphan a live Google event and link; the publisher cancels the meeting instead.
                throw ValidationException::withMessages(['label' => [__('google_meet.label_locked')]]);
            }
            $database->table('google_meet_events')->where('calendar_event_id', $eventId)->update([
                'desired_version' => $version, 'state' => 'pending', 'attempts' => 0, 'last_error' => null, 'next_attempt_at' => $now, 'updated_at' => $now,
            ]);

            return;
        }
        if ($label === self::LABEL && $this->oauth->configured()) {
            $database->table('google_meet_events')->insert([
                'calendar_event_id' => $eventId, 'google_event_id' => 'caesar'.bin2hex(random_bytes(16)), 'desired_version' => $version,
                'state' => 'pending', 'attempts' => 0, 'direct_join' => $directJoin, 'next_attempt_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** For an already authorized event view only: the link state, never any Google identifier other than the join URL. */
    public function forEvent(int $eventId): ?object
    {
        return DB::connection('mariadb')->table('google_meet_events')->where('calendar_event_id', $eventId)
            ->first(['state', 'meet_url', 'last_error']);
    }
}
