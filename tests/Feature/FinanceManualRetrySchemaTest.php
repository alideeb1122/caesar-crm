<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Storage foundation for durable manual retry requests; authority, attempt identity and immutability belong to the future command and sender (D-145, D-146, D-186, D-187). */
class FinanceManualRetrySchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private const CREATED = '2026-10-22 07:00:00.000000';

    private const T0 = '2026-10-22 08:00:00.000000';

    private const T1 = '2026-10-22 08:02:00.000000';

    private const T2 = '2026-10-22 08:12:00.000000';

    private const TABLE = 'finance_manual_retries';

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Finance manual retry schema requires isolated MariaDB CI.');
        }
        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'));
        $this->assertSame(getenv('CRM_MARIADB_DATABASE'), getenv('DB_DATABASE'));
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        config()->set('database.default', 'mariadb');
        DB::purge('mariadb');
        $this->database = DB::connection('mariadb');
        // Every fixture and scenario row stays inside this transaction and is rolled back in tearDown().
        $this->database->beginTransaction();
        $this->createFixtures('FRETRY', 950041);
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->transactionLevel() > 0) {
            $this->database->rollBack();
        }
        parent::tearDown();
    }

    private function createFixtures(string $code, int $publicNumber): void
    {
        $times = ['created_at' => self::CREATED, 'updated_at' => self::CREATED];
        $roleId = $this->database->table('roles')->where('key', 'employee')->value('id');
        if ($roleId === null) {
            $roleId = $this->ids['created_role'] = $this->database->table('roles')->insertGetId(['key' => 'employee', 'name_ar' => 'موظف', 'name_en' => 'Employee', 'is_system' => 1] + $times);
        }
        $this->ids['department'] = $this->database->table('departments')->insertGetId([
            'code' => $code, 'name_ar' => 'قسم اختبار', 'name_en' => 'Finance retry department', 'status' => 'active', 'display_order' => 1,
        ] + $times);
        foreach (['user' => "CR-{$code}1", 'head' => "CR-{$code}2"] as $fixture => $accountCode) {
            $this->ids[$fixture] = $this->database->table('users')->insertGetId([
                'account_code' => $accountCode, 'display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'must_change_password' => 0,
                'current_department_id' => $this->ids['department'], 'current_role_id' => $roleId, 'status' => 'active',
            ] + $times);
        }
        $this->ids['country'] = $this->database->table('visa_countries')->insertGetId(['name_ar' => "دولة $code", 'name_en' => null, 'normalized_name' => "دولة $code", 'status' => 'active', 'display_order' => 1] + $times);
        $this->ids['type'] = $this->database->table('visa_types')->insertGetId(['country_id' => $this->ids['country'], 'name_ar' => 'نوع', 'name_en' => null, 'normalized_name' => 'نوع', 'status' => 'active', 'display_order' => 1] + $times);
        $this->ids['request'] = $this->database->table('visa_requests')->insertGetId([
            'public_id' => 'VIS-'.$publicNumber, 'creator_user_id' => $this->ids['user'], 'department_id' => $this->ids['department'], 'request_mode' => 'visa',
            'country_id' => $this->ids['country'], 'visa_type_id' => $this->ids['type'], 'country_name_ar_snapshot' => 'دولة', 'visa_type_name_ar_snapshot' => 'نوع',
            'requires_transport_route_snapshot' => 0, 'payment_status' => 'cash_customer', 'cash_location' => null, 'customer_type' => 'regular_customer', 'customer_name' => 'عميل',
            'submission_date' => '2026-10-22', 'status' => 'submitted', 'preparation_status' => 'preparing', 'currency_code' => 'USD',
            'sale_amount' => '1.000', 'cost_amount' => '0.000', 'initial_notes' => 'ملاحظة', 'current_version' => 1,
        ] + $times);
        $this->database->table('visa_request_versions')->insert([
            'visa_request_id' => $this->ids['request'], 'version_number' => 1, 'approved_snapshot' => '{"request_mode":"visa"}',
            'traveler_passports_snapshot' => '["N1234567"]', 'attachment_ids_snapshot' => '[]', 'source_kind' => 'create', 'source_id' => null,
            'approved_by_user_id' => $this->ids['user'], 'approved_at' => self::CREATED, 'locked_at' => null,
        ]);
        $this->ids['notification'] = $this->database->table('finance_notifications')->insertGetId([
            'visa_request_id' => $this->ids['request'], 'record_version' => 1, 'department_id' => $this->ids['department'], 'creator_user_id' => $this->ids['user'],
            'event_type' => 'request', 'event_key' => "fin-retry-$code", 'payload_snapshot' => '{"public_id":"VIS-'.$publicNumber.'"}', 'status' => 'queued',
            'created_at' => self::CREATED, 'next_attempt_at' => self::CREATED, 'delivered_at' => null, 'previous_notification_id' => null, 'superseded_by_id' => null,
        ]);
        foreach (['recipient' => 'finance@example.test', 'other_recipient' => 'audit@example.test'] as $fixture => $email) {
            $this->ids[$fixture] = $this->database->table('finance_recipients')->insertGetId([
                'finance_notification_id' => $this->ids['notification'], 'email_snapshot' => $email, 'delivery_status' => 'queued', 'delivered_at' => null,
            ]);
        }
        // The real manual attempt that a request requested at T0 by the head may later be consumed by.
        $this->ids['attempt'] = $this->attempt();
    }

    private function deleteCommittedFixtures(): void
    {
        $only = fn (string ...$keys) => array_values(array_filter(array_map(fn ($key) => $this->ids[$key] ?? null, $keys)));
        $this->database->table(self::TABLE)->whereIn('finance_recipient_id', $only('recipient', 'other_recipient'))->delete();
        $this->database->table('finance_delivery_attempts')->whereIn('finance_recipient_id', $only('recipient', 'other_recipient'))->delete();
        $this->database->table('finance_recipients')->whereIn('id', $only('recipient', 'other_recipient'))->delete();
        $this->database->table('finance_notifications')->whereIn('id', $only('notification'))->delete();
        $this->database->table('visa_request_versions')->whereIn('visa_request_id', $only('request'))->delete();
        $this->database->table('visa_requests')->whereIn('id', $only('request'))->delete();
        $this->database->table('visa_types')->whereIn('id', $only('type'))->delete();
        $this->database->table('visa_countries')->whereIn('id', $only('country'))->delete();
        $this->database->table('users')->whereIn('id', $only('user', 'head'))->delete();
        $this->database->table('departments')->whereIn('id', $only('department'))->delete();
        $this->database->table('roles')->whereIn('id', $only('created_role'))->delete();
    }

    /** Inserts a closed delivery attempt; defaults to a failed manual attempt by the head started after T0. */
    private function attempt(array $overrides = []): int
    {
        return $this->database->table('finance_delivery_attempts')->insertGetId($this->resolve(array_replace([
            'finance_recipient_id' => '@recipient', 'attempt_number' => 1, 'trigger_kind' => 'manual', 'actor_user_id' => '@head',
            'scheduled_at' => self::T1, 'started_at' => self::T1, 'finished_at' => self::T2, 'result' => 'failed', 'safe_error_code' => 'smtp_rejected',
        ], $overrides)));
    }

    private function row(array $overrides = []): array
    {
        return $this->resolve(array_replace([
            'finance_recipient_id' => '@recipient', 'actor_user_id' => '@head', 'requested_at' => self::T0, 'delivery_attempt_id' => null, 'cancelled_at' => null,
        ], $overrides));
    }

    private function insertId(array $overrides = []): int
    {
        return $this->database->table(self::TABLE)->insertGetId($this->row($overrides));
    }

    /** '@fixture' resolves to a fixture id; '#table' resolves to an id that does not exist in that table. */
    private function resolve(array $values): array
    {
        return array_map(fn ($value) => match (true) {
            is_string($value) && str_starts_with($value, '@') => $this->ids[substr($value, 1)],
            is_string($value) && str_starts_with($value, '#') => (int) $this->database->table(substr($value, 1))->max('id') + 1000,
            default => $value,
        }, $values);
    }

    private function assertRejected(callable $operation, int $expectedCode): void
    {
        try {
            $operation();
            $this->fail('Invalid row was accepted.');
        } catch (QueryException $error) {
            $this->assertSame($expectedCode, (int) ($error->errorInfo[1] ?? 0), $error->getMessage());
        }
    }

    /** @return list<array{?int, ?string, ?int}> consuming attempt, cancellation time and pending marker in id order */
    private function history(string $recipient): array
    {
        return $this->database->table(self::TABLE)->where('finance_recipient_id', $this->ids[$recipient])->orderBy('id')->get()
            ->map(fn ($retry) => [
                $retry->delivery_attempt_id === null ? null : (int) $retry->delivery_attempt_id,
                $retry->cancelled_at,
                $retry->pending_marker === null ? null : (int) $retry->pending_marker,
            ])
            ->all();
    }

    public function test_storage_contract_matches_manual_retries(): void
    {
        $meta = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [self::TABLE]);
        $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$meta->ENGINE, $meta->TABLE_COLLATION]);
        $id = ['bigint(20) unsigned', 'NO', null, ''];
        $expected = [
            'id' => ['bigint(20) unsigned', 'NO', null, 'auto_increment'], 'finance_recipient_id' => $id, 'actor_user_id' => $id,
            'requested_at' => ['datetime(6)', 'NO', null, ''], 'delivery_attempt_id' => ['bigint(20) unsigned', 'YES', null, ''],
            'cancelled_at' => ['datetime(6)', 'YES', null, ''], 'pending_marker' => ['tinyint(3) unsigned', 'YES', null, 'STORED GENERATED'],
        ];
        $actual = [];
        foreach ($this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [self::TABLE]) as $column) {
            $actual[$column->COLUMN_NAME] = [$column->COLUMN_TYPE, $column->IS_NULLABLE, $column->COLLATION_NAME, $column->EXTRA];
            // Every request value is written explicitly by the future command; nothing may silently default.
            $this->assertTrue($column->COLUMN_DEFAULT === null || $column->COLUMN_DEFAULT === 'NULL', $column->COLUMN_NAME);
        }
        ksort($actual);
        ksort($expected);
        $this->assertSame($expected, $actual);
    }

    public function test_indexes_foreign_keys_and_named_checks_match_contract(): void
    {
        $indexes = [];
        foreach ($this->database->select("SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX", [self::TABLE]) as $index) {
            $indexes[$index->INDEX_NAME.':'.$index->NON_UNIQUE][] = $index->COLUMN_NAME;
        }
        ksort($indexes, SORT_STRING);
        // All three foreign keys are backed by the explicit keys, so InnoDB generates no extra index.
        $this->assertSame([
            'PRIMARY:0' => ['id'],
            'finance_manual_retries_actor_index:1' => ['actor_user_id'],
            'finance_manual_retries_attempt_unique:0' => ['delivery_attempt_id'],
            'finance_manual_retries_pending_unique:0' => ['finance_recipient_id', 'pending_marker'],
        ], $indexes);

        $references = $this->database->select("SELECT k.CONSTRAINT_NAME, GROUP_CONCAT(k.COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS columns, k.REFERENCED_TABLE_NAME, GROUP_CONCAT(k.REFERENCED_COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS referenced, r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = 'crm_ci_test' AND k.TABLE_NAME = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL GROUP BY k.CONSTRAINT_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE, r.UPDATE_RULE ORDER BY BINARY k.CONSTRAINT_NAME", [self::TABLE]);
        $this->assertSame([
            ['finance_manual_retries_actor_foreign', 'actor_user_id', 'users', 'id', 'RESTRICT', 'RESTRICT'],
            ['finance_manual_retries_attempt_foreign', 'delivery_attempt_id', 'finance_delivery_attempts', 'id', 'RESTRICT', 'RESTRICT'],
            ['finance_manual_retries_recipient_foreign', 'finance_recipient_id', 'finance_recipients', 'id', 'RESTRICT', 'RESTRICT'],
        ], array_map(fn ($reference) => array_values((array) $reference), $references));

        $this->assertSame(
            ['chk_finance_manual_retries_cancel_time', 'chk_finance_manual_retries_terminal'],
            array_map(fn ($check) => $check->CONSTRAINT_NAME, $this->database->select("SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? AND CONSTRAINT_NAME LIKE 'chk\\_%' ORDER BY BINARY CONSTRAINT_NAME", [self::TABLE])),
        );
    }

    public static function validRows(): array
    {
        return [
            'pending request' => [[]],
            'pending request for other recipient' => [['finance_recipient_id' => '@other_recipient']],
            'request time keeps microseconds' => [['requested_at' => '2026-10-22 08:00:00.123456']],
            'cancelled in the request microsecond' => [['cancelled_at' => self::T0]],
            'cancelled later' => [['cancelled_at' => self::T2]],
            'consumed by its manual attempt' => [['delivery_attempt_id' => '@attempt']],
        ];
    }

    #[DataProvider('validRows')]
    public function test_valid_rows_are_stored_exactly(array $overrides): void
    {
        $row = $this->row($overrides);
        $stored = (array) $this->database->table(self::TABLE)->where('id', $this->database->table(self::TABLE)->insertGetId($row))->first();
        foreach ($row as $column => $value) {
            $this->assertSame($value, is_int($value) ? (int) $stored[$column] : $stored[$column], $column);
        }
        $pending = $row['delivery_attempt_id'] === null && $row['cancelled_at'] === null;
        $this->assertSame($pending ? 1 : null, $stored['pending_marker'] === null ? null : (int) $stored['pending_marker']);
    }

    public static function invalidRows(): array
    {
        return [
            'consumed and cancelled' => [['delivery_attempt_id' => '@attempt', 'cancelled_at' => self::T2], 4025],
            'consumed and cancelled in the request microsecond' => [['delivery_attempt_id' => '@attempt', 'cancelled_at' => self::T0], 4025],
            'cancelled before request' => [['cancelled_at' => '2026-10-22 07:59:59.999999'], 4025],
            'negative attempt reference' => [['delivery_attempt_id' => -1], 1264],
            'impossible request date' => [['requested_at' => '2026-02-30 08:00:00'], 1292],
            'impossible cancellation date' => [['cancelled_at' => '2026-02-30 08:00:00'], 1292],
            'missing recipient' => [['finance_recipient_id' => '#finance_recipients'], 1452],
            'missing actor' => [['actor_user_id' => '#users'], 1452],
            'missing attempt' => [['delivery_attempt_id' => '#finance_delivery_attempts'], 1452],
            'null recipient' => [['finance_recipient_id' => null], 1048],
            'null actor' => [['actor_user_id' => null], 1048],
            'null request time' => [['requested_at' => null], 1048],
        ];
    }

    #[DataProvider('invalidRows')]
    public function test_invalid_rows_are_rejected_with_exact_error(array $overrides, int $code): void
    {
        $before = $this->database->table(self::TABLE)->count();
        $this->assertRejected(fn () => $this->database->table(self::TABLE)->insert($this->row($overrides)), $code);
        $this->assertSame($before, $this->database->table(self::TABLE)->count());
    }

    public function test_one_pending_request_per_recipient_with_unlimited_consumed_and_cancelled_history(): void
    {
        $retries = fn () => $this->database->table(self::TABLE);
        $first = $this->insertId();
        $this->assertRejected(fn () => $this->insertId(['requested_at' => self::T1]), 1062);
        // Another recipient of the same notification has its own pending request.
        $this->insertId(['finance_recipient_id' => '@other_recipient']);

        // A request ends once, either consumed by one attempt or cancelled, never both.
        $this->assertRejected(fn () => $retries()->where('id', $first)->update(['delivery_attempt_id' => $this->ids['attempt'], 'cancelled_at' => self::T1]), 4025);
        $this->assertSame(1, $retries()->where('id', $first)->update(['delivery_attempt_id' => $this->ids['attempt']]));
        $this->assertRejected(fn () => $retries()->where('id', $first)->update(['cancelled_at' => self::T2]), 4025);

        // One attempt consumes at most one request.
        $second = $this->insertId(['requested_at' => self::T2]);
        $this->assertRejected(fn () => $retries()->where('id', $second)->update(['delivery_attempt_id' => $this->ids['attempt']]), 1062);
        $this->assertRejected(fn () => $retries()->where('id', $second)->update(['cancelled_at' => self::T1]), 4025);
        $this->assertSame(1, $retries()->where('id', $second)->update(['cancelled_at' => self::T2]));

        $this->insertId(['requested_at' => self::T2]);
        // Reopening history while another request is pending still cannot produce a second pending request.
        $this->assertRejected(fn () => $retries()->where('id', $first)->update(['delivery_attempt_id' => null]), 1062);
        $this->assertRejected(fn () => $retries()->where('id', $second)->update(['cancelled_at' => null]), 1062);

        $this->assertSame([[$this->ids['attempt'], null, null], [null, self::T2, null], [null, null, 1]], $this->history('recipient'));
        $this->assertSame([[null, null, 1]], $this->history('other_recipient'));
    }

    public function test_request_parents_and_consuming_attempt_are_restricted(): void
    {
        // Remove the fixture attempt so each parent below is referenced only by the request.
        $this->database->table('finance_delivery_attempts')->where('id', $this->ids['attempt'])->delete();
        $retry = $this->insertId();

        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->ids['head'])->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->ids['head'])->update(['id' => $this->ids['head'] + 1000]), 1451);
        $this->assertRejected(fn () => $this->database->table('finance_recipients')->where('id', $this->ids['recipient'])->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('finance_recipients')->where('id', $this->ids['recipient'])->update(['id' => $this->ids['recipient'] + 1000]), 1451);

        $attempt = $this->attempt(['finished_at' => self::T1, 'result' => 'unknown', 'safe_error_code' => 'smtp_outcome_unknown']);
        $this->assertSame(1, $this->database->table(self::TABLE)->where('id', $retry)->update(['delivery_attempt_id' => $attempt]));
        $this->assertRejected(fn () => $this->database->table('finance_delivery_attempts')->where('id', $attempt)->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('finance_delivery_attempts')->where('id', $attempt)->update(['id' => $attempt + 1000]), 1451);

        $this->assertSame(1, $this->database->table(self::TABLE)->where('id', $retry)->delete());
        $this->assertSame(1, $this->database->table('finance_delivery_attempts')->where('id', $attempt)->delete());
        $this->assertSame(1, $this->database->table('finance_recipients')->where('id', $this->ids['recipient'])->delete());
    }

    public function test_schema_does_not_prove_attempt_identity_actor_authority_or_immutable_history(): void
    {
        // Documented limit: the future retry command and sender must refuse every row below; the schema alone accepts them.
        $automatic = $this->attempt(['finance_recipient_id' => '@other_recipient', 'trigger_kind' => 'automatic', 'actor_user_id' => null]);
        $foreign = $this->insertId(['delivery_attempt_id' => $automatic]);
        $early = $this->insertId(['finance_recipient_id' => '@other_recipient', 'actor_user_id' => '@user', 'requested_at' => self::T2, 'delivery_attempt_id' => $this->ids['attempt']]);
        $this->assertSame(1, $this->database->table(self::TABLE)->where('id', $early)->update(['delivery_attempt_id' => null, 'requested_at' => self::T0]));
        $this->assertSame(1, $this->database->table(self::TABLE)->where('id', $foreign)->update(['delivery_attempt_id' => null, 'cancelled_at' => self::T1]));

        $this->assertSame([[null, self::T1, null]], $this->history('recipient'));
        $this->assertSame([[null, null, 1]], $this->history('other_recipient'));
    }

    public function test_populated_reverse_migration_refuses_and_keeps_rows(): void
    {
        $this->insertId();
        $migration = require database_path('migrations/2026_10_23_000041_create_finance_manual_retries_table.php');
        try {
            $migration->down();
            $this->fail('Populated finance_manual_retries rollback must be refused.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated finance manual retries.', $error->getMessage());
        }
        $this->assertSame(1, $this->database->table(self::TABLE)->count());
        $this->assertSame(1, $this->database->transactionLevel());
    }

    public function test_uncommitted_pending_request_blocks_only_its_recipient_until_commit_then_duplicates(): void
    {
        // A peer session cannot see transactional fixtures, so this scenario commits its own uniquely coded rows and removes them by id.
        $this->database->rollBack();
        $this->ids = [];
        config()->set('database.connections.mariadb_peer', config('database.connections.mariadb'));
        $peer = DB::connection('mariadb_peer');
        try {
            $this->createFixtures('FRETLOCK', 950042);
            $this->database->beginTransaction();
            $this->database->table(self::TABLE)->insert($this->row());

            $peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $peer->beginTransaction();
            $this->assertSame(0, $peer->table(self::TABLE)->where('finance_recipient_id', $this->ids['recipient'])->count());
            $this->assertRejected(fn () => $peer->table(self::TABLE)->insert($this->row(['requested_at' => self::T1])), 1205);
            $this->assertTrue($peer->table(self::TABLE)->insert($this->row(['finance_recipient_id' => '@other_recipient'])));
            $peer->rollBack();

            $this->database->commit();
            $this->assertRejected(fn () => $peer->table(self::TABLE)->insert($this->row(['requested_at' => self::T1])), 1062);
            $this->assertSame([[null, null, 1]], $this->history('recipient'));
            $this->assertSame([], $this->history('other_recipient'));
        } finally {
            if ($peer->transactionLevel() > 0) {
                $peer->rollBack();
            }
            DB::purge('mariadb_peer');
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->deleteCommittedFixtures();
        }
        $this->assertSame(0, $this->database->table(self::TABLE)->whereIn('finance_recipient_id', [$this->ids['recipient'], $this->ids['other_recipient']])->count());
        $this->assertSame(0, $this->database->table('finance_recipients')->whereIn('id', [$this->ids['recipient'], $this->ids['other_recipient']])->count());
    }
}
