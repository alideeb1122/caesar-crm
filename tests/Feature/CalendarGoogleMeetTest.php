<?php

namespace Tests\Feature;

use App\Calendar\CalendarChanges;
use App\Calendar\CalendarEvents;
use App\Calendar\GoogleMeet\GoogleCalendarClient;
use App\Calendar\GoogleMeet\GoogleMeetSync;
use App\Calendar\GoogleMeet\GoogleOAuthClient;
use App\Organization\Departments;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\Support\CalendarTestCase;
use Tests\Unit\GoogleCalendarClientTest;

/**
 * CAL-GOOGLE-MEET link lifecycle on MariaDB over the real calendar commands and routes: the link record is written in the
 * calendar transaction, Google (HTTP fakes, placeholder tokens only) is called afterwards, retries reuse one Google event,
 * schedule changes keep the link, cancellation hides it, and only an authorized event view ever shows it.
 */
class CalendarGoogleMeetTest extends CalendarTestCase
{
    private const URL = 'https://meet.google.com/abc-defg-hij';

    protected function setUp(): void
    {
        parent::setUp();
        if (! Route::has('staff.calendar.index')) {
            Route::middleware('web')->group(base_path('routes/calendar.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
        config()->set('google_meet', ['enabled' => true, 'client_id' => 'placeholder-client.apps.googleusercontent.com',
            'client_secret' => 'placeholder-secret', 'redirect_uri' => 'https://staging.example.test/owner/calendar/google-meet/callback',
            'organizer_email' => 'meetings@example.test']);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('google_meet_events')->delete();
            $this->database->table('google_meet_connections')->delete();
        }
        parent::tearDown();
    }

    private function connect(): void
    {
        $owner = (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
        $now = $this->database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $this->database->table('google_meet_connections')->insert(['id' => 1, 'google_subject' => '1234567890', 'organizer_email' => 'meetings@example.test',
            'refresh_token_encrypted' => Crypt::encryptString('placeholder-refresh'), 'scopes' => 'openid email '.GoogleOAuthClient::CALENDAR_SCOPE,
            'connected_by_user_id' => $owner, 'connected_at' => $now, 'updated_at' => $now]);
    }

    /** Replaces every HTTP fake; the token endpoint always answers unless $token says otherwise. */
    private function google(array $calendar, ?PromiseInterface $token = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([GoogleOAuthClient::TOKEN_URL => $token ?? Http::response(['access_token' => 'placeholder-access', 'expires_in' => 3599])] + $calendar);
    }

    private function link(int $id): object
    {
        return $this->database->table('google_meet_events')->where('calendar_event_id', $id)->first();
    }

    private function due(int $id): void
    {
        $this->database->table('google_meet_events')->where('calendar_event_id', $id)->update(['next_attempt_at' => '2000-01-01 00:00:00']);
    }

    private function change(int $id, string $key, int $version, array $event = []): array
    {
        return app(CalendarChanges::class)->updateForStaff($this->staffSession, $id, ['idempotency_key' => str_repeat($key, 32),
            'expected_version' => (string) $version, 'event' => $this->draft($event + ['label' => 'meeting'])]);
    }

    private function staffHttp(string $role): void
    {
        $this->activeStaff($role);
        if ($role !== 'employee') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم التقويم']);
        }
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD]);
    }

    public function test_one_google_event_survives_a_failed_and_a_duplicate_attempt_and_keeps_its_link_through_updates(): void
    {
        $this->publisher();
        $this->connect();
        $this->google([]);
        $id = $this->createEvent(['label' => 'meeting'])['id'];
        // Nothing reached Google inside the calendar transaction.
        Http::assertNothingSent();
        $link = $this->link($id);
        $this->assertSame(['pending', 1, null, 0], [$link->state, (int) $link->desired_version, $link->meet_url, (int) $link->attempts]);
        $this->assertSame(1, preg_match('/\Acaesar[0-9a-f]{32}\z/', $link->google_event_id));
        $eventUrl = GoogleCalendarClient::EVENTS_URL.'/'.$link->google_event_id;

        $this->google([GoogleCalendarClient::EVENTS_URL.'*' => Http::response(['error' => []], 503)]);
        $this->assertSame('pending', app(GoogleMeetSync::class)->process($id));
        $failed = $this->link($id);
        $this->assertSame(['pending', 'google_unavailable', 1, null], [$failed->state, $failed->last_error, (int) $failed->attempts, $failed->claim_token]);
        $this->assertSame(['synced' => 0, 'pending' => 0, 'failed' => 0, 'skipped' => 0], app(GoogleMeetSync::class)->due(10), 'Backoff keeps it waiting.');

        // The first insert actually succeeded at Google: the retry gets 409 and patches the same event instead.
        $this->due($id);
        $this->google([
            GoogleCalendarClient::EVENTS_URL.'?*' => Http::response(['error' => ['code' => 409]], 409),
            $eventUrl.'*' => Http::response(GoogleCalendarClientTest::resource('success', self::URL, ['id' => $link->google_event_id])),
        ]);
        $this->assertSame(['synced' => 1, 'pending' => 0, 'failed' => 0, 'skipped' => 0], app(GoogleMeetSync::class)->due(10));
        $synced = $this->link($id);
        $this->assertSame(['synced', 1, self::URL, null], [$synced->state, (int) $synced->synced_version, $synced->meet_url, $synced->last_error]);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_starts_with($request->url(), GoogleCalendarClient::EVENTS_URL.'?')
            && $request['id'] === $link->google_event_id
            && $request['conferenceData']['createRequest']['requestId'] === $link->google_event_id);

        // A schedule change patches the same Google event and keeps the same link.
        $this->change($id, '2', 1, ['starts_at' => '2026-11-01T11:00', 'ends_at' => '2026-11-01T12:00']);
        $this->assertSame(['pending', 2], [$this->link($id)->state, (int) $this->link($id)->desired_version]);
        $this->google([$eventUrl.'*' => Http::response(GoogleCalendarClientTest::resource('success', self::URL, ['id' => $link->google_event_id]))]);
        $this->assertSame('synced', app(GoogleMeetSync::class)->process($id));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && $request['start']['dateTime'] === '2026-11-01T08:00:00Z');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_starts_with($request->url(), GoogleCalendarClient::EVENTS_URL));
        $this->assertSame([self::URL, 2, $link->google_event_id], [$this->link($id)->meet_url, (int) $this->link($id)->synced_version, $this->link($id)->google_event_id]);

        // A meeting with a link stays a meeting; the refused change leaves version and link untouched.
        try {
            $this->change($id, '3', 2, ['label' => 'business']);
            $this->fail('Relabelling a meeting with a link must be refused.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('label', $error->errors());
        }
        $this->assertSame(2, (int) $this->database->table('calendar_events')->where('id', $id)->value('version'));

        // Cancellation synchronizes a Google cancellation without mail; the CRM keeps the history.
        app(CalendarChanges::class)->cancelForStaff($this->staffSession, $id, ['idempotency_key' => str_repeat('4', 32), 'expected_version' => '2']);
        $this->google([$eventUrl.'*' => Http::response('', 204)]);
        $this->assertSame('synced', app(GoogleMeetSync::class)->process($id));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === $eventUrl.'?sendUpdates=none');
        $this->assertSame(['synced', 3], [$this->link($id)->state, (int) $this->link($id)->synced_version]);
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'calendar_event.cancelled')->where('subject_id', $id)->count());
    }

    public function test_only_the_authorized_event_view_shows_the_verified_link_and_never_after_cancellation(): void
    {
        $this->staffHttp('employee');
        $this->connect();
        $owner = (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
        $events = app(CalendarEvents::class);
        $visible = $events->createForOwner($this->session, str_repeat('v', 32), $this->draft(['label' => 'meeting']))['id'];
        $hidden = $events->createForOwner($this->session, str_repeat('h', 32), $this->draft(['label' => 'meeting', 'audience' => 'users', 'department_ids' => [], 'user_ids' => [$owner]]))['id'];
        foreach ([$visible, $hidden] as $id) {
            $this->database->table('google_meet_events')->where('calendar_event_id', $id)->update(['state' => 'synced', 'synced_version' => 1, 'meet_url' => self::URL]);
        }
        $this->google([]);

        $this->httpRequest('/staff/calendar/'.$visible.'?lang=en')->assertOk()->assertSee('href="'.self::URL.'"', false)
            ->assertSee(__('google_meet.join', [], 'en'))->assertSee('rel="noopener noreferrer"', false);
        $this->httpRequest('/staff/calendar/'.$hidden.'?lang=en')->assertNotFound()->assertDontSee(self::URL);
        $this->withHeaders(['Accept' => 'application/json']);
        $this->httpRequest('/staff/calendar/feed?lang=en&from=2026-10-25&until=2026-12-06')->assertOk()->assertDontSee('meet.google.com');
        $this->withHeaders(['Accept' => 'text/html']);
        $this->httpRequest('/staff/calendar?lang=en&date=2026-11-01')->assertOk()->assertDontSee('meet.google.com');

        app(CalendarChanges::class)->cancelForOwner($this->session, $visible, ['idempotency_key' => str_repeat('c', 32), 'expected_version' => '1', 'reason' => 'إلغاء']);
        $this->httpRequest('/staff/calendar/'.$visible.'?lang=en')->assertOk()->assertDontSee(self::URL)->assertSee(__('google_meet.link_cancelled', [], 'en'));
        Http::assertNothingSent();
    }

    public function test_google_failures_keep_the_appointment_usable_and_visible_and_reauth_is_recorded(): void
    {
        $this->publisher();
        $this->google([]);
        $id = $this->createEvent(['label' => 'meeting'])['id'];
        // Not connected: the attempt fails visibly without any Google call; the appointment and its notices exist.
        $this->assertSame('pending', app(GoogleMeetSync::class)->process($id));
        $this->assertSame('not_connected', $this->link($id)->last_error);
        Http::assertNothingSent();
        $this->assertSame('active', $this->database->table('calendar_events')->where('id', $id)->value('status'));

        $this->connect();
        $this->due($id);
        $this->google([], Http::response(['error' => 'invalid_grant'], 400));
        $this->assertSame('pending', app(GoogleMeetSync::class)->process($id));
        $this->assertSame('reauth_required', $this->link($id)->last_error);
        $this->assertNotNull($this->database->table('google_meet_connections')->value('reauth_required_at'));

        // After MAX_ATTEMPTS the link stops instead of retrying forever; a new version starts it again.
        $this->database->table('google_meet_events')->where('calendar_event_id', $id)->update(['attempts' => GoogleMeetSync::MAX_ATTEMPTS - 1, 'next_attempt_at' => '2000-01-01 00:00:00']);
        $this->assertSame('failed', app(GoogleMeetSync::class)->process($id));
        $this->assertSame(0, app(GoogleMeetSync::class)->due(10)['failed']);
        $this->change($id, '5', 1);
        $this->assertSame(['pending', 0, null], [$this->link($id)->state, (int) $this->link($id)->attempts, $this->link($id)->last_error]);
    }

    public function test_owner_can_enable_direct_join_and_link_waits_for_google_to_confirm_it(): void
    {
        $this->publisher();
        $this->connect();
        $events = app(CalendarEvents::class);
        $draft = $this->draft(['label' => 'meeting']);
        try {
            $events->createForOwner($this->session, str_repeat('a', 32), $draft, true);
            $this->fail('Direct join requires an additional Google grant.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('direct_join', $error->errors());
        }
        $this->database->table('google_meet_connections')->update(['scopes' => implode(' ', GoogleOAuthClient::SCOPES)]);
        $id = $events->createForOwner($this->session, str_repeat('a', 32), $draft, true)['id'];
        $link = $this->link($id);
        $this->assertSame(1, (int) $link->direct_join);
        $event = GoogleCalendarClientTest::resource('success', self::URL, ['id' => $link->google_event_id]);
        $spaces = 'https://meet.googleapis.com/v2/spaces/';
        $space = ['name' => 'spaces/testSpaceId', 'meetingCode' => 'abc-defg-hij'];
        $this->google([
            GoogleCalendarClient::EVENTS_URL.'*' => Http::response($event),
            $spaces.'abc-defg-hij' => Http::response($space),
            $spaces.'testSpaceId?*' => Http::response([], 503),
        ]);
        $this->assertSame('pending', app(GoogleMeetSync::class)->process($id));
        $this->assertNull($this->link($id)->meet_url);

        $this->due($id);
        $this->google([
            GoogleCalendarClient::EVENTS_URL.'*' => Http::response($event),
            $spaces.'abc-defg-hij' => Http::response($space),
            $spaces.'testSpaceId?*' => Http::response($space + ['config' => ['accessType' => 'OPEN']]),
        ]);
        $this->assertSame('synced', app(GoogleMeetSync::class)->process($id));
        $this->assertSame(self::URL, $this->link($id)->meet_url);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->url() === $spaces.'testSpaceId?updateMask=config.accessType'
            && $request->data() === ['config' => ['accessType' => 'OPEN']]);
    }

    public function test_non_meetings_and_disabled_environments_never_create_a_link(): void
    {
        $this->publisher();
        $this->google([]);
        $business = $this->createEvent(['label' => 'business'], '6')['id'];
        config()->set('google_meet.enabled', false);
        $meeting = $this->createEvent(['label' => 'meeting'], '7')['id'];
        $this->assertSame(0, $this->database->table('google_meet_events')->whereIn('calendar_event_id', [$business, $meeting])->count());
        $this->assertSame('meeting', $this->database->table('calendar_events')->where('id', $meeting)->value('label'));
        $this->assertSame(0, $this->artisan('calendar:google-meet-sync', ['--limit' => '5'])->run());
        Http::assertNothingSent();
    }

    public function test_head_publishes_a_meeting_now_over_http_and_gets_the_link_after_the_commit(): void
    {
        $this->staffHttp('department_head');
        $this->connect();
        $this->google([GoogleCalendarClient::EVENTS_URL.'*' => function (Request $request) {
            return Http::response(GoogleCalendarClientTest::resource('success', self::URL, ['id' => $request['id']]));
        }]);
        $html = $this->httpRequest('/staff/calendar/create?lang=ar')->assertOk()->assertSee('name="start_now"', false)->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));
        $form = ['idempotency_key' => $match[1], 'title' => 'اجتماع فوري', 'label' => 'meeting', 'all_day' => '0', 'start_now' => '1',
            'starts_at' => '2026-11-01T09:00', 'ends_at' => '2026-11-01T09:45', 'audience' => 'departments', 'department_ids' => [(string) $this->staff['department']]];
        $this->httpRequest('/staff/calendar?lang=ar', $form)->assertStatus(303);
        $event = $this->database->table('calendar_events')->first();
        $this->assertSame(2700, strtotime($event->ends_at_utc) - strtotime($event->starts_at_utc), 'The chosen 45 minutes are kept.');
        $this->assertNotSame('2026-11-01 06:00:00.000000', $event->starts_at_utc, 'The start is the current minute, not the chosen time.');
        $this->assertSame(['synced', self::URL], [$this->link((int) $event->id)->state, $this->link((int) $event->id)->meet_url]);
        // A repeated submission replays the same appointment with the remembered minute.
        $this->httpRequest('/staff/calendar?lang=ar', $form)->assertStatus(303);
        $this->assertSame(1, $this->database->table('calendar_events')->count());
        $this->httpRequest('/staff/calendar/'.$event->id.'?lang=ar')->assertOk()->assertSee('href="'.self::URL.'"', false);
    }
}
