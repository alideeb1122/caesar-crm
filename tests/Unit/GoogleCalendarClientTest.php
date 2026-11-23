<?php

namespace Tests\Unit;

use App\Calendar\GoogleMeet\GoogleCalendarClient;
use App\Calendar\GoogleMeet\GoogleMeetFailure;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** CAL-GOOGLE-MEET Calendar v3 requests and link verification over HTTP fakes; no network or real token. */
class GoogleCalendarClientTest extends TestCase
{
    private const ID = 'caesar0123456789abcdef0123456789abcdef';

    private const EVENT_URL = GoogleCalendarClient::EVENTS_URL.'/'.self::ID;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public static function resource(string $status = 'success', string $uri = 'https://meet.google.com/abc-defg-hij', array $extra = []): array
    {
        $conference = ['createRequest' => ['requestId' => self::ID, 'conferenceSolutionKey' => ['type' => 'hangoutsMeet'], 'status' => ['statusCode' => $status]],
            'conferenceSolution' => ['key' => ['type' => 'hangoutsMeet']]];
        if ($status === 'success') {
            $conference += ['conferenceId' => 'abc-defg-hij', 'entryPoints' => [
                ['entryPointType' => 'phone', 'uri' => 'tel:+1-555-0100'], ['entryPointType' => 'video', 'uri' => $uri],
            ]];
        }

        return array_replace(['id' => self::ID, 'status' => 'confirmed', 'conferenceData' => $conference], $extra);
    }

    private function timed(): object
    {
        return (object) ['title' => 'اجتماع الإدارة', 'all_day' => 0, 'start_date' => null, 'end_date' => null,
            'starts_at_utc' => '2026-11-22 07:00:00.000000', 'ends_at_utc' => '2026-11-22 08:30:00.000000'];
    }

    private function reason(callable $action): string
    {
        try {
            $action();
        } catch (GoogleMeetFailure $failure) {
            return $failure->reason;
        }
        $this->fail('A Google failure was expected.');
    }

    public function test_create_sends_only_title_period_and_a_meet_request_with_the_stable_id(): void
    {
        Http::fake([GoogleCalendarClient::EVENTS_URL.'*' => Http::response(self::resource())]);
        $result = (new GoogleCalendarClient)->create('placeholder-access', self::ID, $this->timed());
        $this->assertSame(['state' => 'ready', 'meet_url' => 'https://meet.google.com/abc-defg-hij', 'conference_id' => 'abc-defg-hij'], $result);
        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST' && $request->url() === GoogleCalendarClient::EVENTS_URL.'?conferenceDataVersion=1&sendUpdates=none'
                && $request->hasHeader('Authorization', 'Bearer placeholder-access')
                && $request->data() === [
                    'summary' => 'اجتماع الإدارة',
                    'start' => ['dateTime' => '2026-11-22T07:00:00Z', 'timeZone' => 'Asia/Damascus'],
                    'end' => ['dateTime' => '2026-11-22T08:30:00Z', 'timeZone' => 'Asia/Damascus'],
                    'id' => self::ID,
                    'conferenceData' => ['createRequest' => ['requestId' => self::ID, 'conferenceSolutionKey' => ['type' => 'hangoutsMeet']]],
                ];
        });
    }

    public function test_a_retried_create_of_an_existing_event_patches_the_same_event_and_keeps_its_link(): void
    {
        Http::fake([
            GoogleCalendarClient::EVENTS_URL.'?*' => Http::response(['error' => ['code' => 409]], 409),
            self::EVENT_URL.'*' => Http::response(self::resource()),
        ]);
        $result = (new GoogleCalendarClient)->create('placeholder-access', self::ID, $this->timed());
        $this->assertSame('https://meet.google.com/abc-defg-hij', $result['meet_url']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && $request->url() === self::EVENT_URL.'?conferenceDataVersion=1&sendUpdates=none'
            && $request['status'] === 'confirmed' && ! isset($request['conferenceData']) && ! isset($request['attendees']));
        Http::assertSentCount(2);
    }

    public function test_direct_join_requires_google_to_confirm_open_access_for_the_same_space(): void
    {
        $spaces = 'https://meet.googleapis.com/v2/spaces/';
        $space = ['name' => 'spaces/testSpaceId', 'meetingCode' => 'abc-defg-hij'];
        $settings = Http::sequence()->push($space + ['config' => ['accessType' => 'OPEN']])
            ->push($space + ['config' => ['accessType' => 'TRUSTED']]);
        Http::fake([$spaces.'abc-defg-hij' => Http::response($space), $spaces.'testSpaceId?*' => $settings]);
        $client = new GoogleCalendarClient;
        $url = 'https://meet.google.com/abc-defg-hij';
        $client->enableDirectJoin('placeholder-access', $url);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->url() === $spaces.'testSpaceId?updateMask=config.accessType'
            && $request->data() === ['config' => ['accessType' => 'OPEN']]);
        $this->assertSame('invalid_response', $this->reason(fn () => $client->enableDirectJoin('placeholder-access', $url)));
    }

    public function test_all_day_meetings_end_on_googles_exclusive_next_day(): void
    {
        Http::fake([self::EVENT_URL.'*' => Http::response(self::resource())]);
        (new GoogleCalendarClient)->update('placeholder-access', self::ID, (object) ['title' => 'يوم', 'all_day' => 1,
            'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'starts_at_utc' => null, 'ends_at_utc' => null]);
        Http::assertSent(fn (Request $request): bool => $request['start'] === ['date' => '2026-11-30'] && $request['end'] === ['date' => '2026-12-01']);
    }

    public function test_pending_failed_foreign_or_non_canonical_conferences_never_yield_a_link(): void
    {
        $client = new GoogleCalendarClient;
        $cases = [
            [self::resource('pending'), null],
            [self::resource('failure'), 'conference_failed'],
            [self::resource('success', 'https://meet.google.com.evil.test/abc-defg-hij'), 'invalid_response'],
            [self::resource('success', 'http://meet.google.com/abc-defg-hij'), 'invalid_response'],
            [self::resource('success', 'https://meet.google.com/abc-defg-hij?authuser=1'), 'invalid_response'],
            [self::resource('success', 'https://meet.google.com/abc-defg-hij', ['id' => 'caesarother00000']), 'invalid_response'],
            [['id' => self::ID, 'status' => 'confirmed'], 'invalid_response'],
        ];
        foreach ($cases as [$body, $reason]) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake([self::EVENT_URL.'*' => Http::response($body)]);
            if ($reason === null) {
                $this->assertSame(['state' => 'pending', 'meet_url' => null, 'conference_id' => null], $client->update('t', self::ID, $this->timed()));
            } else {
                $this->assertSame($reason, $this->reason(fn () => $client->update('t', self::ID, $this->timed())));
            }
        }
    }

    public function test_cancel_deletes_without_mail_and_accepts_an_event_already_gone(): void
    {
        foreach ([204, 404, 410] as $status) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake([self::EVENT_URL.'*' => Http::response('', $status)]);
            (new GoogleCalendarClient)->cancel('placeholder-access', self::ID);
            Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === self::EVENT_URL.'?sendUpdates=none');
        }
        Http::swap(new Factory);
        Http::fake([self::EVENT_URL.'*' => Http::response(['error' => []], 503)]);
        $this->assertSame('google_unavailable', $this->reason(fn () => (new GoogleCalendarClient)->cancel('t', self::ID)));
    }

    public function test_http_errors_map_to_stable_reasons(): void
    {
        foreach ([[404, 'remote_missing'], [410, 'remote_missing'], [401, 'reauth_required'], [403, 'google_rejected'], [500, 'google_unavailable'], [429, 'google_unavailable']] as [$status, $reason]) {
            Http::swap(new Factory);
            Http::fake([self::EVENT_URL.'*' => Http::response(['error' => []], $status)]);
            $this->assertSame($reason, $this->reason(fn () => (new GoogleCalendarClient)->update('t', self::ID, $this->timed())));
        }
        Http::swap(new Factory);
        Http::fake([GoogleCalendarClient::EVENTS_URL.'*' => Http::failedConnection()]);
        $this->assertSame('google_unavailable', $this->reason(fn () => (new GoogleCalendarClient)->create('t', self::ID, $this->timed())));
    }
}
