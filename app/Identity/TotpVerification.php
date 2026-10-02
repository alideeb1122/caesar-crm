<?php

namespace App\Identity;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use SensitiveParameter;

final class TotpVerification
{
    public function __construct(private readonly Google2FA $otp) {}

    public function matchedStep(object $credential, #[SensitiveParameter] string $code, int $step): int|false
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

    /** Caller owns the user and credential locks; audit failure rolls back the counter too. */
    public function recordFailure(object $credential): void
    {
        $database = DB::connection('mariadb');
        $failures = ($credential->locked_until !== null ? 0 : (int) $credential->failed_attempts) + 1;
        $database->table('user_totp_credentials')->where('id', $credential->id)->update([
            'failed_attempts' => $failures,
            'locked_until' => $failures >= 5 ? DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE') : null,
            'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        if ($failures === 5) {
            $database->table('audit_events')->insert([
                'event_type' => 'user.totp_locked', 'subject_type' => 'user', 'subject_id' => $credential->user_id,
                'before_json' => '{"locked":false}', 'after_json' => '{"locked":true}',
                'result' => 'failure', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
        }
    }

    public function consume(object $credential, int $step): void
    {
        DB::connection('mariadb')->table('user_totp_credentials')->where('id', $credential->id)->update([
            'last_used_timestep' => $step, 'failed_attempts' => 0, 'locked_until' => null,
            'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }
}
