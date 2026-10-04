<?php

namespace App\Identity;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class FirstOwnerCredentials
{
    public function __construct(private readonly PasswordCredentials $credentials) {}

    /** Returns identity only, never an authenticated session or department permission. */
    public function verify(string $accountCode, #[SensitiveParameter] string $password): int
    {
        return $this->credentials->verify($this->eligibleOwner(DB::connection('mariadb')), $accountCode, $password);
    }

    public function verifyActive(string $accountCode, #[SensitiveParameter] string $password): int
    {
        return $this->credentials->verify($this->activeOwner(DB::connection('mariadb')), $accountCode, $password);
    }

    public function eligibleOwner(ConnectionInterface $database): Builder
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

    public function activeOwner(ConnectionInterface $database): Builder
    {
        return $database->table('users')->where('status', 'active')->whereNotNull('password_hash')
            ->where('must_change_password', 0)->whereNotNull('password_changed_at')
            ->whereNotNull('recovery_email')->whereNotNull('recovery_email_verified_at')
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('roles')
                ->whereColumn('roles.id', 'users.current_role_id')->where('key', 'owner')->where('is_system', 1))
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('owner_bootstrap')
                ->where('id', 1)->whereColumn('owner_user_id', 'users.id')->whereNotNull('completed_at'))
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('user_totp_credentials')
                ->whereColumn('user_id', 'users.id')->whereNotNull('confirmed_at')->whereNull('disabled_at')
                ->whereNotNull('recovery_codes_acknowledged_at')->where('recovery_set_version', '>', 0));
    }
}
