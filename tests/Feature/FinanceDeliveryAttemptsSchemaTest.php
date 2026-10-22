<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Storage foundation for per-recipient delivery attempts; terminal immutability belongs to the sender (D-145, D-146, D-156). */
class FinanceDeliveryAttemptsSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private const CREATED = '2026-10-22 07:00:00.000000';

    private const T0 = '2026-10-22 08:00:00.000000';

    private const T1 = '2026-10-22 08:02:00.000000';

    private const T2 = '2026-10-22 08:12:00.000000';

    private const TABLE = 'finance_delivery_attempts';

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Finance delivery attempt schema requires isolated MariaDB CI.');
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
        $this->createFixtures('FDELIV', 950001);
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
            'code' => $code, 'name_ar' => 'قسم اختبار', 'name_en' => 'Finance delivery department', 'status' => 'active', 'display_order' => 1,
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
            'event_type' => 'request', 'event_key' => "fin-delivery-$code", 'payload_snapshot' => '{"public_id":"VIS-'.$publicNumber.'"}', 'status' => 'queued',
            'created_at' => self::CREATED, 'next_attempt_at' => self::CREATED, 'delivered_at' => null, 'previous_notification_id' => null, 'superseded_by_id' => null,
        ]);
        foreach (['recipient' => 'finance@example.test', 'other_recipient' => 'audit@example.test'] as $fixture => $email) {
            $this->ids[$fixture] = $this->database->table('finance_recipients')->insertGetId([
                'finance_notification_id' => $this->ids['notification'], 'email_snapshot' => $email, 'delivery_status' => 'queued', 'delivered_at' => null,
            ]);
        }
    }

    private function deleteCommittedFixtures(): void
    {
        $only = fn (string ...$keys) => array_values(array_filter(array_map(fn ($key) => $this->ids[$key] ?? null, $keys)));
        $this->database->table(self::TABLE)->whereIn('finance_recipient_id', $only('recipient', 'other_recipient'))->delete();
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

    private function row(array $overrides = []): array
    {
        return $this->resolve(array_replace([
            'finance_recipient_id' => '@recipient', 'attempt_number' => 1, 'trigger_kind' => 'automatic', 'actor_user_id' => null,
            'scheduled_at' => self::T0, 'started_at' => self::T0, 'finished_at' => null, 'result' => null, 'safe_error_code' => null,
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

    /** @return list<array{int, ?string, ?string, ?int}> attempt number, result, safe code and open marker in number order */
    private function history(string $recipient): array
    {
        return $this->database->table(self::TABLE)->where('finance_recipient_id', $this->ids[$recipient])->orderBy('attempt_number')->get()
            ->map(fn ($attempt) => [(int) $attempt->attempt_number, $attempt->result, $attempt->safe_error_code, $attempt->open_marker === null ? null : (int) $attempt->open_marker])
            ->all();
    }

    public function test_storage_contract_matches_delivery_attempts(): void
    {
        $meta = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [self::TABLE]);
        $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$meta->ENGINE, $meta->TABLE_COLLATION]);
        $id = ['bigint(20) unsigned', 'NO', null, ''];
        $time = ['datetime(6)', 'NO', null, ''];
        $expected = [
            'id' => ['bigint(20) unsigned', 'NO', null, 'auto_increment'], 'finance_recipient_id' => $id, 'attempt_number' => ['int(10) unsigned', 'NO', null, ''],
            'trigger_kind' => ['varchar(16)', 'NO', 'ascii_bin', ''], 'actor_user_id' => ['bigint(20) unsigned', 'YES', null, ''],
            'scheduled_at' => $time, 'started_at' => $time, 'finished_at' => ['datetime(6)', 'YES', null, ''],
            'result' => ['varchar(16)', 'YES', 'ascii_bin', ''], 'safe_error_code' => ['varchar(64)', 'YES', 'ascii_bin', ''],
            'open_marker' => ['tinyint(3) unsigned', 'YES', null, 'STORED GENERATED'],
        ];
        $actual = [];
        foreach ($this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [self::TABLE]) as $column) {
            $actual[$column->COLUMN_NAME] = [$column->COLUMN_TYPE, $column->IS_NULLABLE, $column->COLLATION_NAME, $column->EXTRA];
            // Every attempt value is written explicitly by the future sender; nothing may silently default.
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
        // Both foreign keys are backed by the explicit keys, so InnoDB generates no extra index.
        $this->assertSame([
            'PRIMARY:0' => ['id'],
            'finance_delivery_attempts_actor_index:1' => ['actor_user_id'],
            'finance_delivery_attempts_number_unique:0' => ['finance_recipient_id', 'attempt_number'],
            'finance_delivery_attempts_open_unique:0' => ['finance_recipient_id', 'open_marker'],
            'finance_delivery_attempts_recipient_started_index:1' => ['finance_recipient_id', 'started_at', 'id'],
        ], $indexes);

        $references = $this->database->select("SELECT k.CONSTRAINT_NAME, GROUP_CONCAT(k.COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS columns, k.REFERENCED_TABLE_NAME, GROUP_CONCAT(k.REFERENCED_COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS referenced, r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = 'crm_ci_test' AND k.TABLE_NAME = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL GROUP BY k.CONSTRAINT_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE, r.UPDATE_RULE ORDER BY BINARY k.CONSTRAINT_NAME", [self::TABLE]);
        $this->assertSame([
            ['finance_delivery_attempts_actor_foreign', 'actor_user_id', 'users', 'id', 'RESTRICT', 'RESTRICT'],
            ['finance_delivery_attempts_recipient_foreign', 'finance_recipient_id', 'finance_recipients', 'id', 'RESTRICT', 'RESTRICT'],
        ], array_map(fn ($reference) => array_values((array) $reference), $references));

        $this->assertSame(
            array_map(fn ($name) => "chk_finance_delivery_attempts_$name", ['actor', 'completion', 'error', 'number', 'result', 'times', 'trigger']),
            array_map(fn ($check) => $check->CONSTRAINT_NAME, $this->database->select("SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? AND CONSTRAINT_NAME LIKE 'chk\\_%' ORDER BY BINARY CONSTRAINT_NAME", [self::TABLE])),
        );
    }

    public static function validRows(): array
    {
        $manual = ['trigger_kind' => 'manual', 'actor_user_id' => '@head'];

        return [
            'automatic open attempt' => [[]],
            'manual open attempt' => [$manual],
            'started after schedule' => [['scheduled_at' => self::T0, 'started_at' => self::T1]],
            'delivered in the start microsecond' => [['finished_at' => self::T0, 'result' => 'delivered']],
            'delivered later' => [['started_at' => self::T1, 'finished_at' => self::T2, 'result' => 'delivered']],
            'failed with safe code' => [['finished_at' => self::T1, 'result' => 'failed', 'safe_error_code' => 'smtp_rejected']],
            'failed with numeric code part' => [['finished_at' => self::T1, 'result' => 'failed', 'safe_error_code' => 'smtp_550']],
            'uncertain outcome with safe code' => [['finished_at' => self::T1, 'result' => 'unknown', 'safe_error_code' => 'smtp_outcome_unknown']],
            'manual uncertain outcome' => [['finished_at' => self::T1, 'result' => 'unknown', 'safe_error_code' => 'lease_expired'] + $manual],
            'single letter code' => [['finished_at' => self::T1, 'result' => 'failed', 'safe_error_code' => 'x']],
            'longest safe code' => [['finished_at' => self::T1, 'result' => 'failed', 'safe_error_code' => str_repeat('a', 64)]],
            'largest attempt number' => [['attempt_number' => 4294967295]],
            'other recipient' => [['finance_recipient_id' => '@other_recipient']],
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
        $this->assertSame($row['finished_at'] === null ? 1 : null, $stored['open_marker'] === null ? null : (int) $stored['open_marker']);
    }

    public static function invalidRows(): array
    {
        $closed = fn (string $result, ?string $code) => ['finished_at' => self::T1, 'result' => $result, 'safe_error_code' => $code];
        $failed = fn (?string $code) => $closed('failed', $code);

        return [
            'attempt number zero' => [['attempt_number' => 0], 4025],
            'unknown trigger' => [['trigger_kind' => 'scheduled'], 4025],
            'empty trigger' => [['trigger_kind' => ''], 4025],
            'trigger is case sensitive' => [['trigger_kind' => 'Automatic'], 4025],
            'padded trigger' => [['trigger_kind' => 'automatic '], 4025],
            'padded manual trigger with actor' => [['trigger_kind' => 'manual ', 'actor_user_id' => '@head'], 4025],
            'automatic attempt with actor' => [['actor_user_id' => '@head'], 4025],
            'manual attempt without actor' => [['trigger_kind' => 'manual'], 4025],
            'started before schedule' => [['started_at' => '2026-10-22 07:59:59.999999'], 4025],
            'finished before start' => [['finished_at' => '2026-10-22 07:59:59.999999', 'result' => 'delivered'], 4025],
            'result while open' => [['result' => 'delivered'], 4025],
            'uncertain result while open' => [['result' => 'unknown', 'safe_error_code' => 'smtp_outcome_unknown'], 4025],
            'finished without result' => [['finished_at' => self::T1], 4025],
            'unknown result' => [$closed('sent', null), 4025],
            'empty result' => [$closed('', null), 4025],
            'result is case sensitive' => [$closed('Delivered', null), 4025],
            'padded result' => [$closed('delivered ', null), 4025],
            'aggregate partial result' => [$closed('partial', null), 4025],
            'retry wait is not a result' => [$closed('retry_wait', 'smtp_rejected'), 4025],
            'delivered with error code' => [$closed('delivered', 'smtp_rejected'), 4025],
            'failed without code' => [$failed(null), 4025],
            'uncertain without code' => [$closed('unknown', null), 4025],
            'open attempt with code' => [['safe_error_code' => 'smtp_rejected'], 4025],
            'empty code' => [$failed(''), 4025],
            'uppercase code' => [$failed('SMTP_rejected'), 4025],
            'code with space' => [$failed('smtp rejected'), 4025],
            'code with hyphen' => [$failed('smtp-rejected'), 4025],
            'code with dot' => [$failed('smtp.rejected'), 4025],
            'code leading digit' => [$failed('550_rejected'), 4025],
            'code leading underscore' => [$failed('_smtp'), 4025],
            'code trailing underscore' => [$failed('smtp_'), 4025],
            'code double underscore' => [$failed('smtp__rejected'), 4025],
            'code padded' => [$failed('smtp_rejected '), 4025],
            'code trailing newline' => [$failed("smtp_rejected\n"), 4025],
            'code tab' => [$failed("smtp\trejected"), 4025],
            'code with raw address' => [$failed('finance@example.test'), 4025],
            'negative attempt number' => [['attempt_number' => -1], 1264],
            'overlong trigger' => [['trigger_kind' => str_repeat('a', 17)], 1406],
            'overlong result' => [$closed(str_repeat('a', 17), null), 1406],
            'overlong code' => [$failed(str_repeat('a', 65)), 1406],
            'impossible schedule date' => [['scheduled_at' => '2026-02-30 08:00:00'], 1292],
            'missing recipient' => [['finance_recipient_id' => '#finance_recipients'], 1452],
            'missing actor' => [['trigger_kind' => 'manual', 'actor_user_id' => '#users'], 1452],
            'null recipient' => [['finance_recipient_id' => null], 1048],
            'null attempt number' => [['attempt_number' => null], 1048],
            'null trigger' => [['trigger_kind' => null], 1048],
            'null schedule' => [['scheduled_at' => null], 1048],
            'null start' => [['started_at' => null], 1048],
        ];
    }

    #[DataProvider('invalidRows')]
    public function test_invalid_rows_are_rejected_with_exact_error(array $overrides, int $code): void
    {
        $before = $this->database->table(self::TABLE)->count();
        $this->assertRejected(fn () => $this->database->table(self::TABLE)->insert($this->row($overrides)), $code);
        $this->assertSame($before, $this->database->table(self::TABLE)->count());
    }

    public function test_one_open_attempt_per_recipient_with_closed_history_and_atomic_completion(): void
    {
        $attempts = fn () => $this->database->table(self::TABLE);
        $first = $this->insertId();
        $this->assertRejected(fn () => $this->insertId(['attempt_number' => 2, 'scheduled_at' => self::T1, 'started_at' => self::T1]), 1062);
        // Another recipient of the same notification has its own open attempt.
        $this->insertId(['finance_recipient_id' => '@other_recipient']);

        // Completion must carry its result, and failure its safe code, in the same write.
        $this->assertRejected(fn () => $attempts()->where('id', $first)->update(['finished_at' => self::T0]), 4025);
        $this->assertRejected(fn () => $attempts()->where('id', $first)->update(['finished_at' => self::T0, 'result' => 'failed']), 4025);
        $this->assertSame(1, $attempts()->where('id', $first)->update(['finished_at' => self::T0, 'result' => 'failed', 'safe_error_code' => 'smtp_rejected']));
        $this->assertRejected(fn () => $attempts()->where('id', $first)->update(['finished_at' => null]), 4025);

        $second = $this->insertId(['attempt_number' => 2, 'scheduled_at' => self::T1, 'started_at' => self::T1]);
        $this->assertRejected(fn () => $this->insertId(['attempt_number' => 1, 'scheduled_at' => self::T2, 'started_at' => self::T2, 'finished_at' => self::T2, 'result' => 'delivered']), 1062);
        $this->assertSame(1, $attempts()->where('id', $second)->update(['finished_at' => self::T1, 'result' => 'unknown', 'safe_error_code' => 'smtp_outcome_unknown']));
        $this->insertId(['attempt_number' => 3, 'trigger_kind' => 'manual', 'actor_user_id' => '@head', 'scheduled_at' => self::T2, 'started_at' => self::T2, 'finished_at' => self::T2, 'result' => 'delivered']);

        $this->assertSame([[1, 'failed', 'smtp_rejected', null], [2, 'unknown', 'smtp_outcome_unknown', null], [3, 'delivered', null, null]], $this->history('recipient'));
        $this->assertSame([[1, null, null, 1]], $this->history('other_recipient'));
    }

    public function test_attempt_parents_are_restricted(): void
    {
        $this->insertId(['trigger_kind' => 'manual', 'actor_user_id' => '@head']);

        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->ids['head'])->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->ids['head'])->update(['id' => $this->ids['head'] + 1000]), 1451);
        $this->assertRejected(fn () => $this->database->table('finance_recipients')->where('id', $this->ids['recipient'])->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('finance_recipients')->where('id', $this->ids['recipient'])->update(['id' => $this->ids['recipient'] + 1000]), 1451);

        $this->assertSame(1, $this->database->table(self::TABLE)->where('finance_recipient_id', $this->ids['recipient'])->delete());
        $this->assertSame(1, $this->database->table('finance_recipients')->where('id', $this->ids['recipient'])->delete());
    }

    public function test_schema_does_not_prove_actor_authority_or_immutable_history(): void
    {
        // Documented limit: the future sender and manual retry command must refuse these; the schema alone accepts them.
        $attempt = $this->insertId(['trigger_kind' => 'manual', 'actor_user_id' => '@user', 'finished_at' => self::T1, 'result' => 'failed', 'safe_error_code' => 'smtp_rejected']);
        $this->assertSame(1, $this->database->table(self::TABLE)->where('id', $attempt)->update(['result' => 'delivered', 'safe_error_code' => null]));
        $this->assertSame([[1, 'delivered', null, null]], $this->history('recipient'));
    }

    public function test_populated_reverse_migration_refuses_and_keeps_rows(): void
    {
        $this->insertId();
        $migration = require database_path('migrations/2026_10_22_000040_create_finance_delivery_attempts_table.php');
        try {
            $migration->down();
            $this->fail('Populated finance_delivery_attempts rollback must be refused.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated finance delivery attempts.', $error->getMessage());
        }
        $this->assertSame(1, $this->database->table(self::TABLE)->count());
        $this->assertSame(1, $this->database->transactionLevel());
    }

    public function test_uncommitted_open_attempt_blocks_only_its_recipient_until_commit_then_duplicates(): void
    {
        // A peer session cannot see transactional fixtures, so this scenario commits its own uniquely coded rows and removes them by id.
        $this->database->rollBack();
        $this->ids = [];
        config()->set('database.connections.mariadb_peer', config('database.connections.mariadb'));
        $peer = DB::connection('mariadb_peer');
        try {
            $this->createFixtures('FDELLOCK', 950011);
            $this->database->beginTransaction();
            $this->database->table(self::TABLE)->insert($this->row());

            $peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $peer->beginTransaction();
            $this->assertSame(0, $peer->table(self::TABLE)->where('finance_recipient_id', $this->ids['recipient'])->count());
            $this->assertRejected(fn () => $peer->table(self::TABLE)->insert($this->row(['attempt_number' => 2])), 1205);
            $this->assertTrue($peer->table(self::TABLE)->insert($this->row(['finance_recipient_id' => '@other_recipient'])));
            $peer->rollBack();

            $this->database->commit();
            $this->assertRejected(fn () => $peer->table(self::TABLE)->insert($this->row(['attempt_number' => 2])), 1062);
            $this->assertSame([[1, null, null, 1]], $this->history('recipient'));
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
        $this->assertSame(0, $this->database->table('finance_recipients')->whereIn('id', [$this->ids['recipient'], $this->ids['other_recipient']])->count());
    }
}
