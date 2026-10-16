<?php

namespace App\Identity;

use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** Spending a D-247 backup code inside Owner password recovery; issuance and counts stay session-bound in OwnerRecoveryCodes. */
final class OwnerRecoveryCodeUsage
{
    /** SHA-256 of a well-formed code, ignoring case, spaces and hyphens; null without any lookup otherwise. */
    public function hash(#[SensitiveParameter] string $code): ?string
    {
        $code = strlen($code) > 128 ? '' : strtolower(str_replace([' ', '-'], '', $code));

        return preg_match('/\A[a-f0-9]{32}\z/D', $code) === 1 ? hash('sha256', $code) : null;
    }

    /** Unlocked pre-check: an unused code (this one, when given) is left in the Owner's newest set. */
    public function usable(int $ownerId, #[SensitiveParameter] ?string $hash = null): bool
    {
        $rows = DB::connection('mariadb')->table('recovery_codes')->where('user_id', $ownerId);
        $version = (clone $rows)->max('set_version');
        if ($version === null) {
            return false;
        }
        $rows->where('set_version', $version)->whereNull('used_at')->whereNull('revoked_at');

        return ($hash === null ? $rows : $rows->where('code_hash', $hash))->exists();
    }

    /** Spends one unused code of the newest set. The caller holds the Owner's user lock, the order issuance keeps. */
    public function consumeLocked(int $ownerId, #[SensitiveParameter] string $hash, string $now): bool
    {
        $rows = DB::connection('mariadb')->table('recovery_codes')->where('user_id', $ownerId);
        $version = (clone $rows)->lockForUpdate()->max('set_version');

        return $version !== null && $rows->where('set_version', $version)->where('code_hash', $hash)
            ->whereNull('used_at')->whereNull('revoked_at')->update(['used_at' => $now]) === 1;
    }
}
