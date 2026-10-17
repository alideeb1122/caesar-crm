<?php

namespace App\Identity;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use JsonException;
use SensitiveParameter;

/**
 * Raw link token: Laravel authenticated encryption of the subject purpose, a random nonce and the subject's security
 * fingerprint digest. Only its SHA-256 is stored, so password/status/scope/email changes since mint invalidate it
 * without snapshot columns, and a staff link can never be read as an Owner link or the reverse.
 */
final class PasswordResetToken
{
    private const MAX_LENGTH = 1024;

    /** @return array{token: string, hash: string} */
    public function mint(string $purpose, #[SensitiveParameter] string $fingerprint): array
    {
        $token = $this->encrypter()->encryptString(json_encode([
            'purpose' => $purpose, 'nonce' => bin2hex(random_bytes(32)), 'fingerprint' => hash('sha256', $fingerprint),
        ], JSON_THROW_ON_ERROR));

        return ['token' => $token, 'hash' => hash('sha256', $token)];
    }

    /** Null for a malformed token, so callers can reject it without a lookup. */
    public function hash(#[SensitiveParameter] string $token): ?string
    {
        return strlen($token) <= self::MAX_LENGTH && preg_match('/\A[A-Za-z0-9+\/]+={0,2}\z/D', $token) === 1
            ? hash('sha256', $token) : null;
    }

    /** The authenticated purpose of a current-key token, or null; says nothing about the account yet. */
    public function purpose(#[SensitiveParameter] string $token): ?string
    {
        return $this->open($token)['purpose'] ?? null;
    }

    /** The fingerprint must be of the current eligible row; any security-field change since mint fails. */
    public function matches(#[SensitiveParameter] string $token, string $purpose, #[SensitiveParameter] string $fingerprint): bool
    {
        $payload = $this->open($token);

        return $payload !== null && $payload['purpose'] === $purpose && hash_equals(hash('sha256', $fingerprint), $payload['fingerprint']);
    }

    /** @return array{purpose: string, nonce: string, fingerprint: string}|null */
    private function open(#[SensitiveParameter] string $token): ?array
    {
        if ($this->hash($token) === null) {
            return null;
        }
        try {
            $payload = json_decode($this->encrypter()->decryptString($token), true, 2, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        return is_array($payload) && array_keys($payload) === ['purpose', 'nonce', 'fingerprint']
            && in_array($payload['purpose'], [PasswordResetSubjects::STAFF, PasswordResetSubjects::OWNER], true)
            && is_string($payload['nonce']) && preg_match('/\A[a-f0-9]{64}\z/D', $payload['nonce']) === 1
            && is_string($payload['fingerprint']) && preg_match('/\A[a-f0-9]{64}\z/D', $payload['fingerprint']) === 1 ? $payload : null;
    }

    /** Current APP_KEY only: unlike the Crypt facade, APP_PREVIOUS_KEYS never revive links after rotation. */
    private function encrypter(): Encrypter
    {
        return new Encrypter(Crypt::getKey(), config('app.cipher'));
    }
}
