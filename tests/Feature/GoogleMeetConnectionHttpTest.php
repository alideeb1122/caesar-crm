<?php

namespace Tests\Feature;

use App\Calendar\GoogleMeet\GoogleMeetConnections;
use App\Calendar\GoogleMeet\GoogleOAuthClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\ActiveOwnerTestCase;
use Tests\Unit\GoogleOAuthClientTest;

/**
 * CAL-GOOGLE-MEET Owner connection over real routes, the Owner session, CSRF and MariaDB, with Google replaced by HTTP fakes
 * and placeholder credentials only.
 */
class GoogleMeetConnectionHttpTest extends ActiveOwnerTestCase
{
    private const CALLBACK = 'https://staging.example.test/owner/calendar/google-meet/callback';

    protected function setUp(): void
    {
        parent::setUp();
        if (! Route::has('owner.calendar.google-meet.show')) {
            Route::middleware('web')->group(base_path('routes/calendar.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
        config()->set('google_meet', ['enabled' => true, 'client_id' => 'placeholder-client.apps.googleusercontent.com',
            'client_secret' => 'placeholder-secret', 'redirect_uri' => self::CALLBACK, 'organizer_email' => 'meetings@example.test']);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('google_meet_connections')->delete();
        }
        parent::tearDown();
    }

    private function fakeGoogle(array $claims = []): void
    {
        Http::fake([
            GoogleOAuthClient::TOKEN_URL => Http::response(['access_token' => 'placeholder-access', 'refresh_token' => 'placeholder-refresh-token',
                'scope' => 'openid email '.GoogleOAuthClient::CALENDAR_SCOPE, 'id_token' => GoogleOAuthClientTest::idToken($claims)]),
            GoogleOAuthClient::REVOKE_URL => Http::response('', 200),
        ]);
    }

    /** POSTs the connect form and returns the state Google would echo back. */
    private function startConnection(): string
    {
        $this->httpRequest('/owner/calendar/google-meet?lang=en')->assertOk()->assertSee('meetings@example.test');
        $response = $this->httpRequest('/owner/calendar/google-meet/connect?lang=en', []);
        $response->assertStatus(303);
        $location = $response->headers->get('Location');
        $this->assertStringStartsWith(GoogleOAuthClient::AUTHORIZE_URL.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(self::CALLBACK, $query['redirect_uri']);
        $this->assertSame('openid email '.GoogleOAuthClient::CALENDAR_SCOPE, $query['scope']);
        $this->assertSame(1, preg_match('/\A[0-9a-f]{64}\z/', $query['state']));

        return $query['state'];
    }

    private function outcome(string $key): string
    {
        return __('google_meet.outcomes.'.$key, [], 'ar');
    }

    public function test_owner_calendar_warns_until_the_organizer_reconnects(): void
    {
        $this->signInHttp();
        $this->fakeGoogle();
        $state = $this->startConnection();
        $this->httpRequest('/owner/calendar/google-meet/callback?state='.$state.'&code=placeholder-code')->assertRedirect();
        app(GoogleMeetConnections::class)->markReauthRequired();
        $this->httpRequest('/owner/calendar')->assertOk()->assertSee('data-meet-reauth', false);
        $state = $this->startConnection();
        $this->httpRequest('/owner/calendar/google-meet/callback?state='.$state.'&code=placeholder-code')->assertRedirect();
        $this->httpRequest('/owner/calendar')->assertOk()->assertDontSee('data-meet-reauth', false);
    }

    public function test_owner_connects_once_with_an_owner_bound_state_and_the_token_is_stored_encrypted(): void
    {
        $this->signInHttp();
        $this->fakeGoogle();
        $this->httpRequest('/owner/calendar/google-meet/connect', ['_token' => 'invalid'])->assertStatus(419);
        $state = $this->startConnection();

        $this->httpRequest('/owner/calendar/google-meet/callback?state='.$state.'&code=placeholder-code')
            ->assertRedirect(route('owner.calendar.google-meet.show', ['lang' => 'ar']));
        $this->httpRequest('/owner/calendar/google-meet')->assertOk()->assertSee($this->outcome('connected'))
            ->assertDontSee('placeholder-refresh-token')->assertDontSee('placeholder-access');
        $row = $this->database->table('google_meet_connections')->first();
        $this->assertSame(['meetings@example.test', '1234567890', null], [$row->organizer_email, $row->google_subject, $row->reauth_required_at]);
        $this->assertStringNotContainsString('placeholder-refresh-token', $row->refresh_token_encrypted);
        $this->assertSame('placeholder-refresh-token', Crypt::decryptString($row->refresh_token_encrypted));
        $audit = $this->database->table('audit_events')->where('event_type', 'google_meet.connected')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('placeholder', (string) $audit->after_json);
        Http::assertSent(fn (Request $request): bool => $request->url() === GoogleOAuthClient::TOKEN_URL && is_string($request['code_verifier'])
            && preg_match('/\A[A-Za-z0-9_-]{43,128}\z/', $request['code_verifier']) === 1);

        // The state is consumed: replaying the same callback neither exchanges again nor changes the connection.
        $before = $this->database->table('google_meet_connections')->value('refresh_token_encrypted');
        $this->httpRequest('/owner/calendar/google-meet/callback?state='.$state.'&code=placeholder-code');
        $this->httpRequest('/owner/calendar/google-meet')->assertSee($this->outcome('state_invalid'));
        $this->assertSame($before, $this->database->table('google_meet_connections')->value('refresh_token_encrypted'));
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->url() === GoogleOAuthClient::TOKEN_URL));
    }

    public function test_reconnecting_replaces_the_token_without_revoking_the_new_grant(): void
    {
        $this->signInHttp();
        $tokens = Http::sequence();
        foreach (['placeholder-first', 'placeholder-reconnected'] as $refresh) {
            $tokens->push(['access_token' => 'placeholder-access', 'refresh_token' => $refresh,
                'scope' => 'openid email '.GoogleOAuthClient::CALENDAR_SCOPE, 'id_token' => GoogleOAuthClientTest::idToken()]);
        }
        Http::fake([GoogleOAuthClient::TOKEN_URL => $tokens, GoogleOAuthClient::REVOKE_URL => Http::response('', 200)]);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $state = $this->startConnection();
            $this->httpRequest('/owner/calendar/google-meet/callback?state='.$state.'&code=placeholder-code')
                ->assertRedirect(route('owner.calendar.google-meet.show', ['lang' => 'ar']));
        }
        $this->assertSame(1, $this->database->table('google_meet_connections')->count());
        $this->assertSame('placeholder-reconnected', Crypt::decryptString($this->database->table('google_meet_connections')->value('refresh_token_encrypted')));
        Http::assertNotSent(fn (Request $request): bool => $request->url() === GoogleOAuthClient::REVOKE_URL);
    }

    public function test_wrong_missing_or_foreign_session_state_and_denied_consent_store_nothing(): void
    {
        $this->signInHttp();
        $this->fakeGoogle();
        $this->httpRequest('/owner/calendar/google-meet/callback?state='.str_repeat('a', 64).'&code=x');
        $this->httpRequest('/owner/calendar/google-meet')->assertSee($this->outcome('state_invalid'));

        $state = $this->startConnection();
        $this->httpRequest('/owner/calendar/google-meet/callback?state='.str_repeat('b', 64).'&code=x');
        // The wrong attempt consumed the pending state, so the real one is refused as well.
        $this->httpRequest('/owner/calendar/google-meet/callback?state='.$state.'&code=x');
        $this->httpRequest('/owner/calendar/google-meet')->assertSee($this->outcome('state_invalid'));

        $state = $this->startConnection();
        $this->httpRequest('/owner/calendar/google-meet/callback?state='.$state.'&error=access_denied');
        $this->httpRequest('/owner/calendar/google-meet')->assertSee($this->outcome('denied'));

        // A state started in one Owner session is not accepted after signing in again.
        $state = $this->startConnection();
        $this->httpRequest('/owner/logout', []);
        $this->signInHttp();
        $this->httpRequest('/owner/calendar/google-meet/callback?state='.$state.'&code=x');
        $this->httpRequest('/owner/calendar/google-meet')->assertSee($this->outcome('state_invalid'));

        $this->assertSame(0, $this->database->table('google_meet_connections')->count());
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://oauth2.googleapis.com/'));
    }

    public function test_another_google_account_is_refused_and_its_grant_revoked(): void
    {
        $this->signInHttp();
        $this->fakeGoogle(['email' => 'personal@example.test']);
        $state = $this->startConnection();
        $this->httpRequest('/owner/calendar/google-meet/callback?state='.$state.'&code=placeholder-code');
        $this->httpRequest('/owner/calendar/google-meet')->assertSee($this->outcome('organizer_mismatch'));
        $this->assertSame(0, $this->database->table('google_meet_connections')->count());
        Http::assertSent(fn (Request $request): bool => $request->url() === GoogleOAuthClient::REVOKE_URL && $request['token'] === 'placeholder-refresh-token');
    }

    public function test_guest_and_disabled_environment_cannot_start_and_disconnect_revokes(): void
    {
        $this->enableHttp();
        $this->httpRequest('/owner/calendar/google-meet')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/owner/calendar/google-meet/callback?state=x&code=y')->assertRedirect(route('login', ['lang' => 'ar']));

        $this->signInHttp();
        config()->set('google_meet.enabled', false);
        $this->httpRequest('/owner/calendar/google-meet')->assertOk()->assertSee(__('google_meet.not_configured', [], 'ar'));
        $this->httpRequest('/owner/calendar/google-meet/connect', [])->assertRedirect(route('owner.calendar.google-meet.show', ['lang' => 'ar']));
        $this->httpRequest('/owner/calendar/google-meet')->assertSee($this->outcome('disabled'));

        config()->set('google_meet.enabled', true);
        $this->fakeGoogle();
        $state = $this->startConnection();
        $this->httpRequest('/owner/calendar/google-meet/callback?state='.$state.'&code=placeholder-code');
        $this->httpRequest('/owner/calendar/google-meet/disconnect', [])->assertRedirect(route('owner.calendar.google-meet.show', ['lang' => 'ar']));
        $this->httpRequest('/owner/calendar/google-meet')->assertSee($this->outcome('disconnected'));
        $this->assertSame(0, $this->database->table('google_meet_connections')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'google_meet.disconnected')->count());
        Http::assertSent(fn (Request $request): bool => $request->url() === GoogleOAuthClient::REVOKE_URL && $request['token'] === 'placeholder-refresh-token');
    }
}
