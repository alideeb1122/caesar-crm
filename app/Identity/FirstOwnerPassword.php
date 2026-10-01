<?php

namespace App\Identity;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;

final class FirstOwnerPassword
{
    public function replace(string $accountCode, #[SensitiveParameter] string $temporaryPassword, #[SensitiveParameter] string $newPassword, ?Closure $beforeSwap = null): void
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0) {
            throw new RuntimeException('First password requires MariaDB without a surrounding transaction.');
        }
        $owner = $this->eligibleOwner($database)->where('account_code', $accountCode)->first();
        if ($owner === null || ! Hash::check($temporaryPassword, $owner->password_hash)) {
            throw ValidationException::withMessages(['credentials' => __('first_password.rejected')]);
        }
        $this->validateNewPassword($newPassword, $owner->password_hash);
        $newHash = Hash::make($newPassword);
        // Restricted onboarding can expire while the external password check is in flight.
        if ($beforeSwap !== null) {
            $beforeSwap();
        }
        // Compare-and-swap consumes the verified credential once, even if HTTP raced a security change.
        $changed = $this->eligibleOwner($database)->where('id', $owner->id)
            ->where('password_hash', $owner->password_hash)->update([
                'password_hash' => $newHash, 'must_change_password' => 0,
                'temporary_password_expires_at' => null, 'password_changed_at' => DB::raw('UTC_TIMESTAMP(6)'),
                'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
        if ($changed !== 1) {
            throw ValidationException::withMessages(['credentials' => __('first_password.rejected')]);
        }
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

    private function validateNewPassword(#[SensitiveParameter] string $password, string $currentHash): void
    {
        if (Hash::check($password, $currentHash)) {
            throw ValidationException::withMessages(['password' => __('first_password.different')]);
        }
        // withMessages creates an empty validator; never retain raw inputs in an exception.
        (new PermanentPassword)->validate('password', $password, function (string $message): void {
            throw ValidationException::withMessages(['password' => $message]);
        });
    }
}
