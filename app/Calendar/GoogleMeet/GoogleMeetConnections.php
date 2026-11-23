<?php

namespace App\Calendar\GoogleMeet;

use App\Identity\OwnerSessions;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * The single organizer connection (row id 1). Only the current Owner session starts it, and the callback is accepted only once,
 * in that same Owner session, within ten minutes, with the state it was given and its PKCE verifier. The refresh token is kept
 * encrypted with APP_KEY; access tokens are never stored. A stored connection counts only while its organizer is still the
 * configured one.
 */
final class GoogleMeetConnections
{
    private const PENDING = 'google_meet_oauth';

    private const TTL = 600;

    public function __construct(private readonly OwnerSessions $owners, private readonly GoogleOAuthClient $oauth) {}

    /** Returns the Google consent URL after binding a fresh one-time state to the current Owner session. */
    public function start(Session $session): string
    {
        if (! $this->oauth->configured()) {
            throw new GoogleMeetFailure('disabled');
        }
        [$ownerId, $sessionId] = $this->owners->transactionAsCurrent($session, fn (object $owner, object $current): array => [(int) $owner->id, (int) $current->id]);
        $state = bin2hex(random_bytes(32));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $session->put(self::PENDING, ['state' => hash('sha256', $state), 'verifier' => $verifier, 'owner_id' => $ownerId,
            'user_session_id' => $sessionId, 'expires_at' => time() + self::TTL]);

        return $this->oauth->authorizationUrl($state, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));
    }

    /**
     * Completes the pending attempt; the pending state is consumed first, so a replayed or second callback always fails.
     *
     * @return string 'connected', or the GoogleMeetFailure / 'state_invalid' / 'denied' reason shown to the Owner
     */
    public function complete(Session $session, array $query): string
    {
        $pending = $session->pull(self::PENDING);
        [$ownerId, $sessionId] = $this->owners->transactionAsCurrent($session, fn (object $owner, object $current): array => [(int) $owner->id, (int) $current->id]);
        $state = $query['state'] ?? null;
        if (! is_array($pending) || ! is_string($state) || ! is_string($pending['state'] ?? null) || ! hash_equals($pending['state'], hash('sha256', $state))
            || ($pending['owner_id'] ?? null) !== $ownerId || ($pending['user_session_id'] ?? null) !== $sessionId
            || ! is_int($pending['expires_at'] ?? null) || $pending['expires_at'] < time()) {
            return 'state_invalid';
        }
        if (isset($query['error'])) {
            return 'denied';
        }
        $code = $query['code'] ?? null;
        if (! is_string($code) || $code === '' || strlen($code) > 2048) {
            return 'state_invalid';
        }
        try {
            $grant = $this->oauth->exchange($code, $pending['verifier']);
        } catch (GoogleMeetFailure $failure) {
            return $failure->reason;
        }
        // Google revokes the account's entire project grant, including the new token, if the old token is revoked here.
        $this->store($session, $grant);

        return 'connected';
    }

    /** Forgets the connection with an audit record, then revokes its grant at Google (best effort, after the commit). */
    public function disconnect(Session $session): bool
    {
        $token = $this->owners->transactionAsCurrent($session, function (object $owner): ?string {
            $database = DB::connection('mariadb');
            $row = $database->table('google_meet_connections')->where('id', 1)->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $database->table('google_meet_connections')->where('id', 1)->delete();
            $this->audit($owner, 'google_meet.disconnected', ['organizer' => $row->organizer_email]);

            return $this->decrypt($row->refresh_token_encrypted);
        });
        if ($token !== null) {
            $this->oauth->revoke($token);
        }

        return $token !== null;
    }

    /** What the Owner page shows; never a token. */
    public function status(): array
    {
        $row = DB::connection('mariadb')->table('google_meet_connections')->where('id', 1)
            ->first(['organizer_email', 'connected_at', 'reauth_required_at']);
        $events = DB::connection('mariadb')->table('google_meet_events')->selectRaw('state, COUNT(*) AS count')->groupBy('state')->pluck('count', 'state');

        return ['configured' => $this->oauth->configured(), 'expected' => $this->oauth->configured() ? $this->oauth->organizer() : null,
            'connection' => $row, 'usable' => $row !== null && $row->reauth_required_at === null && $this->matches($row),
            'pending' => (int) ($events['pending'] ?? 0), 'failed' => (int) ($events['failed'] ?? 0)];
    }

    public function supportsDirectJoin(): bool
    {
        if (! $this->oauth->configured()) {
            return false;
        }
        $row = DB::connection('mariadb')->table('google_meet_connections')->where('id', 1)
            ->first(['organizer_email', 'reauth_required_at', 'scopes']);

        return $row !== null && $this->matches($row) && $row->reauth_required_at === null
            && in_array(GoogleOAuthClient::SETTINGS_SCOPE, explode(' ', $row->scopes), true);
    }

    /** The refresh token of a usable connection for the configured organizer. */
    public function refreshToken(): string
    {
        if (! $this->oauth->configured()) {
            throw new GoogleMeetFailure('disabled');
        }
        $row = DB::connection('mariadb')->table('google_meet_connections')->where('id', 1)->first();
        if ($row === null) {
            throw new GoogleMeetFailure('not_connected');
        }
        if (! $this->matches($row)) {
            throw new GoogleMeetFailure('organizer_mismatch');
        }
        if ($row->reauth_required_at !== null) {
            throw new GoogleMeetFailure('reauth_required');
        }

        return $this->decrypt($row->refresh_token_encrypted) ?? throw new GoogleMeetFailure('reauth_required');
    }

    /** Google refused the stored grant: keep the row for the Owner page, but stop using it until a new connection. */
    public function markReauthRequired(): void
    {
        DB::connection('mariadb')->table('google_meet_connections')->where('id', 1)->whereNull('reauth_required_at')
            ->update(['reauth_required_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    private function store(Session $session, #[SensitiveParameter] array $grant): void
    {
        $this->owners->transactionAsCurrent($session, function (object $owner) use ($grant): void {
            $database = DB::connection('mariadb');
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $existing = $database->table('google_meet_connections')->where('id', 1)->lockForUpdate()->first(['id']);
            $values = ['google_subject' => $grant['subject'], 'organizer_email' => $grant['email'],
                'refresh_token_encrypted' => Crypt::encryptString($grant['refresh_token']), 'scopes' => implode(' ', $grant['scopes']),
                'connected_by_user_id' => $owner->id, 'connected_at' => $now, 'reauth_required_at' => null, 'updated_at' => $now];
            $existing === null ? $database->table('google_meet_connections')->insert(['id' => 1] + $values)
                : $database->table('google_meet_connections')->where('id', 1)->update($values);
            $this->audit($owner, 'google_meet.connected', ['organizer' => $grant['email'], 'scopes' => $grant['scopes']]);
            // Waiting links are retried at once with the new grant instead of waiting out their backoff.
            $database->table('google_meet_events')->whereIn('state', ['pending', 'failed'])
                ->update(['state' => 'pending', 'attempts' => 0, 'next_attempt_at' => $now, 'updated_at' => $now]);
        });
    }

    private function audit(object $owner, string $type, array $after): void
    {
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => $type, 'actor_user_id' => $owner->id, 'actor_role_id' => $owner->current_role_id,
            'subject_type' => 'google_meet_connection', 'subject_id' => 1, 'after_json' => json_encode($after, JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function matches(object $row): bool
    {
        return $this->oauth->configured() && hash_equals($this->oauth->organizer(), strtolower($row->organizer_email));
    }

    private function decrypt(string $value): ?string
    {
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            // A changed APP_KEY makes the grant unreadable: treat it as a required reconnection, never as an error page.
            return null;
        }
    }
}
