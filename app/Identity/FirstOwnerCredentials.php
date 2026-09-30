<?php

namespace App\Identity;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;

final class FirstOwnerCredentials
{
    private const MAX_FAILURES = 5;

    private const LOCK_MINUTES = 15;

    // A random, discarded secret hashed with the production Argon2id cost; not an account credential.
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$MlVSYWR2NWVXQjZoRXljQw$lXphSiUxAo/s2IHYMWUlkPU2Ak9sCpXCQOFVo0J2MCY';

    /** Returns identity only, never an authenticated session or department permission. */
    public function verify(string $accountCode, #[SensitiveParameter] string $password): int
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0) {
            throw new RuntimeException('Credential verification requires MariaDB without a surrounding transaction.');
        }
        $snapshot = $this->eligibleOwner($database)->where('account_code', $accountCode)->first();
        $valid = Hash::check($password, $snapshot->password_hash ?? self::DUMMY_HASH);
        if ($snapshot === null) {
            throw ValidationException::withMessages(['credentials' => __('credentials.rejected')]);
        }

        $identity = $database->transaction(function () use ($database, $snapshot, $valid): ?int {
            $owner = $this->eligibleOwner($database)->where('id', $snapshot->id)
                ->select('users.*')->selectRaw('locked_until > UTC_TIMESTAMP(6) AS is_locked')
                ->lockForUpdate()->first();
            if ($owner === null || $owner->password_hash !== $snapshot->password_hash || $owner->is_locked) {
                return null;
            }
            if ($valid) {
                $database->table('users')->where('id', $owner->id)->update([
                    'failed_login_attempts' => 0, 'locked_until' => null,
                    'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
                ]);

                return (int) $owner->id;
            }
            $failures = ($owner->locked_until !== null ? 0 : (int) $owner->failed_login_attempts) + 1;
            $database->table('users')->where('id', $owner->id)->update([
                'failed_login_attempts' => $failures,
                'locked_until' => $failures >= self::MAX_FAILURES ? DB::raw('UTC_TIMESTAMP(6) + INTERVAL '.self::LOCK_MINUTES.' MINUTE') : null,
                'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);

            return null;
        }, 3);

        // Reject after commit so a failed attempt cannot roll back its security counter.
        if ($identity === null) {
            throw ValidationException::withMessages(['credentials' => __('credentials.rejected')]);
        }

        return $identity;
    }

    private function eligibleOwner(ConnectionInterface $database): Builder
    {
        return $database->table('users')->where('status', 'pending_first_login')->whereNotNull('password_hash')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $temporary) => $temporary->where('must_change_password', 1)
                    ->whereRaw('temporary_password_expires_at > UTC_TIMESTAMP(6)'))
                ->orWhere(fn (Builder $permanent) => $permanent->where('must_change_password', 0)
                    ->whereNotNull('password_changed_at')))
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('roles')
                ->whereColumn('roles.id', 'users.current_role_id')->where('key', 'owner')->where('is_system', 1))
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('owner_bootstrap')
                ->where('id', 1)->whereColumn('owner_user_id', 'users.id')->whereNotNull('completed_at'));
    }
}
