<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PasswordResetTokensSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private int $userId;

    private const CREATED = '2026-10-16 00:00:00.123456';

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Password reset token schema requires isolated MariaDB CI.');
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
            'key' => 'owner', 'name_ar' => 'مالك', 'name_en' => 'Owner', 'is_system' => 1,
            'created_at' => self::CREATED, 'updated_at' => self::CREATED,
        ]);
        $this->userId = $this->database->table('users')->insertGetId([
            'account_code' => 'OWN-RESET', 'display_name_ar' => 'مالك', 'display_name_en' => 'Owner',
            'current_role_id' => $roleId, 'must_change_password' => 0, 'status' => 'pending_first_login',
            'created_at' => self::CREATED, 'updated_at' => self::CREATED,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->transactionLevel() > 0) {
            $this->database->rollBack();
        }
        parent::tearDown();
    }

    private function tokenRow(array $overrides = []): array
    {
        return array_replace(['user_id' => $this->userId, 'created_at' => self::CREATED], $overrides);
    }

    private function minted(array $overrides = []): array
    {
        return $this->tokenRow(array_replace([
            'token_hash' => hash('sha256', random_bytes(32)), 'expires_at' => '2026-10-16 00:15:00.123456',
        ], $overrides));
    }

    private function assertRejected(callable $operation, int $expectedCode): void
    {
        try {
            $operation();
            $this->fail('Invalid password reset token was accepted.');
        } catch (QueryException $error) {
            $this->assertSame($expectedCode, (int) ($error->errorInfo[1] ?? 0));
        }
    }

    public function test_storage_contract_keeps_only_hashed_fields_and_restricted_user(): void
    {
        $table = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'password_reset_tokens'");
        $this->assertSame('InnoDB', $table->ENGINE);
        $this->assertSame('utf8mb4_unicode_ci', $table->TABLE_COLLATION);
        $columns = $this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, DATETIME_PRECISION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'password_reset_tokens'");
        $types = [
            'id' => 'bigint(20) unsigned', 'user_id' => 'bigint(20) unsigned', 'token_hash' => 'char(64)',
            'expires_at' => 'datetime(6)', 'used_at' => 'datetime(6)', 'revoked_at' => 'datetime(6)', 'created_at' => 'datetime(6)',
        ];
        $this->assertCount(7, $columns);
        foreach ($columns as $column) {
            $this->assertSame($types[$column->COLUMN_NAME], $column->COLUMN_TYPE, $column->COLUMN_NAME);
            $this->assertSame(in_array($column->COLUMN_NAME, ['id', 'user_id', 'created_at'], true) ? 'NO' : 'YES', $column->IS_NULLABLE, $column->COLUMN_NAME);
            if (str_ends_with($column->COLUMN_NAME, '_at')) {
                $this->assertSame(6, (int) $column->DATETIME_PRECISION);
            }
        }
        $this->assertSame('ascii_bin', collect($columns)->firstWhere('COLUMN_NAME', 'token_hash')->COLLATION_NAME);
        $foreignKeys = $this->database->select("SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'password_reset_tokens' AND REFERENCED_TABLE_NAME IS NOT NULL");
        $this->assertCount(1, $foreignKeys);
        $this->assertSame(['user_id', 'users', 'id'], [$foreignKeys[0]->COLUMN_NAME, $foreignKeys[0]->REFERENCED_TABLE_NAME, $foreignKeys[0]->REFERENCED_COLUMN_NAME]);
        $reference = $this->database->selectOne("SELECT DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'password_reset_tokens'");
        $this->assertSame(['RESTRICT', 'RESTRICT'], [$reference->DELETE_RULE, $reference->UPDATE_RULE]);
        $indexes = [];
        foreach ($this->database->select("SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'password_reset_tokens' ORDER BY INDEX_NAME, SEQ_IN_INDEX") as $index) {
            $indexes[$index->INDEX_NAME.':'.$index->NON_UNIQUE][] = $index->COLUMN_NAME;
        }
        // information_schema orders index names by collation; compare keys in byte order.
        ksort($indexes, SORT_STRING);
        $this->assertSame([
            'PRIMARY:0' => ['id'], 'password_reset_token_hash_unique:0' => ['token_hash'],
            'password_reset_tokens_user_index:1' => ['user_id', 'created_at'],
        ], $indexes);
    }

    public static function invalidTokens(): array
    {
        $hash = hash('sha256', 'fixture');

        return [
            'hash without expiry' => [['token_hash' => $hash]],
            'expiry without hash' => [['expires_at' => '2026-10-16 00:15:00.123456']],
            'uppercase hash' => [['token_hash' => strtoupper($hash), 'expires_at' => '2026-10-16 00:15:00.123456']],
            'short hash' => [['token_hash' => substr($hash, 1), 'expires_at' => '2026-10-16 00:15:00.123456']],
            'non hex hash' => [['token_hash' => str_repeat('g', 64), 'expires_at' => '2026-10-16 00:15:00.123456']],
            'expiry at creation' => [['token_hash' => $hash, 'expires_at' => self::CREATED]],
            'used before mint' => [['used_at' => '2026-10-16 00:01:00.000000']],
            'used before creation' => [['token_hash' => $hash, 'expires_at' => '2026-10-16 00:15:00.123456', 'used_at' => '2026-10-16 00:00:00.123455']],
            'used after expiry' => [['token_hash' => $hash, 'expires_at' => '2026-10-16 00:15:00.123456', 'used_at' => '2026-10-16 00:15:00.123457']],
            'revoked before creation' => [['revoked_at' => '2026-10-16 00:00:00.123455']],
        ];
    }

    #[DataProvider('invalidTokens')]
    public function test_incoherent_lifecycle_is_rejected(array $overrides): void
    {
        $this->assertRejected(fn () => $this->database->table('password_reset_tokens')->insert($this->tokenRow($overrides)), 4025);
        $this->assertSame(0, $this->database->table('password_reset_tokens')->count());
    }

    public function test_coherent_lifecycle_states_including_used_and_revoked_history_are_kept(): void
    {
        $rows = [
            'queued' => $this->tokenRow(),
            'revoked before mint' => $this->tokenRow(['revoked_at' => self::CREATED]),
            'minted' => $this->minted(),
            'used at expiry' => $this->minted(['used_at' => '2026-10-16 00:15:00.123456']),
            'revoked minted' => $this->minted(['revoked_at' => '2026-10-16 00:20:00.000000']),
            'used then revoked' => $this->minted(['used_at' => '2026-10-16 00:01:00.000000', 'revoked_at' => '2026-10-16 00:01:00.000000']),
        ];
        foreach ($rows as $label => $row) {
            $id = $this->database->table('password_reset_tokens')->insertGetId($row);
            $this->assertSame($row['token_hash'] ?? null, $this->database->table('password_reset_tokens')->where('id', $id)->value('token_hash'), $label);
        }
        $this->assertSame(count($rows), $this->database->table('password_reset_tokens')->where('user_id', $this->userId)->count());
    }

    public function test_hash_is_globally_unique_and_user_reference_is_restricted(): void
    {
        $token = $this->minted();
        $this->database->table('password_reset_tokens')->insert($token);
        $this->assertRejected(fn () => $this->database->table('password_reset_tokens')->insert($this->minted(['token_hash' => $token['token_hash']])), 1062);
        $this->assertRejected(fn () => $this->database->table('password_reset_tokens')->insert($this->tokenRow(['user_id' => 1000000])), 1452);
        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->userId)->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->userId)->update(['id' => 1000000]), 1451);
    }

    public function test_populated_rollback_keeps_rows_and_transaction(): void
    {
        $id = $this->database->table('password_reset_tokens')->insertGetId($this->tokenRow());
        $migration = require database_path('migrations/2026_10_16_000014_create_password_reset_tokens_table.php');
        try {
            $migration->down();
            $this->fail('Populated password reset tokens must survive rollback.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated password reset tokens.', $error->getMessage());
        }
        $this->assertSame(1, $this->database->transactionLevel());
        $this->assertNotNull($this->database->table('password_reset_tokens')->find($id));
    }
}
