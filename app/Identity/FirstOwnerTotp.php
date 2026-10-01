<?php

namespace App\Identity;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use SensitiveParameter;

/** Enrollment only: this service never activates an account or authenticates a session. */
final class FirstOwnerTotp
{
    public function __construct(
        private readonly FirstOwnerOnboarding $onboarding,
        private readonly FirstOwnerCredentials $credentials,
        private readonly Google2FA $otp,
    ) {}

    /** Explicitly replace an unconfirmed secret; never redisplay a confirmed one. */
    public function begin(Session $session): array
    {
        $owners = $this->owners($session);

        return DB::connection('mariadb')->transaction(function () use ($session, $owners): array {
            $owner = $this->lockedOwner($session, clone $owners);
            $credential = $this->credential((int) $owner->id);
            if ($credential !== null && ($credential->confirmed_at !== null || $credential->disabled_at !== null)) {
                $this->reject();
            }
            $this->assertUnlocked($credential);
            $secret = $this->otp->generateSecretKey(32);
            $expiry = $this->onboarding->expiresAt($session, $owner);
            $values = [
                'secret_ciphertext' => Crypt::encryptString($secret),
                'enrollment_expires_at' => gmdate('Y-m-d H:i:s', $expiry),
                'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ];
            if ($credential === null) {
                DB::connection('mariadb')->table('user_totp_credentials')->insert($values + [
                    'user_id' => $owner->id, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
                ]);
            } else {
                DB::connection('mariadb')->table('user_totp_credentials')->where('id', $credential->id)->update($values);
            }

            return ['secret' => $secret, 'uri' => $this->otp->getQRCodeUrl('Caesar CRM', $owner->account_code, $secret)];
        }, 3);
    }

    public function confirm(Session $session, #[SensitiveParameter] string $code): array
    {
        return $this->issueRecoveryCodes($session, $code, false);
    }

    /** Read-only UI progress, never a credential or authorization for departments. */
    public function status(Session $session): string
    {
        $id = $this->onboarding->ownerId($session);
        $credential = DB::connection('mariadb')->table('user_totp_credentials')->where('user_id', $id)
            ->select(['confirmed_at', 'disabled_at', 'recovery_codes_acknowledged_at'])
            ->selectRaw('locked_until > UTC_TIMESTAMP(6) AS is_locked, enrollment_expires_at <= UTC_TIMESTAMP(6) AS has_expired')->first();
        if ($credential === null) {
            return 'totp_none';
        }
        if ($credential->disabled_at !== null) {
            return 'totp_unavailable';
        }
        if ($credential->is_locked) {
            return 'totp_locked';
        }
        if ($credential->confirmed_at === null) {
            return $credential->has_expired ? 'totp_expired' : 'totp_pending';
        }

        return $credential->recovery_codes_acknowledged_at === null ? 'totp_confirmed' : 'complete';
    }

    public function reissueRecoveryCodes(Session $session, #[SensitiveParameter] string $password, #[SensitiveParameter] string $code): array
    {
        $id = $this->onboarding->ownerId($session);
        $owner = $this->onboarding->pendingOwner()->where('users.id', $id)->first();
        if ($owner === null || $this->credentials->verify($owner->account_code, $password) !== $id) {
            $this->reject();
        }

        // The proof fingerprint is checked again under the user lock after fresh password verification.
        return $this->issueRecoveryCodes($session, $code, true);
    }

    public function acknowledgeRecoveryCodes(Session $session, int $setVersion): void
    {
        $owners = $this->owners($session);
        DB::connection('mariadb')->transaction(function () use ($session, $owners, $setVersion): void {
            $owner = $this->lockedOwner($session, clone $owners);
            $credential = $this->credential((int) $owner->id);
            if ($credential === null || $credential->confirmed_at === null || $credential->disabled_at !== null
                || $setVersion !== (int) $credential->recovery_set_version) {
                $this->reject();
            }
            $codes = DB::connection('mariadb')->table('recovery_codes')->where('user_id', $owner->id)
                ->where('set_version', $setVersion)->whereNull('revoked_at')->whereNull('used_at')->lockForUpdate()->get();
            if ($codes->count() !== 10) {
                $this->reject();
            }
            $this->onboarding->assertProof($session, $owner);
            if ($credential->recovery_codes_acknowledged_at === null) {
                DB::connection('mariadb')->table('user_totp_credentials')->where('id', $credential->id)->update([
                    'recovery_codes_acknowledged_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
                ]);
            }
        }, 3);
    }

    private function issueRecoveryCodes(Session $session, #[SensitiveParameter] string $code, bool $reissue): array
    {
        $owners = $this->owners($session);
        $result = DB::connection('mariadb')->transaction(function () use ($session, $owners, $code, $reissue): ?array {
            $owner = $this->lockedOwner($session, clone $owners);
            $credential = $this->credential((int) $owner->id);
            if ($credential === null || $credential->disabled_at !== null
                || ($credential->confirmed_at !== null) !== $reissue
                || $credential->recovery_codes_acknowledged_at !== null) {
                $this->reject();
            }
            $this->assertUnlocked($credential);
            $this->onboarding->assertProof($session, $owner);
            $clock = DB::connection('mariadb')->selectOne('SELECT UNIX_TIMESTAMP() AS now_seconds');
            if (! $reissue && strtotime($credential->enrollment_expires_at.' UTC') <= (float) $clock->now_seconds) {
                $this->reject();
            }
            $step = $this->matchedStep($credential, $code, intdiv((int) $clock->now_seconds, 30));
            if ($step === false) {
                $this->recordFailure($credential);

                return null;
            }
            $oldCodes = DB::connection('mariadb')->table('recovery_codes')->where('user_id', $owner->id);
            (clone $oldCodes)->lockForUpdate()->get();
            // Locks can wait: recheck the original proof before any successful credential write.
            $this->onboarding->assertProof($session, $owner);
            $currentClock = DB::connection('mariadb')->selectOne('SELECT UNIX_TIMESTAMP() AS now_seconds');
            if (! $reissue && strtotime($credential->enrollment_expires_at.' UTC') <= (int) $currentClock->now_seconds) {
                $this->reject();
            }
            if ($this->matchedStep($credential, $code, intdiv((int) $currentClock->now_seconds, 30)) === false) {
                $this->recordFailure($credential);

                return null;
            }
            $version = (int) $credential->recovery_set_version + 1;
            $oldCodes->whereNull('revoked_at')->update(['revoked_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            $codes = [];
            for ($index = 0; $index < 10; $index++) {
                $codes[] = bin2hex(random_bytes(16));
            }
            DB::connection('mariadb')->table('recovery_codes')->insert(array_map(fn (string $raw): array => [
                'user_id' => $owner->id, 'set_version' => $version, 'code_hash' => hash('sha256', $raw),
                'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ], $codes));
            DB::connection('mariadb')->table('user_totp_credentials')->where('id', $credential->id)->update([
                'confirmed_at' => $credential->confirmed_at ?? DB::raw('UTC_TIMESTAMP(6)'), 'enrollment_expires_at' => null,
                'last_used_timestep' => $step, 'failed_attempts' => 0, 'locked_until' => null,
                'recovery_set_version' => $version, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);

            return ['set_version' => $version, 'codes' => $codes];
        }, 3);
        // Bad codes must commit their failure count, not roll it back with a validation exception.
        if ($result === null) {
            $this->reject();
        }

        return $result;
    }

    private function owners(Session $session): Builder
    {
        return $this->onboarding->pendingOwner()->where('users.id', $this->onboarding->ownerId($session));
    }

    private function lockedOwner(Session $session, Builder $owners): object
    {
        $owner = $owners->lockForUpdate()->first();
        if ($owner === null) {
            $this->onboarding->forget($session);
            $this->reject();
        }
        $this->onboarding->assertProof($session, $owner);
        if ((int) $owner->must_change_password !== 0 || $owner->password_changed_at === null
            || $owner->recovery_email === null || $owner->recovery_email_verified_at === null) {
            $this->reject();
        }

        return $owner;
    }

    private function credential(int $ownerId): ?object
    {
        return DB::connection('mariadb')->table('user_totp_credentials')->where('user_id', $ownerId)
            ->select('*')->selectRaw('locked_until > UTC_TIMESTAMP(6) AS is_locked')->lockForUpdate()->first();
    }

    private function assertUnlocked(?object $credential): void
    {
        if ($credential?->is_locked) {
            throw ValidationException::withMessages(['totp' => __('totp.locked')]);
        }
    }

    private function matchedStep(object $credential, #[SensitiveParameter] string $code, int $step): int|false
    {
        try {
            $secret = Crypt::decryptString($credential->secret_ciphertext);
        } catch (DecryptException) {
            throw ValidationException::withMessages(['totp' => __('totp.unavailable')]);
        }
        if (preg_match('/\A[A-Z2-7]{32}\z/D', $secret) !== 1) {
            throw ValidationException::withMessages(['totp' => __('totp.unavailable')]);
        }
        if (preg_match('/\A[0-9]{6}\z/D', $code) !== 1) {
            return false;
        }

        return $this->otp->verifyKeyNewer($secret, $code,
            $credential->last_used_timestep === null ? -1 : (int) $credential->last_used_timestep, 1, $step);
    }

    private function recordFailure(object $credential): void
    {
        $failures = ($credential->locked_until !== null ? 0 : (int) $credential->failed_attempts) + 1;
        DB::connection('mariadb')->table('user_totp_credentials')->where('id', $credential->id)->update([
            'failed_attempts' => $failures,
            'locked_until' => $failures >= 5 ? DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE') : null,
            'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['totp' => __('totp.rejected')]);
    }
}
