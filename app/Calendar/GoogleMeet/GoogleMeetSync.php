<?php

namespace App\Calendar\GoogleMeet;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Brings Google in line with the CRM after the calendar transaction committed: a short locked claim, the Google calls outside
 * any transaction, then a short locked write of the outcome under the same claim. A claim expires, so a crashed run is
 * retried; the CRM-chosen event ID keeps every retry duplicate-safe. A version that changed meanwhile stays pending and is
 * processed again. Failures back off and stop after MAX_ATTEMPTS until the event changes or the Owner connects again; the
 * CRM event is never touched here.
 */
final class GoogleMeetSync
{
    public const MAX_ATTEMPTS = 20;

    private const CLAIM_SECONDS = 120;

    /** Minutes before the next attempt, by failed attempt count (last value repeats). */
    private const BACKOFF = [1, 2, 5, 10, 30, 60];

    private ?string $accessToken = null;

    public function __construct(
        private readonly GoogleMeetConnections $connections,
        private readonly GoogleOAuthClient $oauth,
        private readonly GoogleCalendarClient $calendar,
    ) {}

    /** Bounded scheduled run over due links. @return array{synced: int, pending: int, failed: int, skipped: int} */
    public function due(int $limit): array
    {
        $this->accessToken = null;
        $counts = ['synced' => 0, 'pending' => 0, 'failed' => 0, 'skipped' => 0];
        if (! $this->oauth->configured()) {
            // Disabled environments leave every link waiting instead of burning its attempts.
            return $counts;
        }
        $ids = DB::connection('mariadb')->table('google_meet_events')->where('state', 'pending')
            ->where('next_attempt_at', '<=', DB::raw('UTC_TIMESTAMP(6)'))->orderBy('next_attempt_at')->orderBy('calendar_event_id')
            ->limit($limit)->pluck('calendar_event_id');
        foreach ($ids as $id) {
            $counts[$this->process((int) $id)]++;
        }

        return $counts;
    }

    /** @return 'synced'|'pending'|'failed'|'skipped' */
    public function process(int $eventId): string
    {
        if (! $this->oauth->configured()) {
            return 'skipped';
        }
        $claim = $this->claim($eventId);
        if ($claim === null) {
            return 'skipped';
        }
        [$link, $event, $token] = $claim;
        try {
            $access = $this->access();
            if ($event->status === 'cancelled') {
                $this->calendar->cancel($access, $link->google_event_id, isset($link->external_guests_encrypted));
                $result = ['state' => 'ready', 'meet_url' => null, 'conference_id' => null, 'cancelled' => true];
            } elseif (isset($link->external_guests_encrypted)) {
                $guests = json_decode(Crypt::decryptString($link->external_guests_encrypted), true, 4, JSON_THROW_ON_ERROR);
                if ($link->remote_created_at === null) {
                    $result = $this->calendar->create($access, $link->google_event_id, $event);
                }
                if (! isset($result) || $result['state'] === 'ready') {
                    // A concurrent edit or cancellation must not notify a superseded list.
                    $current = DB::connection('mariadb')->table('google_meet_events')->where('calendar_event_id', $eventId)
                        ->where('claim_token', $token)->where('desired_version', $event->version)->where('claimed_until', '>', DB::raw('UTC_TIMESTAMP(6)'))->exists();
                    if (! $current) {
                        return $this->finish($eventId, $token, fn () => [['state' => 'pending'], 'pending']);
                    }
                    $result = $this->calendar->invite($access, $link->google_event_id, $event, $guests);
                }
            } else {
                $result = $link->remote_created_at === null ? $this->calendar->create($access, $link->google_event_id, $event)
                    : $this->calendar->update($access, $link->google_event_id, $event);
            }
        } catch (GoogleMeetFailure $failure) {
            Log::warning('google_meet_sync_failed', ['event' => $eventId, 'reason' => $failure->reason, 'status' => $failure->status]);

            return $this->fail($eventId, $token, $failure->reason);
        } catch (Throwable $error) {
            Log::warning('google_meet_sync_failed', ['event' => $eventId, 'exception' => $error::class]);

            return $this->fail($eventId, $token, 'google_unavailable');
        }

        return $this->succeed($eventId, $token, (int) $event->version, $result);
    }

    /** @return ?array{0: object, 1: object, 2: string} */
    private function claim(int $eventId): ?array
    {
        return DB::connection('mariadb')->transaction(function () use ($eventId): ?array {
            $database = DB::connection('mariadb');
            // Calendar changes lock the appointment first and then its Meet link.
            $event = $database->table('calendar_events')->where('id', $eventId)->sharedLock()
                ->first(['id', 'title', 'status', 'version', 'all_day', 'start_date', 'end_date', 'starts_at_utc', 'ends_at_utc']);
            if ($event === null) {
                return null;
            }
            $link = $database->table('google_meet_events')->where('calendar_event_id', $eventId)->lockForUpdate()->first();
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            if ($link === null || $link->state !== 'pending' || ($link->claimed_until !== null && $link->claimed_until > $now)) {
                return null;
            }
            $token = bin2hex(random_bytes(16));
            $database->table('google_meet_events')->where('calendar_event_id', $eventId)->update([
                'claim_token' => $token, 'claimed_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL '.self::CLAIM_SECONDS.' SECOND'),
            ]);

            return [$link, $event, $token];
        });
    }

    private function succeed(int $eventId, string $token, int $version, array $result): string
    {
        return $this->finish($eventId, $token, function (object $link, string $now) use ($version, $result): array {
            $done = $result['state'] === 'ready' && (int) $link->desired_version === $version;
            $values = ['remote_created_at' => $link->remote_created_at ?? (isset($result['cancelled']) ? null : $now),
                'attempts' => 0, 'last_error' => null, 'updated_at' => $now,
                'state' => $done ? 'synced' : 'pending', 'synced_version' => $done ? $version : $link->synced_version,
                // A conference Google is still creating is read again shortly; a newer version is processed at once.
                'next_attempt_at' => $done ? $now : ($result['state'] === 'pending' ? DB::raw('UTC_TIMESTAMP(6) + INTERVAL 30 SECOND') : $now)];
            if ($result['meet_url'] !== null) {
                $values += ['meet_url' => $result['meet_url'], 'conference_id' => $result['conference_id']];
            }

            return [$values, $values['state']];
        });
    }

    private function fail(int $eventId, string $token, string $reason): string
    {
        return $this->finish($eventId, $token, function (object $link, string $now) use ($reason): array {
            $attempts = (int) $link->attempts + 1;
            $minutes = self::BACKOFF[min($attempts, count(self::BACKOFF)) - 1];
            $state = $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending';

            return [['attempts' => $attempts, 'last_error' => $reason, 'state' => $state, 'updated_at' => $now,
                'next_attempt_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL '.$minutes.' MINUTE')], $state];
        });
    }

    /** Writes only under the same unexpired claim; a lost claim leaves the row to its current holder. */
    private function finish(int $eventId, string $token, callable $values): string
    {
        return DB::connection('mariadb')->transaction(function () use ($eventId, $token, $values): string {
            $database = DB::connection('mariadb');
            $link = $database->table('google_meet_events')->where('calendar_event_id', $eventId)->lockForUpdate()->first();
            if ($link === null || $link->claim_token === null || ! hash_equals($link->claim_token, $token)) {
                return 'skipped';
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            [$update, $state] = $values($link, $now);
            // record() may have raised the desired version during the call: never mark that newer version synced.
            $database->table('google_meet_events')->where('calendar_event_id', $eventId)->update($update + ['claim_token' => null, 'claimed_until' => null]);

            return $state === 'synced' ? 'synced' : ($state === 'failed' ? 'failed' : 'pending');
        });
    }

    private function access(): string
    {
        if ($this->accessToken === null) {
            try {
                $this->accessToken = $this->oauth->accessToken($this->connections->refreshToken());
            } catch (GoogleMeetFailure $failure) {
                if ($failure->reason === 'reauth_required') {
                    $this->connections->markReauthRequired();
                }
                throw $failure;
            }
        }

        return $this->accessToken;
    }
}
