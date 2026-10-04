<?php

namespace App\Identity;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;

final class FirstPasswordChange
{
    /** The eligible builder must already be scoped to the submitted account code. */
    public function replace(Builder $eligible, #[SensitiveParameter] string $temporaryPassword, #[SensitiveParameter] string $newPassword, ?Closure $beforeSwap = null): void
    {
        $database = DB::connection('mariadb');
        if ($eligible->getConnection() !== $database || $database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0) {
            throw new RuntimeException('First password requires MariaDB without a surrounding transaction.');
        }
        $user = (clone $eligible)->first();
        if ($user === null || ! Hash::check($temporaryPassword, $user->password_hash)) {
            throw ValidationException::withMessages(['credentials' => __('first_password.rejected')]);
        }
        $this->validateNewPassword($newPassword, $user->password_hash);
        $newHash = Hash::make($newPassword);
        // Restricted onboarding can expire while the external password check is in flight.
        if ($beforeSwap !== null) {
            $beforeSwap();
        }
        // Compare-and-swap consumes the verified credential once, even if HTTP raced a security change.
        $changed = (clone $eligible)->where('id', $user->id)
            ->where('password_hash', $user->password_hash)->update([
                'password_hash' => $newHash, 'must_change_password' => 0,
                'temporary_password_expires_at' => null, 'password_changed_at' => DB::raw('UTC_TIMESTAMP(6)'),
                'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
        if ($changed !== 1) {
            throw ValidationException::withMessages(['credentials' => __('first_password.rejected')]);
        }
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
