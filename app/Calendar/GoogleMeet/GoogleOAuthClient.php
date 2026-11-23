<?php

namespace App\Calendar\GoogleMeet;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Google OAuth 2.0 for the single organizer (web server flow with PKCE). Fixed Google endpoints; the client, redirect URI and
 * expected organizer come from config/google_meet.php only. The identity is taken from the ID token returned by the direct,
 * TLS-verified token exchange (OpenID Connect Core 3.1.3.7 allows TLS validation in place of a signature check there); its
 * issuer, audience, expiry and verified address are still checked. No token, code or body is ever logged or returned.
 */
final class GoogleOAuthClient
{
    public const AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    /** Events on calendars the organizer owns, plus the minimal identity needed to verify the organizer. */
    public const CALENDAR_SCOPE = 'https://www.googleapis.com/auth/calendar.events.owned';

    public const SETTINGS_SCOPE = 'https://www.googleapis.com/auth/meetings.space.settings';

    public const SCOPES = ['openid', 'email', self::CALENDAR_SCOPE, self::SETTINGS_SCOPE];

    public const CALLBACK_PATH = '/owner/calendar/google-meet/callback';

    private const ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];

    /** Whether every setting is present and the redirect URI is the exact HTTPS owner callback. */
    public function configured(): bool
    {
        $redirect = config('google_meet.redirect_uri');

        return config('google_meet.enabled') === true && $this->filled('client_id') && $this->filled('client_secret')
            && $this->filled('organizer_email') && is_string($redirect) && str_starts_with($redirect, 'https://')
            && parse_url($redirect, PHP_URL_PATH) === self::CALLBACK_PATH && parse_url($redirect, PHP_URL_QUERY) === null
            && parse_url($redirect, PHP_URL_FRAGMENT) === null;
    }

    public function organizer(): string
    {
        return strtolower(trim((string) config('google_meet.organizer_email')));
    }

    /** The consent URL; offline access and a forced consent screen so Google always returns a refresh token. */
    public function authorizationUrl(string $state, string $challenge): string
    {
        $this->requireConfigured();

        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => config('google_meet.client_id'), 'redirect_uri' => config('google_meet.redirect_uri'),
            'response_type' => 'code', 'scope' => implode(' ', self::SCOPES), 'access_type' => 'offline',
            'prompt' => 'consent', 'include_granted_scopes' => 'false', 'login_hint' => $this->organizer(),
            'state' => $state, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchanges the code and verifies the organizer and scopes before anything is stored. A refused grant is revoked at once.
     *
     * @return array{refresh_token: string, subject: string, email: string, scopes: list<string>}
     */
    public function exchange(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): array
    {
        $this->requireConfigured();
        $body = $this->tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier,
            'redirect_uri' => config('google_meet.redirect_uri')]);
        $refresh = $body['refresh_token'] ?? null;
        try {
            $scopes = is_string($body['scope'] ?? null) ? array_values(array_filter(explode(' ', $body['scope']))) : [];
            if (! in_array(self::CALENDAR_SCOPE, $scopes, true)) {
                throw new GoogleMeetFailure('scope_missing');
            }
            $identity = $this->identity($body['id_token'] ?? null);
            if (! is_string($refresh) || $refresh === '') {
                throw new GoogleMeetFailure('invalid_response');
            }
        } catch (GoogleMeetFailure $failure) {
            // Revocation affects the whole project grant for that account. Only revoke a verified different account.
            if ($failure->reason === 'organizer_mismatch') {
                $this->revoke(is_string($refresh) && $refresh !== '' ? $refresh : ($body['access_token'] ?? null));
            }
            throw $failure;
        }

        return ['refresh_token' => $refresh] + $identity + ['scopes' => $scopes];
    }

    /** A short-lived access token for one processing run; it is never stored. */
    public function accessToken(#[SensitiveParameter] string $refreshToken): string
    {
        $this->requireConfigured();
        $body = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
        $token = $body['access_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new GoogleMeetFailure('invalid_response');
        }

        return $token;
    }

    /** Best effort: a failed revocation is not an error for the caller, who has already forgotten the token. */
    public function revoke(#[SensitiveParameter] mixed $token): bool
    {
        if (! is_string($token) || $token === '') {
            return false;
        }
        try {
            return Http::asForm()->connectTimeout(5)->timeout(10)->withoutRedirecting()->post(self::REVOKE_URL, ['token' => $token])->successful();
        } catch (ConnectionException) {
            return false;
        }
    }

    /** @return array{subject: string, email: string} */
    private function identity(mixed $idToken): array
    {
        $parts = is_string($idToken) ? explode('.', $idToken) : [];
        $claims = count($parts) === 3 ? json_decode($this->base64Url($parts[1]), true) : null;
        if (! is_array($claims)) {
            throw new GoogleMeetFailure('identity_invalid');
        }
        $audience = $claims['aud'] ?? null;
        $audiences = is_array($audience) ? $audience : [$audience];
        if (! in_array($claims['iss'] ?? null, self::ISSUERS, true) || ! in_array(config('google_meet.client_id'), $audiences, true)
            || ! is_int($claims['exp'] ?? null) || $claims['exp'] <= time() || ! is_string($claims['sub'] ?? null) || $claims['sub'] === ''
            || strlen($claims['sub']) > 255 || ! is_string($claims['email'] ?? null) || ($claims['email_verified'] ?? null) !== true) {
            throw new GoogleMeetFailure('identity_invalid');
        }
        $email = strtolower(trim($claims['email']));
        if (! hash_equals($this->organizer(), $email)) {
            throw new GoogleMeetFailure('organizer_mismatch');
        }

        return ['subject' => $claims['sub'], 'email' => $email];
    }

    private function tokenRequest(#[SensitiveParameter] array $fields): array
    {
        try {
            $response = Http::asForm()->acceptJson()->connectTimeout(5)->timeout(10)->withoutRedirecting()->post(self::TOKEN_URL, $fields + [
                'client_id' => config('google_meet.client_id'), 'client_secret' => config('google_meet.client_secret'),
            ]);
        } catch (ConnectionException) {
            throw new GoogleMeetFailure('google_unavailable');
        }

        return $this->body($response);
    }

    private function body(Response $response): array
    {
        $body = $response->json();
        if ($response->status() === 400 && is_array($body) && ($body['error'] ?? null) === 'invalid_grant') {
            // Revoked, expired (7 days in External Testing for these scopes) or a used code: the Owner must connect again.
            throw new GoogleMeetFailure('reauth_required', 400);
        }
        if ($response->serverError() || $response->status() === 429) {
            throw new GoogleMeetFailure('google_unavailable', $response->status());
        }
        if (! $response->successful()) {
            throw new GoogleMeetFailure('google_rejected', $response->status());
        }
        if (! is_array($body)) {
            throw new GoogleMeetFailure('invalid_response', $response->status());
        }

        return $body;
    }

    private function requireConfigured(): void
    {
        if (! $this->configured()) {
            throw new GoogleMeetFailure('disabled');
        }
    }

    private function filled(string $key): bool
    {
        return is_string(config('google_meet.'.$key)) && trim(config('google_meet.'.$key)) !== '';
    }

    private function base64Url(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
