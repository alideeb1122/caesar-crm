<?php

namespace App\Identity;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class FirstOwnerPassword
{
    public function __construct(private readonly FirstPasswordChange $passwords) {}

    public function replace(string $accountCode, #[SensitiveParameter] string $temporaryPassword, #[SensitiveParameter] string $newPassword, ?Closure $beforeSwap = null): void
    {
        $owner = $this->eligibleOwner(DB::connection('mariadb'))->where('account_code', $accountCode);
        $this->passwords->replace($owner, $temporaryPassword, $newPassword, $beforeSwap);
    }

    private function eligibleOwner(ConnectionInterface $database): Builder
    {
        return $database->table('users')->where('status', 'pending_first_login')->where('must_change_password', 1)
            ->whereNotNull('password_hash')->whereRaw('temporary_password_expires_at > UTC_TIMESTAMP(6)')
            ->where(fn (Builder $query) => $query->whereNull('locked_until')->orWhereRaw('locked_until <= UTC_TIMESTAMP(6)'))
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('roles')
                ->whereColumn('roles.id', 'users.current_role_id')->where('key', 'owner')->where('is_system', 1))
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('owner_bootstrap')
                ->where('id', 1)->whereColumn('owner_user_id', 'users.id')->whereNotNull('completed_at'));
    }
}
