<?php

namespace Tests\Unit;

use App\Calendar\GoogleMeet\GoogleMeetFailure;
use App\Calendar\GoogleMeet\GoogleOAuthClient;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** CAL-GOOGLE-MEET OAuth over HTTP fakes only: placeholders, no network, no real client or token. */
class GoogleOAuthClientTest extends TestCase
{
    private const CLIENT = 'placeholder-client.apps.googleusercontent.com';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config()->set('google_meet', [
            'enabled' => true, 'client_id' => self::CLIENT, 'client_secret' => 'placeholder-secret',
            'redirect_uri' => 'https://staging.example.test/owner/calendar/google-meet/callback', 'organizer_email' => 'Meetings@Example.test',
        ]);
    }

    public static function idToken(array $claims = []): string
    {
        $encode = fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');

        return $encode(['alg' => 'RS256']).'.'.$encode(array_replace([
            'iss' => 'https://accounts.google.com', 'aud' => self::CLIENT, 'sub' => '1234567890', 'email' => 'meetings@example.test',
            'email_verified' => true, 'exp' => time() + 600,
        ], $claims)).'.signature';
    }

    private function token(array $overrides = [], array $claims = [], int $status = 200): void
    {
        Http::fake([
            GoogleOAuthClient::TOKEN_URL => Http::response(array_replace([
                'access_token' => 'placeholder-access', 'refresh_token' => 'placeholder-refresh', 'expires_in' => 3599,
                'scope' => 'openid https://www.googleapis.com/auth/userinfo.email '.GoogleOAuthClient::CALENDAR_SCOPE,
                'id_token' => self::idToken($claims), 'token_type' => 'Bearer',
            ], $overrides), $status),
            GoogleOAuthClient::REVOKE_URL => Http::response('', 200),
        ]);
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

    public function test_configuration_requires_every_value_and_the_exact_https_owner_callback(): void
    {
        $client = new GoogleOAuthClient;
        $this->assertTrue($client->configured());
        $this->assertSame('meetings@example.test', $client->organizer());
        foreach ([
            ['enabled' => false], ['client_id' => ''], ['client_secret' => null], ['organizer_email' => ' '],
            ['redirect_uri' => 'http://staging.example.test/owner/calendar/google-meet/callback'],
            ['redirect_uri' => 'https://staging.example.test/owner/calendar/google-meet/callback/'],
            ['redirect_uri' => 'https://staging.example.test/owner/calendar/google-meet/callback?x=1'],
            ['redirect_uri' => 'https://staging.example.test/staff/calendar/google-meet/callback'],
        ] as $change) {
            config()->set('google_meet', array_replace(config('google_meet'), $change));
            $this->assertFalse($client->configured(), json_encode($change));
            $this->assertSame('disabled', $this->reason(fn () => $client->authorizationUrl('s', 'c')));
            $this->setUp();
        }
    }

    public function test_authorization_url_asks_for_minimal_scopes_offline_consent_pkce_and_the_organizer(): void
    {
        $url = (new GoogleOAuthClient)->authorizationUrl('state-value', 'challenge-value');
        $this->assertStringStartsWith(GoogleOAuthClient::AUTHORIZE_URL.'?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame([
            'client_id' => self::CLIENT, 'redirect_uri' => 'https://staging.example.test/owner/calendar/google-meet/callback',
            'response_type' => 'code', 'scope' => 'openid email https://www.googleapis.com/auth/calendar.events.owned https://www.googleapis.com/auth/meetings.space.settings',
            'access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'false', 'login_hint' => 'meetings@example.test',
            'state' => 'state-value', 'code_challenge' => 'challenge-value', 'code_challenge_method' => 'S256',
        ], $query);
        $this->assertStringNotContainsString('placeholder-secret', $url);
        Http::assertNothingSent();
    }

    public function test_exchange_returns_the_verified_organizer_and_sends_the_verifier_and_exact_redirect(): void
    {
        $this->token();
        $grant = (new GoogleOAuthClient)->exchange('placeholder-code', 'placeholder-verifier');
        $this->assertSame(['refresh_token' => 'placeholder-refresh', 'subject' => '1234567890', 'email' => 'meetings@example.test',
            'scopes' => ['openid', 'https://www.googleapis.com/auth/userinfo.email', GoogleOAuthClient::CALENDAR_SCOPE]], $grant);
        Http::assertSent(fn (Request $request): bool => $request->url() === GoogleOAuthClient::TOKEN_URL && $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'placeholder-code' && $request['code_verifier'] === 'placeholder-verifier' && $request['client_id'] === self::CLIENT
            && $request['redirect_uri'] === 'https://staging.example.test/owner/calendar/google-meet/callback');
        Http::assertSentCount(1);
    }

    /** @return array<string, array{array, array, string}> */
    public static function refusedGrants(): array
    {
        return [
            'another account' => [[], ['email' => 'someone@example.test'], 'organizer_mismatch'],
            'unverified address' => [[], ['email_verified' => false], 'identity_invalid'],
            'string verified flag' => [[], ['email_verified' => 'true'], 'identity_invalid'],
            'other audience' => [[], ['aud' => 'other-client'], 'identity_invalid'],
            'other issuer' => [[], ['iss' => 'https://evil.example.test'], 'identity_invalid'],
            'expired identity' => [[], ['exp' => time() - 1], 'identity_invalid'],
            'empty subject' => [[], ['sub' => ''], 'identity_invalid'],
            'no calendar scope' => [['scope' => 'openid email'], [], 'scope_missing'],
            'broader calendar scope only' => [['scope' => 'openid email https://www.googleapis.com/auth/calendar'], [], 'scope_missing'],
            'no refresh token' => [['refresh_token' => null], [], 'invalid_response'],
            'no identity' => [['id_token' => null], [], 'identity_invalid'],
        ];
    }

    #[DataProvider('refusedGrants')]
    public function test_a_refused_grant_is_never_returned_and_only_wrong_accounts_are_revoked(array $body, array $claims, string $reason): void
    {
        $this->token($body, $claims);
        $this->assertSame($reason, $this->reason(fn () => (new GoogleOAuthClient)->exchange('code', 'verifier')));
        $revocations = Http::recorded(fn (Request $request): bool => $request->url() === GoogleOAuthClient::REVOKE_URL);
        $this->assertCount($reason === 'organizer_mismatch' ? 1 : 0, $revocations);
    }

    public function test_token_endpoint_errors_map_to_stable_reasons(): void
    {
        $client = new GoogleOAuthClient;
        foreach ([[400, ['error' => 'invalid_grant'], 'reauth_required'], [400, ['error' => 'invalid_request'], 'google_rejected'],
            [401, ['error' => 'invalid_client'], 'google_rejected'], [503, [], 'google_unavailable'], [429, [], 'google_unavailable']] as [$status, $body, $reason]) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake([GoogleOAuthClient::TOKEN_URL => Http::response($body, $status)]);
            $this->assertSame($reason, $this->reason(fn () => $client->accessToken('placeholder-refresh')));
        }
        Http::swap(new Factory);
        Http::fake([GoogleOAuthClient::TOKEN_URL => Http::failedConnection()]);
        $this->assertSame('google_unavailable', $this->reason(fn () => $client->accessToken('placeholder-refresh')));
    }

    public function test_access_token_uses_the_refresh_grant(): void
    {
        Http::fake([GoogleOAuthClient::TOKEN_URL => Http::response(['access_token' => 'placeholder-access', 'expires_in' => 3599])]);
        $this->assertSame('placeholder-access', (new GoogleOAuthClient)->accessToken('placeholder-refresh'));
        Http::assertSent(fn (Request $request): bool => $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'placeholder-refresh');
    }
}
