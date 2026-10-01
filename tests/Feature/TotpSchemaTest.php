<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class TotpSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private int $userId;

    private const TIMESTAMP = '2026-10-01 00:00:00.123456';

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('TOTP schema requires isolated MariaDB CI.');
        }
        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'));
        $this->assertSame(getenv('CRM_MARIADB_DATABASE'), getenv('DB_DATABASE'));
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        DB::purge('mariadb');
        $this->database = DB::connection('mariadb');
        $this->database->beginTransaction();
        $roleId = $this->database->table('roles')->insertGetId([
            'key' => 'owner', 'name_ar' => 'المالك', 'name_en' => 'Owner', 'is_system' => 1,
            'created_at' => self::TIMESTAMP, 'updated_at' => self::TIMESTAMP,
        ]);
        $this->userId = $this->database->table('users')->insertGetId([
            'account_code' => 'OWN-SCHEMA', 'display_name_ar' => 'مالك', 'display_name_en' => 'Owner',
            'must_change_password' => 0, 'current_role_id' => $roleId, 'status' => 'pending_first_login',
            'created_at' => self::TIMESTAMP, 'updated_at' => self::TIMESTAMP,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->transactionLevel() > 0) {
            $this->database->rollBack();
        }
        parent::tearDown();
    }

    private function pendingCredential(): array
    {
        return [
            'user_id' => $this->userId, 'secret_ciphertext' => Crypt::encryptString(bin2hex(random_bytes(20))),
            'enrollment_expires_at' => self::TIMESTAMP, 'created_at' => self::TIMESTAMP, 'updated_at' => self::TIMESTAMP,
        ];
    }

    private function recoveryCode(): array
    {
        return ['user_id' => $this->userId, 'set_version' => 1, 'code_hash' => hash('sha256', random_bytes(32)), 'created_at' => self::TIMESTAMP];
    }

    private function assertRejected(callable $operation, int $expectedCode): void
    {
        try {
            $operation();
            $this->fail('Invalid TOTP persistence was accepted.');
        } catch (QueryException $error) {
            $this->assertSame($expectedCode, (int) ($error->errorInfo[1] ?? 0));
        }
    }

    public function test_storage_contract_has_restricted_foreign_keys_and_binary_hash_index(): void
    {
        foreach (['user_totp_credentials', 'recovery_codes'] as $tableName) {
            $table = $this->database->selectOne('SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', ['crm_ci_test', $tableName]);
            $this->assertNotNull($table);
            $this->assertSame('InnoDB', $table->ENGINE);
            $this->assertSame('utf8mb4_unicode_ci', $table->TABLE_COLLATION);
            $foreignKeys = $this->database->select('SELECT REFERENCED_TABLE_NAME, DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME = ?', ['crm_ci_test', $tableName]);
            $this->assertCount(1, $foreignKeys);
            $this->assertSame('users', $foreignKeys[0]->REFERENCED_TABLE_NAME);
            $this->assertSame('RESTRICT', $foreignKeys[0]->DELETE_RULE);
            $this->assertSame('RESTRICT', $foreignKeys[0]->UPDATE_RULE);
            $times = $this->database->select("SELECT DATETIME_PRECISION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? AND DATA_TYPE = 'datetime'", [$tableName]);
            $this->assertNotEmpty($times);
            foreach ($times as $column) {
                $this->assertSame(6, (int) $column->DATETIME_PRECISION);
            }
        }
        $hash = $this->database->selectOne("SELECT COLLATION_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'recovery_codes' AND COLUMN_NAME = 'code_hash'");
        $this->assertSame('ascii_bin', $hash->COLLATION_NAME);
        $this->assertSame(64, (int) $hash->CHARACTER_MAXIMUM_LENGTH);
        $index = $this->database->select("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'recovery_codes' AND INDEX_NAME = 'recovery_codes_available_index' ORDER BY SEQ_IN_INDEX");
        $this->assertSame(['user_id', 'set_version', 'used_at', 'revoked_at'], array_column($index, 'COLUMN_NAME'));
    }

    #[DataProvider('invalidCredentials')]
    public function test_invalid_credential_state_is_rejected(array $changes): void
    {
        $this->assertRejected(fn () => $this->database->table('user_totp_credentials')->insert(array_replace($this->pendingCredential(), $changes)), 4025);
        $this->assertSame(0, $this->database->table('user_totp_credentials')->count());
    }

    public static function invalidCredentials(): array
    {
        return [
            'blank ciphertext' => [['secret_ciphertext' => '   ']],
            'missing pending expiry' => [['enrollment_expires_at' => null]],
            'confirmed without step' => [['confirmed_at' => self::TIMESTAMP, 'recovery_set_version' => 1]],
            'step without confirmation' => [['last_used_timestep' => 123]],
            'attempt counter exceeds ceiling' => [['failed_attempts' => 6]],
            'lock without fifth failure' => [['failed_attempts' => 4, 'locked_until' => self::TIMESTAMP]],
            'pending recovery set' => [['recovery_set_version' => 1]],
            'confirmed without recovery set' => [['confirmed_at' => self::TIMESTAMP, 'last_used_timestep' => 123]],
            'acknowledgement without confirmation' => [['recovery_codes_acknowledged_at' => self::TIMESTAMP]],
        ];
    }

    #[DataProvider('invalidCodes')]
    public function test_invalid_recovery_code_state_is_rejected(array $changes): void
    {
        $this->assertRejected(fn () => $this->database->table('recovery_codes')->insert(array_replace($this->recoveryCode(), $changes)), 4025);
        $this->assertSame(0, $this->database->table('recovery_codes')->count());
    }

    public static function invalidCodes(): array
    {
        return [
            'zero version' => [['set_version' => 0]],
            'short hash' => [['code_hash' => str_repeat('a', 63)]],
            'uppercase hash' => [['code_hash' => str_repeat('A', 64)]],
            'not hexadecimal' => [['code_hash' => str_repeat('g', 64)]],
        ];
    }

    public function test_confirmation_and_revocation_history_are_preserved_without_deleting_user(): void
    {
        $credentialId = $this->database->table('user_totp_credentials')->insertGetId($this->pendingCredential());
        $this->database->table('user_totp_credentials')->where('id', $credentialId)->update([
            'confirmed_at' => self::TIMESTAMP, 'last_used_timestep' => 123, 'recovery_set_version' => 1,
            'recovery_codes_acknowledged_at' => self::TIMESTAMP, 'enrollment_expires_at' => null,
            'failed_attempts' => 5, 'locked_until' => self::TIMESTAMP,
        ]);
        $credential = $this->database->table('user_totp_credentials')->first();
        $this->assertSame(123, (int) $credential->last_used_timestep);
        $this->assertSame(self::TIMESTAMP, $credential->recovery_codes_acknowledged_at);
        $this->database->table('user_totp_credentials')->where('id', $credentialId)->update(['locked_until' => null]);
        $this->assertSame(5, (int) $this->database->table('user_totp_credentials')->value('failed_attempts'));
        $this->assertRejected(fn () => $this->database->table('user_totp_credentials')->where('id', $credentialId)->update(['last_used_timestep' => null]), 4025);
        $this->assertSame(123, (int) $this->database->table('user_totp_credentials')->value('last_used_timestep'));
        $this->assertRejected(fn () => $this->database->table('user_totp_credentials')->insert($this->pendingCredential()), 1062);
        $this->assertRejected(fn () => $this->database->table('user_totp_credentials')->insert(array_replace($this->pendingCredential(), ['user_id' => $this->userId + 1000000])), 1452);
        $code = $this->recoveryCode();
        $this->database->table('recovery_codes')->insert($code + ['used_at' => self::TIMESTAMP, 'revoked_at' => self::TIMESTAMP]);
        $this->assertRejected(fn () => $this->database->table('recovery_codes')->insert($code), 1062);
        $this->database->table('recovery_codes')->insert(array_replace($code, ['set_version' => 2]));
        $this->assertSame(2, $this->database->table('recovery_codes')->count());
        $this->assertRejected(fn () => $this->database->table('recovery_codes')->insert(array_replace($code, ['user_id' => $this->userId + 1000000])), 1452);
        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->userId)->delete(), 1451);
        $this->assertSame(1, $this->database->table('users')->where('id', $this->userId)->count());
    }

    public function test_rollback_refuses_populated_authentication_tables_without_losing_rows(): void
    {
        $this->database->table('user_totp_credentials')->insert($this->pendingCredential());
        $this->database->table('recovery_codes')->insert($this->recoveryCode());
        foreach ([
            '2026_10_01_000009_create_user_totp_credentials_table.php' => 'Refusing rollback of populated TOTP credentials.',
            '2026_10_01_000010_create_recovery_codes_table.php' => 'Refusing rollback of populated recovery codes.',
        ] as $filename => $message) {
            $migration = require database_path('migrations/'.$filename);
            try {
                $migration->down();
                $this->fail('Populated authentication material must survive rollback.');
            } catch (RuntimeException $error) {
                $this->assertSame($message, $error->getMessage());
            }
        }
        $this->assertSame(1, $this->database->table('user_totp_credentials')->count());
        $this->assertSame(1, $this->database->table('recovery_codes')->count());
        $this->assertSame(1, $this->database->transactionLevel());
    }
}
