<?php

namespace App\Identity;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use JsonException;
use SensitiveParameter;

/**
 * Raw link token: Laravel authenticated encryption of a random nonce and the staff security fingerprint digest.
 * Only its SHA-256 is stored, so password/status/scope/email changes since mint invalidate it without snapshot columns.
 */
final class StaffPasswordResetToken
{
    private const MAX_LENGTH = 1024;

    public function __construct(private readonly StaffSessions $staff) {}

    /** @return array{token: string, hash: string} */
    public function mint(object $user): array
    {
        $token = $this->encrypter()->encryptString(json_encode([
            'nonce' => bin2hex(random_bytes(32)), 'fingerprint' => $this->digest($user),
        ], JSON_THROW_ON_ERROR));

        return ['token' => $token, 'hash' => hash('sha256', $token)];
    }

    /** Null for a malformed token, so callers can reject it without a lookup. */
    public function hash(#[SensitiveParameter] string $token): ?string
    {
        return strlen($token) <= self::MAX_LENGTH && preg_match('/\A[A-Za-z0-9+\/]+={0,2}\z/D', $token) === 1
            ? hash('sha256', $token) : null;
    }

    /** The user must be the current eligible row; any security-field change since mint fails. */
    public function matches(#[SensitiveParameter] string $token, object $user): bool
    {
        if ($this->hash($token) === null) {
            return false;
        }
        try {
            $payload = json_decode($this->encrypter()->decryptString($token), true, 2, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return false;
        }

        return is_array($payload) && array_keys($payload) === ['nonce', 'fingerprint']
            && is_string($payload['nonce']) && preg_match('/\A[a-f0-9]{64}\z/D', $payload['nonce']) === 1
            && is_string($payload['fingerprint']) && hash_equals($this->digest($user), $payload['fingerprint']);
    }

    private function digest(object $user): string
    {
        return hash('sha256', $this->staff->fingerprint($user));
    }

    /** Current APP_KEY only: unlike the Crypt facade, APP_PREVIOUS_KEYS never revive links after rotation. */
    private function encrypter(): Encrypter
    {
        return new Encrypter(Crypt::getKey(), config('app.cipher'));
    }
}
