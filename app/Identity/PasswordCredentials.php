<?php

namespace App\Identity;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;

final class PasswordCredentials
{
    private const MAX_FAILURES = 5;

    private const LOCK_MINUTES = 15;

    // A random, discarded secret hashed with the production Argon2id cost; not an account credential.
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$MlVSYWR2NWVXQjZoRXljQw$lXphSiUxAo/s2IHYMWUlkPU2Ak9sCpXCQOFVo0J2MCY';

    /** Returns identity only, never an authenticated session or department permission. */
    public function verify(Builder $eligible, string $accountCode, #[SensitiveParameter] string $password): int
    {
        $database = DB::connection('mariadb');
        if ($eligible->getConnection() !== $database || $database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0) {
            throw new RuntimeException('Credential verification requires MariaDB without a surrounding transaction.');
        }
        $snapshot = (clone $eligible)->where('account_code', $accountCode)->first();
        $valid = Hash::check($password, $snapshot->password_hash ?? self::DUMMY_HASH);
        if ($snapshot === null) {
            throw ValidationException::withMessages(['credentials' => __('credentials.rejected')]);
        }

        $identity = $database->transaction(function () use ($database, $eligible, $snapshot, $valid): ?int {
            $user = (clone $eligible)->where('users.id', $snapshot->id)
                ->select('users.*')->selectRaw('locked_until > UTC_TIMESTAMP(6) AS is_locked')
                ->lockForUpdate()->first();
            if ($user === null || $user->password_hash !== $snapshot->password_hash || $user->is_locked) {
                return null;
            }
            if ($valid) {
                $database->table('users')->where('id', $user->id)->update([
                    'failed_login_attempts' => 0, 'locked_until' => null,
                    'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
                ]);

                return (int) $user->id;
            }
            $this->recordFailure($user);

            return null;
        }, 3);

        // Reject after commit so a failed attempt cannot roll back its security counter.
        if ($identity === null) {
            throw ValidationException::withMessages(['credentials' => __('credentials.rejected')]);
        }

        return $identity;
    }

    private function recordFailure(object $user): void
    {
        $database = DB::connection('mariadb');
        $failures = ($user->locked_until !== null ? 0 : (int) $user->failed_login_attempts) + 1;
        $database->table('users')->where('id', $user->id)->update([
            'failed_login_attempts' => $failures,
            'locked_until' => $failures >= self::MAX_FAILURES ? DB::raw('UTC_TIMESTAMP(6) + INTERVAL '.self::LOCK_MINUTES.' MINUTE') : null,
            'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        if ($failures === self::MAX_FAILURES) {
            $database->table('audit_events')->insert([
                'event_type' => 'user.password_locked', 'subject_type' => 'user', 'subject_id' => $user->id,
                'before_json' => '{"locked":false}', 'after_json' => '{"locked":true}',
                'result' => 'failure', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
        }
    }
}
