<?php

namespace App\Identity;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use RuntimeException;

final class FirstOwnerBootstrap
{
    public function __construct(private readonly AccountCodeReservation $codes) {}

    /** @return array{account_code: string, temporary_password: string} */
    public function create(string $expectedDatabase, string $nameAr, string $nameEn, string $email, string $locale): array
    {
        $nameAr = trim($nameAr);
        $nameEn = trim($nameEn);
        $email = strtolower(trim($email));
        if ($nameAr === '' || $nameEn === '' || mb_strlen($nameAr) > 160 || mb_strlen($nameEn) > 160
            || strlen($email) > 254 || ! filter_var($email, FILTER_VALIDATE_EMAIL)
            || ! in_array($locale, ['ar', 'en'], true)) {
            throw new InvalidArgumentException('Valid Arabic and English names, recovery email and locale are required.');
        }

        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0
            || $expectedDatabase === '' || $expectedDatabase !== $database->getDatabaseName()
            || $expectedDatabase !== $database->selectOne('SELECT DATABASE() AS name')->name) {
            throw new RuntimeException('Owner bootstrap requires the explicitly confirmed MariaDB database and no surrounding transaction.');
        }

        $this->assertOpen($database, $database->table('owner_bootstrap')->where('id', 1)->first());
        $code = $this->codes->reserve('OWN');
        $password = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $hash = Hash::make($password);

        $database->transaction(function () use ($database, $code, $hash, $nameAr, $nameEn, $email, $locale): void {
            $guard = $database->table('owner_bootstrap')->where('id', 1)->lockForUpdate()->first();
            $this->assertOpen($database, $guard);
            $role = $database->table('roles')->where('key', 'owner')->first();
            if ($role !== null && ! $role->is_system) {
                throw new RuntimeException('Owner role must be a system role.');
            }

            $roleId = $role?->id ?? $database->table('roles')->insertGetId([
                'key' => 'owner', 'name_ar' => 'المالك', 'name_en' => 'Owner', 'is_system' => 1,
                'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
            $userId = $database->table('users')->insertGetId([
                'account_code' => $code, 'display_name_ar' => $nameAr, 'display_name_en' => $nameEn,
                'recovery_email' => $email, 'password_hash' => $hash, 'must_change_password' => 1,
                'temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 24 HOUR'),
                'current_role_id' => $roleId, 'preferred_locale' => $locale, 'status' => 'pending_first_login',
                'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
            $database->table('owner_bootstrap')->where('id', 1)->update([
                'owner_user_id' => $userId, 'completed_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
        });

        return ['account_code' => $code, 'temporary_password' => $password];
    }

    private function assertOpen(ConnectionInterface $database, ?object $guard): void
    {
        if ($guard === null || $guard->owner_user_id !== null || $guard->completed_at !== null
            || $database->table('users')->exists()) {
            throw new RuntimeException('Owner bootstrap is closed.');
        }
    }
}
