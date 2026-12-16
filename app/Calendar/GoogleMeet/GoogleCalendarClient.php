<?php

namespace App\Calendar\GoogleMeet;

use App\Calendar\CalendarInput;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Google Calendar v3 events on the organizer's primary calendar, fixed endpoints only. The CRM sends the title and period, never
 * a description or location. Only explicit guest lists are shared after Meet is ready. The event ID chosen by the CRM is
 * also the conference requestId, so retried inserts are duplicate-safe. Only a canonical meet.google.com video URL is accepted.
 */
final class GoogleCalendarClient
{
    public const EVENTS_URL = 'https://www.googleapis.com/calendar/v3/calendars/primary/events';

    public const MEET_URL = '/\Ahttps:\/\/meet\.google\.com\/[a-z]{3}-[a-z]{4}-[a-z]{3}\z/';

    /**
     * Creates the event with a Meet request; an existing event with the same ID (an earlier attempt that did succeed) is
     * updated instead, which keeps its conference.
     *
     * @return array{state: 'ready'|'pending', meet_url: ?string, conference_id: ?string}
     */
    public function create(#[SensitiveParameter] string $token, string $id, object $event): array
    {
        $response = $this->send(fn () => $this->http($token)->post(self::EVENTS_URL.'?conferenceDataVersion=1&sendUpdates=none', $this->body($event) + [
            'id' => $id,
            'conferenceData' => ['createRequest' => ['requestId' => $id, 'conferenceSolutionKey' => ['type' => 'hangoutsMeet']]],
        ]));
        if ($response->status() === 409) {
            return $this->update($token, $id, $event);
        }

        return $this->conference($this->resource($response), $id);
    }

    /** Same event and conference, new title or period; a manually deleted event is restored by status=confirmed. */
    public function update(#[SensitiveParameter] string $token, string $id, object $event): array
    {
        $response = $this->send(fn () => $this->http($token)->patch(self::EVENTS_URL.'/'.$id.'?conferenceDataVersion=1&sendUpdates=none',
            $this->body($event) + ['status' => 'confirmed']));
        if (in_array($response->status(), [404, 410], true)) {
            throw new GoogleMeetFailure('remote_missing', $response->status());
        }

        return $this->conference($this->resource($response), $id);
    }

    /** Cancels the Google event; an event that never existed or is already gone counts as done. */
    public function cancel(#[SensitiveParameter] string $token, string $id, bool $notify = false): void
    {
        $response = $this->send(fn () => $this->http($token)->delete(self::EVENTS_URL.'/'.$id.'?sendUpdates='.($notify ? 'all' : 'none')));
        if (! $response->successful() && ! in_array($response->status(), [404, 410], true)) {
            $this->resource($response);
        }
    }

    /** Set the exact guest list only once a verified Meet URL exists. A version marker and If-Match protect retries. */
    public function invite(#[SensitiveParameter] string $token, string $id, object $event, array $guests): array
    {
        $url = self::EVENTS_URL.'/'.$id;
        $remote = $this->resource($this->send(fn () => $this->http($token)->get($url)));
        $conference = $this->conference($remote, $id);
        $version = (string) $event->version;
        $last = $remote['extendedProperties']['private']['caesarVersion'] ?? null;
        $digest = hash('sha256', json_encode([$this->body($event), $guests], JSON_THROW_ON_ERROR));
        if ($conference['state'] !== 'ready' || $last === $version) {
            return $conference;
        }
        if (! is_string($remote['etag'] ?? null) || (int) $last > (int) $version || ! empty($remote['attendeesOmitted'])) {
            throw new GoogleMeetFailure('invalid_response');
        }
        if (($remote['extendedProperties']['private']['caesarDigest'] ?? null) === $digest) {
            return $conference;
        }
        $existing = [];
        foreach ($remote['attendees'] ?? [] as $person) {
            if (isset($person['email']) && empty($person['organizer'])) {
                $existing[strtolower($person['email'])] = $person['responseStatus'] ?? 'needsAction';
            }
        }
        $attendees = [];
        foreach ($guests as $email) {
            $attendees[] = ['email' => $email, 'responseStatus' => $existing[$email] ?? 'needsAction'];
        }
        $payload = $this->body($event) + [
            'attendees' => $attendees, 'guestsCanSeeOtherGuests' => false, 'guestsCanInviteOthers' => false, 'guestsCanModify' => false,
            'extendedProperties' => ['private' => ['caesarVersion' => $version, 'caesarDigest' => $digest]],
        ];
        $response = $this->send(fn () => $this->http($token)->withHeaders(['If-Match' => $remote['etag']])
            ->patch($url.'?conferenceDataVersion=1&sendUpdates=all', $payload));

        return $this->conference($this->resource($response), $id);
    }

    /** Google ends an all-day event on the exclusive next day; CRM all-day ends are inclusive. Times are sent in UTC. */
    private function body(object $event): array
    {
        if ((int) $event->all_day === 1) {
            $end = (new DateTimeImmutable($event->end_date, new DateTimeZone(CalendarInput::TIMEZONE)))->modify('+1 day')->format('Y-m-d');
            $period = ['start' => ['date' => $event->start_date], 'end' => ['date' => $end]];
        } else {
            $utc = fn (string $value): string => (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
            $period = ['start' => ['dateTime' => $utc($event->starts_at_utc), 'timeZone' => CalendarInput::TIMEZONE],
                'end' => ['dateTime' => $utc($event->ends_at_utc), 'timeZone' => CalendarInput::TIMEZONE]];
        }

        return ['summary' => $event->title] + $period;
    }

    /** @return array{state: 'ready'|'pending', meet_url: ?string, conference_id: ?string} */
    private function conference(array $resource, string $id): array
    {
        if (($resource['id'] ?? null) !== $id) {
            throw new GoogleMeetFailure('invalid_response');
        }
        $data = is_array($resource['conferenceData'] ?? null) ? $resource['conferenceData'] : [];
        foreach (is_array($data['entryPoints'] ?? null) ? $data['entryPoints'] : [] as $entry) {
            if (is_array($entry) && ($entry['entryPointType'] ?? null) === 'video' && is_string($entry['uri'] ?? null)
                && preg_match(self::MEET_URL, $entry['uri']) === 1 && ($data['conferenceSolution']['key']['type'] ?? 'hangoutsMeet') === 'hangoutsMeet') {
                $conference = is_string($data['conferenceId'] ?? null) && preg_match('/\A[A-Za-z0-9-]{1,64}\z/', $data['conferenceId']) === 1 ? $data['conferenceId'] : null;

                return ['state' => 'ready', 'meet_url' => $entry['uri'], 'conference_id' => $conference];
            }
        }
        $status = $data['createRequest']['status']['statusCode'] ?? null;
        if ($status === 'failure') {
            throw new GoogleMeetFailure('conference_failed');
        }
        if ($status === 'pending') {
            return ['state' => 'pending', 'meet_url' => null, 'conference_id' => null];
        }

        // An event without any conference (or with a non-Meet one) cannot offer a verified link.
        throw new GoogleMeetFailure('invalid_response');
    }

    private function resource(Response $response): array
    {
        if ($response->status() === 401) {
            throw new GoogleMeetFailure('reauth_required', 401);
        }
        if ($response->serverError() || $response->status() === 429) {
            throw new GoogleMeetFailure('google_unavailable', $response->status());
        }
        if (! $response->successful()) {
            throw new GoogleMeetFailure('google_rejected', $response->status());
        }
        $body = $response->json();
        if (! is_array($body)) {
            throw new GoogleMeetFailure('invalid_response', $response->status());
        }

        return $body;
    }

    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            throw new GoogleMeetFailure('google_unavailable');
        }
    }

    private function http(#[SensitiveParameter] string $token): PendingRequest
    {
        return Http::withToken($token)->acceptJson()->asJson()->connectTimeout(5)->timeout(10)->withoutRedirecting();
    }
}
