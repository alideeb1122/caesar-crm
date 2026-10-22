<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Schema for V-REV1: entry correction rounds, change requests/proposals, structured review fields and the D-195 active-review guard. */
class VisaReviewSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private const CREATED = '2026-10-20 07:00:00.000000';

    private const T0 = '2026-10-20 08:00:00.000000';

    private const T1 = '2026-10-20 09:00:00.000000';

    private const T2 = '2026-10-20 10:00:00.000000';

    private const T3 = '2026-10-20 11:00:00.000000';

    private const TABLES = [
        'round' => 'visa_entry_correction_rounds', 'change' => 'visa_change_requests', 'proposal' => 'visa_change_proposals',
        'field' => 'visa_review_fields', 'guard' => 'visa_active_review_guards',
    ];

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Visa review schema requires isolated MariaDB CI.');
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
        $this->database->beginTransaction();
        $this->createFixtures('VREVIEW', 930001);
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
            'code' => $code, 'name_ar' => 'قسم اختبار', 'name_en' => 'Review department', 'status' => 'active', 'display_order' => 1,
        ] + $times);
        foreach (['user' => "CR-{$code}1", 'head' => "CR-{$code}2"] as $fixture => $accountCode) {
            $this->ids[$fixture] = $this->database->table('users')->insertGetId([
                'account_code' => $accountCode, 'display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'must_change_password' => 0,
                'current_department_id' => $this->ids['department'], 'current_role_id' => $roleId, 'status' => 'active',
            ] + $times);
        }
        $this->ids['country'] = $this->database->table('visa_countries')->insertGetId(['name_ar' => "دولة $code", 'name_en' => null, 'normalized_name' => "دولة $code", 'status' => 'active', 'display_order' => 1] + $times);
        $this->ids['type'] = $this->database->table('visa_types')->insertGetId(['country_id' => $this->ids['country'], 'name_ar' => 'نوع', 'name_en' => null, 'normalized_name' => 'نوع', 'status' => 'active', 'display_order' => 1] + $times);
        // request has approved versions 1 and 2; other_request only version 1, so version 2 must not bind across requests.
        foreach (['request' => 2, 'other_request' => 1] as $fixture => $versions) {
            $this->ids[$fixture] = $this->database->table('visa_requests')->insertGetId([
                'public_id' => 'VIS-'.$publicNumber++, 'creator_user_id' => $this->ids['user'], 'department_id' => $this->ids['department'], 'request_mode' => 'visa',
                'country_id' => $this->ids['country'], 'visa_type_id' => $this->ids['type'], 'country_name_ar_snapshot' => 'دولة', 'visa_type_name_ar_snapshot' => 'نوع',
                'requires_transport_route_snapshot' => 0, 'payment_status' => 'cash_customer', 'cash_location' => null, 'customer_type' => 'regular_customer', 'customer_name' => 'عميل',
                'submission_date' => '2026-10-20', 'status' => 'submitted', 'preparation_status' => 'preparing', 'currency_code' => 'USD',
                'sale_amount' => '1.000', 'cost_amount' => '0.000', 'initial_notes' => 'ملاحظة', 'current_version' => $versions,
            ] + $times);
            foreach (range(1, $versions) as $version) {
                $this->database->table('visa_request_versions')->insert([
                    'visa_request_id' => $this->ids[$fixture], 'version_number' => $version, 'approved_snapshot' => '{"request_mode":"visa"}',
                    'traveler_passports_snapshot' => '["N1234567"]', 'attachment_ids_snapshot' => '[]', 'source_kind' => 'create', 'source_id' => null,
                    'approved_by_user_id' => $this->ids['user'], 'approved_at' => self::CREATED, 'locked_at' => null,
                ]);
            }
        }
        $this->ids['round'] = $this->insertId('round', ['round_number' => 1, 'state' => 'awaiting_head', 'resubmitted_at' => self::T1]);
        $this->ids['other_round'] = $this->insertId('round', ['visa_request_id' => '@other_request', 'round_number' => 1]);
        $this->ids['change'] = $this->insertId('change');
        $this->ids['other_change'] = $this->insertId('change', ['visa_request_id' => '@other_request', 'base_version' => 1]);
        $this->ids['proposal'] = $this->insertId('proposal', ['proposal_number' => 1]);
    }

    /** Removes only the rows created by createFixtures() on committed (non-transactional) runs, in dependency order. */
    private function deleteCommittedFixtures(): void
    {
        $only = fn (string ...$keys) => array_values(array_filter(array_map(fn ($key) => $this->ids[$key] ?? null, $keys)));
        $requests = $only('request', 'other_request');
        $this->database->table('visa_active_review_guards')->whereIn('visa_request_id', $requests)->delete();
        $this->database->table('visa_change_proposals')->whereIn('change_request_id', $only('change', 'other_change'))->delete();
        $this->database->table('visa_change_requests')->whereIn('visa_request_id', $requests)->delete();
        $this->database->table('visa_entry_correction_rounds')->whereIn('visa_request_id', $requests)->delete();
        $this->database->table('visa_request_versions')->whereIn('visa_request_id', $requests)->delete();
        $this->database->table('visa_requests')->whereIn('id', $requests)->delete();
        $this->database->table('visa_types')->whereIn('id', $only('type'))->delete();
        $this->database->table('visa_countries')->whereIn('id', $only('country'))->delete();
        $this->database->table('users')->whereIn('id', $only('user', 'head'))->delete();
        $this->database->table('departments')->whereIn('id', $only('department'))->delete();
        $this->database->table('roles')->whereIn('id', $only('created_role'))->delete();
    }

    private function row(string $kind, array $overrides = []): array
    {
        $defaults = match ($kind) {
            'round' => [
                'visa_request_id' => '@request', 'round_number' => 2, 'state' => 'awaiting_employee', 'returned_by_user_id' => '@head',
                'return_reason' => 'الاسم لا يطابق الجواز', 'returned_at' => self::T0, 'resubmitted_at' => null, 'decided_by_user_id' => null,
                'decided_at' => null, 'decision_reason' => null, 'claimed_by_user_id' => null, 'claimed_at' => null, 'base_version' => 1,
            ],
            'change' => [
                'visa_request_id' => '@request', 'requested_by_user_id' => '@user', 'state' => 'awaiting_head', 'created_at' => self::T0,
                'submitted_at' => self::T1, 'decided_by_user_id' => null, 'decided_at' => null, 'decision_reason' => null,
                'claimed_by_user_id' => null, 'claimed_at' => null, 'base_version' => 2,
            ],
            'proposal' => [
                'change_request_id' => '@change', 'proposal_number' => 2, 'proposed_snapshot' => '{"customer_name":"عميل جديد"}',
                'traveler_passports_snapshot' => '["N1234567"]', 'attachment_ids_snapshot' => '[]', 'created_by_user_id' => '@user',
                'created_at' => self::T0, 'submitted_at' => self::T1, 'state' => 'pending', 'decided_by_user_id' => null, 'decided_at' => null, 'decision_reason' => null,
            ],
            'field' => [
                'entry_round_id' => '@round', 'proposal_id' => null, 'field_key' => 'phone', 'before_value' => '"0999000000"',
                'proposed_value' => '"0988000000"', 'is_flagged' => 1, 'reviewer_note' => null, 'display_order' => 1,
            ],
            'guard' => ['visa_request_id' => '@request', 'entry_round_id' => '@round', 'change_request_id' => null, 'created_by_user_id' => '@head', 'created_at' => self::T1],
        };

        return $this->resolve(array_replace($defaults, $overrides));
    }

    private function insertId(string $kind, array $overrides = []): int
    {
        return $this->database->table(self::TABLES[$kind])->insertGetId($this->row($kind, $overrides));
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

    public function test_storage_contract_matches_review_tables(): void
    {
        $id = ['bigint(20) unsigned', 'NO', null];
        $ref = ['bigint(20) unsigned', 'YES', null];
        $int = ['int(10) unsigned', 'NO', null];
        $state = ['varchar(24)', 'NO', 'ascii_bin'];
        $time = ['datetime(6)', 'NO', null];
        $optionalTime = ['datetime(6)', 'YES', null];
        $text = ['text', 'NO', 'utf8mb4_unicode_ci'];
        $optionalText = ['text', 'YES', 'utf8mb4_unicode_ci'];
        $json = ['longtext', 'NO', '*'];
        $optionalJson = ['longtext', 'YES', '*'];
        $decision = ['decided_by_user_id' => $ref, 'decided_at' => $optionalTime, 'decision_reason' => $optionalText];
        $claim = ['claimed_by_user_id' => $ref, 'claimed_at' => $optionalTime];
        $expected = [
            'visa_entry_correction_rounds' => [
                'id' => $id, 'visa_request_id' => $id, 'round_number' => $int, 'state' => $state, 'returned_by_user_id' => $id,
                'return_reason' => $text, 'returned_at' => $time, 'resubmitted_at' => $optionalTime, 'base_version' => $int,
            ] + $decision + $claim,
            'visa_change_requests' => [
                'id' => $id, 'visa_request_id' => $id, 'requested_by_user_id' => $id, 'state' => $state, 'created_at' => $time,
                'submitted_at' => $time, 'base_version' => $int,
            ] + $decision + $claim,
            'visa_change_proposals' => [
                'id' => $id, 'change_request_id' => $id, 'proposal_number' => $int, 'proposed_snapshot' => $json,
                'traveler_passports_snapshot' => $json, 'attachment_ids_snapshot' => $json, 'employee_note' => $optionalText, 'created_by_user_id' => $id,
                'created_at' => $time, 'submitted_at' => $time, 'state' => $state,
            ] + $decision,
            'visa_review_fields' => [
                'id' => $id, 'entry_round_id' => $ref, 'proposal_id' => $ref, 'field_key' => ['varchar(80)', 'NO', 'ascii_bin'],
                'before_value' => $optionalJson, 'proposed_value' => $optionalJson, 'is_flagged' => ['tinyint(3) unsigned', 'NO', null],
                'reviewer_note' => $optionalText, 'display_order' => ['smallint(5) unsigned', 'NO', null],
            ],
            'visa_active_review_guards' => [
                'visa_request_id' => $id, 'entry_round_id' => $ref, 'change_request_id' => $ref, 'created_by_user_id' => $id, 'created_at' => $time,
            ],
        ];
        foreach ($expected as $table => $columns) {
            $meta = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]);
            $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$meta->ENGINE, $meta->TABLE_COLLATION], $table);
            $actual = [];
            foreach ($this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]) as $column) {
                $collation = ($columns[$column->COLUMN_NAME][2] ?? null) === '*' ? '*' : $column->COLLATION_NAME;
                $actual[$column->COLUMN_NAME] = [$column->COLUMN_TYPE, $column->IS_NULLABLE, $collation];
                // Review history is written explicitly by future services; no column may silently default.
                $this->assertTrue($column->COLUMN_DEFAULT === null || $column->COLUMN_DEFAULT === 'NULL', "$table.$column->COLUMN_NAME");
            }
            ksort($actual);
            ksort($columns);
            $this->assertSame($columns, $actual, $table);
        }
    }

    public function test_indexes_foreign_keys_and_named_checks_match_contract(): void
    {
        // Explicit keys are asserted by name; InnoDB-generated foreign-key backing indexes are asserted by columns only.
        $expected = [
            'visa_entry_correction_rounds' => [[
                'PRIMARY:0' => ['id'], 'visa_entry_rounds_request_number_unique:0' => ['visa_request_id', 'round_number'],
                'visa_entry_rounds_request_id_unique:0' => ['visa_request_id', 'id'],
                'visa_entry_rounds_request_state_index:1' => ['visa_request_id', 'state', 'returned_at', 'id'],
            ], [['claimed_by_user_id'], ['decided_by_user_id'], ['returned_by_user_id'], ['visa_request_id', 'base_version']]],
            'visa_change_requests' => [[
                'PRIMARY:0' => ['id'], 'visa_change_requests_request_id_unique:0' => ['visa_request_id', 'id'],
                'visa_change_requests_request_state_index:1' => ['visa_request_id', 'state', 'submitted_at', 'id'],
            ], [['claimed_by_user_id'], ['decided_by_user_id'], ['requested_by_user_id'], ['visa_request_id', 'base_version']]],
            'visa_change_proposals' => [[
                'PRIMARY:0' => ['id'], 'visa_change_proposals_change_number_unique:0' => ['change_request_id', 'proposal_number'],
            ], [['created_by_user_id'], ['decided_by_user_id']]],
            'visa_review_fields' => [[
                'PRIMARY:0' => ['id'], 'visa_review_fields_round_key_unique:0' => ['entry_round_id', 'field_key'],
                'visa_review_fields_proposal_key_unique:0' => ['proposal_id', 'field_key'],
            ], []],
            'visa_active_review_guards' => [[
                'PRIMARY:0' => ['visa_request_id'],
            ], [['created_by_user_id'], ['visa_request_id', 'change_request_id'], ['visa_request_id', 'entry_round_id']]],
        ];
        foreach ($expected as $table => [$named, $generated]) {
            $indexes = [];
            foreach ($this->database->select("SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX", [$table]) as $index) {
                $indexes[$index->INDEX_NAME.':'.$index->NON_UNIQUE][] = $index->COLUMN_NAME;
            }
            $actualNamed = array_intersect_key($indexes, $named);
            ksort($actualNamed, SORT_STRING);
            ksort($named, SORT_STRING);
            $this->assertSame($named, $actualNamed, $table);
            $others = array_values(array_diff_key($indexes, $named));
            sort($others);
            $this->assertSame($generated, $others, $table);
        }

        $references = $this->database->select("SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, GROUP_CONCAT(k.COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS columns, k.REFERENCED_TABLE_NAME, GROUP_CONCAT(k.REFERENCED_COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS referenced, r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = 'crm_ci_test' AND k.TABLE_NAME IN ('visa_entry_correction_rounds', 'visa_change_requests', 'visa_change_proposals', 'visa_review_fields', 'visa_active_review_guards') AND k.REFERENCED_TABLE_NAME IS NOT NULL GROUP BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE, r.UPDATE_RULE ORDER BY BINARY k.TABLE_NAME, BINARY k.CONSTRAINT_NAME");
        $restrict = fn (string $table, string $name, string $columns, string $target, string $targetColumns = 'id') => [$table, $name, $columns, $target, $targetColumns, 'RESTRICT', 'RESTRICT'];
        $this->assertSame([
            $restrict('visa_active_review_guards', 'visa_review_guards_change_foreign', 'visa_request_id,change_request_id', 'visa_change_requests', 'visa_request_id,id'),
            $restrict('visa_active_review_guards', 'visa_review_guards_created_by_foreign', 'created_by_user_id', 'users'),
            $restrict('visa_active_review_guards', 'visa_review_guards_request_foreign', 'visa_request_id', 'visa_requests'),
            $restrict('visa_active_review_guards', 'visa_review_guards_round_foreign', 'visa_request_id,entry_round_id', 'visa_entry_correction_rounds', 'visa_request_id,id'),
            $restrict('visa_change_proposals', 'visa_change_proposals_change_foreign', 'change_request_id', 'visa_change_requests'),
            $restrict('visa_change_proposals', 'visa_change_proposals_created_by_foreign', 'created_by_user_id', 'users'),
            $restrict('visa_change_proposals', 'visa_change_proposals_decided_by_foreign', 'decided_by_user_id', 'users'),
            $restrict('visa_change_requests', 'visa_change_requests_claimed_by_foreign', 'claimed_by_user_id', 'users'),
            $restrict('visa_change_requests', 'visa_change_requests_decided_by_foreign', 'decided_by_user_id', 'users'),
            $restrict('visa_change_requests', 'visa_change_requests_request_foreign', 'visa_request_id', 'visa_requests'),
            $restrict('visa_change_requests', 'visa_change_requests_requested_by_foreign', 'requested_by_user_id', 'users'),
            $restrict('visa_change_requests', 'visa_change_requests_version_foreign', 'visa_request_id,base_version', 'visa_request_versions', 'visa_request_id,version_number'),
            $restrict('visa_entry_correction_rounds', 'visa_entry_rounds_claimed_by_foreign', 'claimed_by_user_id', 'users'),
            $restrict('visa_entry_correction_rounds', 'visa_entry_rounds_decided_by_foreign', 'decided_by_user_id', 'users'),
            $restrict('visa_entry_correction_rounds', 'visa_entry_rounds_request_foreign', 'visa_request_id', 'visa_requests'),
            $restrict('visa_entry_correction_rounds', 'visa_entry_rounds_returned_by_foreign', 'returned_by_user_id', 'users'),
            $restrict('visa_entry_correction_rounds', 'visa_entry_rounds_version_foreign', 'visa_request_id,base_version', 'visa_request_versions', 'visa_request_id,version_number'),
            $restrict('visa_review_fields', 'visa_review_fields_proposal_foreign', 'proposal_id', 'visa_change_proposals'),
            $restrict('visa_review_fields', 'visa_review_fields_round_foreign', 'entry_round_id', 'visa_entry_correction_rounds'),
        ], array_map(fn ($reference) => array_values((array) $reference), $references));

        $named = [];
        foreach ($this->database->select("SELECT TABLE_NAME, CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME IN ('visa_entry_correction_rounds', 'visa_change_requests', 'visa_change_proposals', 'visa_review_fields', 'visa_active_review_guards') AND CONSTRAINT_NAME LIKE 'chk\\_%' ORDER BY BINARY TABLE_NAME, BINARY CONSTRAINT_NAME") as $check) {
            $named[$check->TABLE_NAME][] = $check->CONSTRAINT_NAME;
        }
        $prefixed = fn (string $prefix, array $names) => array_map(fn ($name) => "chk_{$prefix}_$name", $names);
        $this->assertSame([
            'visa_active_review_guards' => $prefixed('visa_review_guards', ['reference']),
            'visa_change_proposals' => $prefixed('visa_change_proposals', ['attachments', 'employee_note', 'number', 'reason', 'snapshot', 'state', 'times', 'travelers']),
            'visa_change_requests' => $prefixed('visa_change_requests', ['claim', 'reason', 'state', 'times', 'version']),
            'visa_entry_correction_rounds' => $prefixed('visa_entry_rounds', ['claim', 'number', 'reason', 'return_reason', 'state', 'times']),
            'visa_review_fields' => $prefixed('visa_review_fields', ['flag', 'key', 'note', 'order', 'reference']),
        ], $named);
    }

    public static function validRows(): array
    {
        $decided = ['decided_by_user_id' => '@head', 'decided_at' => self::T2];
        $reason = ['decision_reason' => 'البيانات غير مكتملة'];
        $resubmitted = ['state' => 'awaiting_head', 'resubmitted_at' => self::T1];

        return [
            'round awaiting employee' => ['round', []],
            'round awaiting head' => ['round', $resubmitted],
            'round claimed by head' => ['round', $resubmitted + ['claimed_by_user_id' => '@head', 'claimed_at' => self::T2]],
            'round accepted without reason' => ['round', ['state' => 'accepted', 'resubmitted_at' => self::T1] + $decided],
            'round rejected with reason' => ['round', ['state' => 'rejected', 'resubmitted_at' => self::T1] + $decided + $reason],
            'round voided before resubmission' => ['round', ['state' => 'cancelled_by_void', 'decided_by_user_id' => '@head', 'decided_at' => self::T0] + $reason],
            'round on later base version' => ['round', ['base_version' => 2]],
            'change claimed' => ['change', ['claimed_by_user_id' => '@head', 'claimed_at' => self::T1]],
            'change approved without reason' => ['change', ['state' => 'approved'] + $decided],
            'change rejected stays recorded' => ['change', ['state' => 'rejected'] + $decided + $reason],
            'change voided' => ['change', ['state' => 'cancelled_by_void'] + $decided + $reason],
            'change on first base version' => ['change', ['base_version' => 1]],
            'proposal approved' => ['proposal', ['state' => 'approved'] + $decided],
            'proposal rejected' => ['proposal', ['state' => 'rejected'] + $decided + $reason],
            'proposal voided' => ['proposal', ['state' => 'cancelled_by_void'] + $decided + $reason],
            'proposal twenty travelers and attachments' => ['proposal', ['traveler_passports_snapshot' => json_encode(array_map(fn ($n) => "N$n", range(1, 20))), 'attachment_ids_snapshot' => '[5, 7]']],
            'round field flagged with note' => ['field', ['reviewer_note' => 'رقم غير صحيح']],
            'round field cash location' => ['field', ['field_key' => 'cash_location', 'before_value' => '"syria"', 'proposed_value' => '"erbil"']],
            'round field traveler passports' => ['field', ['field_key' => 'traveler_passports', 'before_value' => '["N1"]', 'proposed_value' => '["N1", "N2"]']],
            'round field flagged without proposal yet' => ['field', ['proposed_value' => null]],
            'proposal field changed not flagged' => ['field', ['entry_round_id' => null, 'proposal_id' => '@proposal', 'is_flagged' => 0]],
            'proposal field flagged' => ['field', ['entry_round_id' => null, 'proposal_id' => '@proposal', 'before_value' => null, 'proposed_value' => 'null']],
            'guard for change request' => ['guard', ['entry_round_id' => null, 'change_request_id' => '@change']],
            'guard for entry round' => ['guard', []],
        ];
    }

    #[DataProvider('validRows')]
    public function test_valid_review_rows_are_stored_exactly(string $kind, array $overrides): void
    {
        $row = $this->row($kind, $overrides);
        $table = $this->database->table(self::TABLES[$kind]);
        // The guard is keyed by its request; every other review table has a surrogate id.
        if ($kind === 'guard') {
            $this->assertTrue($table->insert($row));
            [$key, $value] = ['visa_request_id', $row['visa_request_id']];
        } else {
            [$key, $value] = ['id', $table->insertGetId($row)];
        }
        $stored = (array) $this->database->table(self::TABLES[$kind])->where($key, $value)->first();
        foreach ($row as $column => $value) {
            $this->assertSame($value, is_int($value) ? (int) $stored[$column] : $stored[$column], $column);
        }
    }

    public static function invalidRows(): array
    {
        $decided = ['decided_by_user_id' => '@head', 'decided_at' => self::T2];
        $reason = ['decision_reason' => 'سبب'];
        $resubmitted = ['state' => 'awaiting_head', 'resubmitted_at' => self::T1];
        $proposalField = ['entry_round_id' => null, 'proposal_id' => '@proposal'];

        return [
            'round unknown state' => ['round', ['state' => 'pending'], 4025],
            'round state is case sensitive' => ['round', ['state' => 'Awaiting_employee'], 4025],
            'round padded state' => ['round', ['state' => 'awaiting_employee '], 4025],
            'round change-only state' => ['round', ['state' => 'approved', 'resubmitted_at' => self::T1] + $decided, 4025],
            'round awaiting employee resubmitted' => ['round', ['resubmitted_at' => self::T1], 4025],
            'round awaiting employee decided' => ['round', $decided + $reason, 4025],
            'round awaiting head without resubmission' => ['round', ['state' => 'awaiting_head'], 4025],
            'round awaiting head decided' => ['round', $resubmitted + $decided, 4025],
            'round accepted without resubmission' => ['round', ['state' => 'accepted'] + $decided, 4025],
            'round accepted without actor' => ['round', ['state' => 'accepted', 'resubmitted_at' => self::T1, 'decided_at' => self::T2], 4025],
            'round rejected without reason' => ['round', ['state' => 'rejected', 'resubmitted_at' => self::T1] + $decided, 4025],
            'round voided without reason' => ['round', ['state' => 'cancelled_by_void'] + $decided, 4025],
            'round voided before return' => ['round', ['state' => 'cancelled_by_void', 'decided_by_user_id' => '@head', 'decided_at' => self::CREATED] + $reason, 4025],
            'round blank return reason' => ['round', ['return_reason' => '   '], 4025],
            'round whitespace-only return reason' => ['round', ['return_reason' => " \t\r\n "], 4025],
            'round empty return reason' => ['round', ['return_reason' => ''], 4025],
            'round blank decision reason' => ['round', ['state' => 'rejected', 'resubmitted_at' => self::T1, 'decision_reason' => '  '] + $decided, 4025],
            'round whitespace-only decision reason' => ['round', ['state' => 'rejected', 'resubmitted_at' => self::T1, 'decision_reason' => "\t\n"] + $decided, 4025],
            'round claim user without time' => ['round', $resubmitted + ['claimed_by_user_id' => '@head'], 4025],
            'round claim time without user' => ['round', $resubmitted + ['claimed_at' => self::T2], 4025],
            'round claim while awaiting employee' => ['round', ['claimed_by_user_id' => '@head', 'claimed_at' => self::T1], 4025],
            'round claim kept after acceptance' => ['round', ['state' => 'accepted', 'resubmitted_at' => self::T1, 'claimed_by_user_id' => '@head', 'claimed_at' => self::T1] + $decided, 4025],
            'round resubmitted before return' => ['round', ['state' => 'awaiting_head', 'resubmitted_at' => '2026-10-20 07:59:59.999999'], 4025],
            'round decided before resubmission' => ['round', ['state' => 'accepted', 'resubmitted_at' => self::T2, 'decided_by_user_id' => '@head', 'decided_at' => self::T1], 4025],
            'round claimed before resubmission' => ['round', ['state' => 'awaiting_head', 'resubmitted_at' => self::T2, 'claimed_by_user_id' => '@head', 'claimed_at' => self::T1], 4025],
            'round number zero' => ['round', ['round_number' => 0], 4025],
            'round base version zero' => ['round', ['base_version' => 0], 4025],
            'round duplicate number' => ['round', ['round_number' => 1], 1062],
            'round base version of other request' => ['round', ['visa_request_id' => '@other_request', 'base_version' => 2], 1452],
            'round missing base version' => ['round', ['base_version' => 3], 1452],
            'round missing request' => ['round', ['visa_request_id' => '#visa_requests'], 1452],
            'round missing returned user' => ['round', ['returned_by_user_id' => '#users'], 1452],
            'round missing decider' => ['round', ['state' => 'accepted', 'resubmitted_at' => self::T1, 'decided_by_user_id' => '#users', 'decided_at' => self::T2], 1452],
            'round missing claimer' => ['round', $resubmitted + ['claimed_by_user_id' => '#users', 'claimed_at' => self::T2], 1452],
            'round negative number' => ['round', ['round_number' => -1], 1264],
            'round non-numeric version' => ['round', ['base_version' => 'two'], 1366],
            'round impossible date' => ['round', ['returned_at' => '2026-02-30 08:00:00'], 1292],
            'round null return reason' => ['round', ['return_reason' => null], 1048],

            'change entry-round state' => ['change', ['state' => 'awaiting_employee'], 4025],
            'change state is case sensitive' => ['change', ['state' => 'Awaiting_head'], 4025],
            'change padded state' => ['change', ['state' => 'awaiting_head '], 4025],
            'change pending is proposal-only' => ['change', ['state' => 'pending'], 4025],
            'change awaiting head decided' => ['change', $decided, 4025],
            'change awaiting head with reason' => ['change', $reason, 4025],
            'change approved without time' => ['change', ['state' => 'approved', 'decided_by_user_id' => '@head'], 4025],
            'change rejected without reason' => ['change', ['state' => 'rejected'] + $decided, 4025],
            'change voided without reason' => ['change', ['state' => 'cancelled_by_void'] + $decided, 4025],
            'change blank reason' => ['change', ['state' => 'rejected', 'decision_reason' => ' '] + $decided, 4025],
            'change whitespace-only reason' => ['change', ['state' => 'rejected', 'decision_reason' => "\t\r\n"] + $decided, 4025],
            'change claim while rejected' => ['change', ['state' => 'rejected', 'claimed_by_user_id' => '@head', 'claimed_at' => self::T2] + $decided + $reason, 4025],
            'change claim user without time' => ['change', ['claimed_by_user_id' => '@head'], 4025],
            'change claimed before submission' => ['change', ['claimed_by_user_id' => '@head', 'claimed_at' => self::T0], 4025],
            'change submitted before creation' => ['change', ['created_at' => self::T2], 4025],
            'change decided before submission' => ['change', ['state' => 'approved', 'decided_by_user_id' => '@head', 'decided_at' => self::T0], 4025],
            'change base version zero' => ['change', ['base_version' => 0], 4025],
            'change base version of other request' => ['change', ['visa_request_id' => '@other_request', 'base_version' => 2], 1452],
            'change missing requester' => ['change', ['requested_by_user_id' => '#users'], 1452],
            'change null submission time' => ['change', ['submitted_at' => null], 1048],

            'proposal unknown state' => ['proposal', ['state' => 'awaiting_head'], 4025],
            'proposal state is case sensitive' => ['proposal', ['state' => 'Pending'], 4025],
            'proposal padded state' => ['proposal', ['state' => 'pending '], 4025],
            'proposal pending decided' => ['proposal', $decided, 4025],
            'proposal approved without actor' => ['proposal', ['state' => 'approved', 'decided_at' => self::T2], 4025],
            'proposal rejected without reason' => ['proposal', ['state' => 'rejected'] + $decided, 4025],
            'proposal voided without reason' => ['proposal', ['state' => 'cancelled_by_void'] + $decided, 4025],
            'proposal blank reason' => ['proposal', ['state' => 'rejected', 'decision_reason' => ' '] + $decided, 4025],
            'proposal whitespace-only reason' => ['proposal', ['state' => 'rejected', 'decision_reason' => "\n\t"] + $decided, 4025],
            'proposal submitted before creation' => ['proposal', ['created_at' => self::T2], 4025],
            'proposal decided before submission' => ['proposal', ['state' => 'approved', 'decided_by_user_id' => '@head', 'decided_at' => self::T0], 4025],
            'proposal number zero' => ['proposal', ['proposal_number' => 0], 4025],
            'proposal snapshot not object' => ['proposal', ['proposed_snapshot' => '["customer_name"]'], 4025],
            'proposal snapshot invalid json' => ['proposal', ['proposed_snapshot' => '{"customer_name":'], 4025],
            'proposal no travelers' => ['proposal', ['traveler_passports_snapshot' => '[]'], 4025],
            'proposal travelers object' => ['proposal', ['traveler_passports_snapshot' => '{"0":"N1"}'], 4025],
            'proposal twenty-one travelers' => ['proposal', ['traveler_passports_snapshot' => json_encode(array_map(fn ($n) => "N$n", range(1, 21)))], 4025],
            'proposal attachments object' => ['proposal', ['attachment_ids_snapshot' => '{}'], 4025],
            'proposal attachments invalid json' => ['proposal', ['attachment_ids_snapshot' => '[1,'], 4025],
            'proposal duplicate number' => ['proposal', ['proposal_number' => 1], 1062],
            'proposal missing change' => ['proposal', ['change_request_id' => '#visa_change_requests'], 1452],
            'proposal missing creator' => ['proposal', ['created_by_user_id' => '#users'], 1452],
            'proposal null snapshot' => ['proposal', ['proposed_snapshot' => null], 1048],

            'field both references' => ['field', ['proposal_id' => '@proposal'], 4025],
            'field no reference' => ['field', ['entry_round_id' => null], 4025],
            'round field must be flagged' => ['field', ['is_flagged' => 0], 4025],
            'field flag outside boolean' => ['field', $proposalField + ['is_flagged' => 2], 4025],
            'field profit amount is never editable' => ['field', ['field_key' => 'profit_amount'], 4025],
            'proposal field profit amount' => ['field', $proposalField + ['field_key' => 'profit_amount', 'is_flagged' => 0], 4025],
            'field uppercase key' => ['field', ['field_key' => 'Phone'], 4025],
            'field dashed key' => ['field', ['field_key' => 'customer-name'], 4025],
            'field digit-leading key' => ['field', ['field_key' => '1phone'], 4025],
            'field trailing newline key' => ['field', ['field_key' => "phone\n"], 4025],
            'field blank note' => ['field', ['reviewer_note' => '   '], 4025],
            'field whitespace-only note' => ['field', ['reviewer_note' => "\t\r\n"], 4025],
            'field display order zero' => ['field', ['display_order' => 0], 4025],
            'field invalid before json' => ['field', ['before_value' => '{bad'], 4025],
            'field invalid proposed json' => ['field', ['proposed_value' => 'unquoted text'], 4025],
            'field missing round' => ['field', ['entry_round_id' => '#visa_entry_correction_rounds'], 1452],
            'field missing proposal' => ['field', ['proposal_id' => '#visa_change_proposals'] + $proposalField, 1452],
            'field negative flag' => ['field', ['is_flagged' => -1], 1264],
            'field display order overflow' => ['field', ['display_order' => 70000], 1264],
            'field null key' => ['field', ['field_key' => null], 1048],

            'guard both references' => ['guard', ['change_request_id' => '@change'], 4025],
            'guard no reference' => ['guard', ['entry_round_id' => null], 4025],
            'guard round of other request' => ['guard', ['visa_request_id' => '@other_request'], 1452],
            'guard change of other request' => ['guard', ['visa_request_id' => '@other_request', 'entry_round_id' => null, 'change_request_id' => '@change'], 1452],
            'guard own request foreign change' => ['guard', ['entry_round_id' => null, 'change_request_id' => '@other_change'], 1452],
            'guard missing round' => ['guard', ['entry_round_id' => '#visa_entry_correction_rounds'], 1452],
            'guard missing creator' => ['guard', ['created_by_user_id' => '#users'], 1452],
            'guard missing request' => ['guard', ['visa_request_id' => '#visa_requests', 'entry_round_id' => null, 'change_request_id' => '@change'], 1452],
            'guard null time' => ['guard', ['created_at' => null], 1048],
        ];
    }

    #[DataProvider('invalidRows')]
    public function test_invalid_review_rows_are_rejected_with_exact_error(string $kind, array $overrides, int $code): void
    {
        $table = self::TABLES[$kind];
        $before = $this->database->table($table)->count();
        $this->assertRejected(fn () => $this->database->table($table)->insert($this->row($kind, $overrides)), $code);
        $this->assertSame($before, $this->database->table($table)->count());
    }

    public function test_one_active_guard_per_request_while_other_requests_progress(): void
    {
        $this->database->table('visa_active_review_guards')->insert($this->row('guard'));
        $this->assertRejected(fn () => $this->database->table('visa_active_review_guards')->insert($this->row('guard', ['entry_round_id' => null, 'change_request_id' => '@change'])), 1062);
        $this->assertTrue($this->database->table('visa_active_review_guards')->insert($this->row('guard', ['visa_request_id' => '@other_request', 'entry_round_id' => '@other_round'])));
        $this->assertSame(
            [[$this->ids['request'], $this->ids['round'], null], [$this->ids['other_request'], $this->ids['other_round'], null]],
            $this->database->table('visa_active_review_guards')->whereIn('visa_request_id', [$this->ids['request'], $this->ids['other_request']])
                ->orderBy('visa_request_id')->get()->map(fn ($guard) => [$guard->visa_request_id, $guard->entry_round_id, $guard->change_request_id])->all(),
        );
        // Rebinding the guard to another request's review is refused, not just its initial insert.
        $this->assertRejected(fn () => $this->database->table('visa_active_review_guards')->where('visa_request_id', $this->ids['request'])
            ->update(['entry_round_id' => null, 'change_request_id' => $this->ids['other_change']]), 1452);
    }

    public function test_removing_guard_keeps_review_history_and_history_is_restricted(): void
    {
        $this->database->table('visa_review_fields')->insert($this->row('field', ['reviewer_note' => 'خطأ']));
        $this->database->table('visa_review_fields')->insert($this->row('field', ['entry_round_id' => null, 'proposal_id' => '@proposal']));
        $this->database->table('visa_active_review_guards')->insert($this->row('guard'));

        $restricted = [
            ['visa_entry_correction_rounds', $this->ids['round']], ['visa_change_requests', $this->ids['change']],
            ['visa_change_proposals', $this->ids['proposal']], ['visa_requests', $this->ids['request']], ['users', $this->ids['head']], ['users', $this->ids['user']],
        ];
        foreach ($restricted as [$table, $id]) {
            $this->assertRejected(fn () => $this->database->table($table)->where('id', $id)->delete(), 1451);
        }
        $this->assertRejected(fn () => $this->database->table('visa_request_versions')->where(['visa_request_id' => $this->ids['request'], 'version_number' => 2])->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('visa_entry_correction_rounds')->where('id', $this->ids['round'])->update(['id' => $this->ids['round'] + 1000]), 1451);

        $this->assertSame(1, $this->database->table('visa_active_review_guards')->where('visa_request_id', $this->ids['request'])->delete());
        $this->assertSame(['awaiting_head', 'الاسم لا يطابق الجواز'], array_values((array) $this->database->table('visa_entry_correction_rounds')->where('id', $this->ids['round'])->first(['state', 'return_reason'])));
        $this->assertSame('خطأ', $this->database->table('visa_review_fields')->where('entry_round_id', $this->ids['round'])->value('reviewer_note'));
        // Fields still pin the round after its guard is gone.
        $this->assertRejected(fn () => $this->database->table('visa_entry_correction_rounds')->where('id', $this->ids['round'])->delete(), 1451);
        $this->assertTrue($this->database->table('visa_active_review_guards')->insert($this->row('guard', ['entry_round_id' => null, 'change_request_id' => '@change'])));
    }

    public function test_review_field_keys_are_unique_per_round_and_proposal_only(): void
    {
        $this->database->table('visa_review_fields')->insert($this->row('field'));
        $this->assertRejected(fn () => $this->database->table('visa_review_fields')->insert($this->row('field', ['display_order' => 2])), 1062);
        $this->database->table('visa_review_fields')->insert($this->row('field', ['entry_round_id' => '@other_round']));
        $proposalField = $this->row('field', ['entry_round_id' => null, 'proposal_id' => '@proposal', 'is_flagged' => 0]);
        $this->database->table('visa_review_fields')->insert($proposalField);
        $this->assertRejected(fn () => $this->database->table('visa_review_fields')->insert(['is_flagged' => 1] + $proposalField), 1062);
        $this->assertSame(3, $this->database->table('visa_review_fields')->where('field_key', 'phone')
            ->where(fn ($query) => $query->whereIn('entry_round_id', [$this->ids['round'], $this->ids['other_round']])->orWhere('proposal_id', $this->ids['proposal']))->count());
    }

    public function test_rejected_proposal_decision_survives_next_proposal_and_parent_resubmission(): void
    {
        $changes = fn () => $this->database->table('visa_change_requests')->where('id', $this->ids['change']);
        $proposals = fn () => $this->database->table('visa_change_proposals')->where('change_request_id', $this->ids['change']);
        $changes()->update(['claimed_by_user_id' => $this->ids['head'], 'claimed_at' => self::T1]);
        $rejection = ['state' => 'rejected', 'decided_by_user_id' => $this->ids['head'], 'decided_at' => self::T2, 'decision_reason' => 'المستند ناقص'];
        $proposals()->where('proposal_number', 1)->update($rejection);
        // A rejected change is still active but cannot keep a claim.
        $this->assertRejected(fn () => $changes()->update($rejection), 4025);
        $changes()->update($rejection + ['claimed_by_user_id' => null, 'claimed_at' => null]);

        $this->insertId('proposal', ['proposal_number' => 2, 'created_at' => self::T3, 'submitted_at' => self::T3, 'proposed_snapshot' => '{"customer_name":"عميل مصحح"}']);
        $changes()->update(['state' => 'awaiting_head', 'decided_by_user_id' => null, 'decided_at' => null, 'decision_reason' => null]);
        $this->assertRejected(fn () => $proposals()->where('proposal_number', 1)->update(['state' => 'pending']), 4025);
        $approval = ['state' => 'approved', 'decided_by_user_id' => $this->ids['head'], 'decided_at' => self::T3, 'decision_reason' => null];
        $proposals()->where('proposal_number', 2)->update($approval);
        $changes()->update($approval);

        $this->assertSame([
            [1, 'rejected', $this->ids['head'], self::T2, 'المستند ناقص'],
            [2, 'approved', $this->ids['head'], self::T3, null],
        ], $proposals()->orderBy('proposal_number')->get()->map(fn ($proposal) => [
            (int) $proposal->proposal_number, $proposal->state, (int) $proposal->decided_by_user_id, $proposal->decided_at, $proposal->decision_reason,
        ])->all());
        $this->assertSame('approved', $changes()->value('state'));

        // An entry round rejection closes that round; the next round keeps it intact.
        $this->database->table('visa_entry_correction_rounds')->where('id', $this->ids['round'])->update($rejection);
        $next = $this->insertId('round', ['returned_at' => self::T3, 'return_reason' => 'جولة جديدة']);
        $this->assertSame(['rejected', 'المستند ناقص'], array_values((array) $this->database->table('visa_entry_correction_rounds')->where('id', $this->ids['round'])->first(['state', 'decision_reason'])));
        $this->assertSame([1, 2], $this->database->table('visa_entry_correction_rounds')->where('visa_request_id', $this->ids['request'])->orderBy('round_number')->pluck('round_number')->map(fn ($n) => (int) $n)->all());
        $this->assertNotSame($this->ids['round'], $next);
    }

    public function test_populated_reverse_migrations_refuse_and_keep_history(): void
    {
        $this->database->table('visa_review_fields')->insert($this->row('field'));
        $this->database->table('visa_active_review_guards')->insert($this->row('guard'));
        $migrations = [
            '2026_10_20_000034_create_visa_active_review_guards_table.php' => ['visa_active_review_guards', 'Refusing rollback of populated visa active review guards.'],
            '2026_10_20_000033_create_visa_review_fields_table.php' => ['visa_review_fields', 'Refusing rollback of populated visa review fields.'],
            '2026_10_20_000032_create_visa_change_proposals_table.php' => ['visa_change_proposals', 'Refusing rollback of populated visa change proposals.'],
            '2026_10_20_000031_create_visa_change_requests_table.php' => ['visa_change_requests', 'Refusing rollback of populated visa change requests.'],
            '2026_10_20_000030_create_visa_entry_correction_rounds_table.php' => ['visa_entry_correction_rounds', 'Refusing rollback of populated visa entry correction rounds.'],
        ];
        foreach ($migrations as $file => [$table, $message]) {
            $count = $this->database->table($table)->count();
            $this->assertGreaterThan(0, $count, $table);
            $migration = require database_path("migrations/$file");
            try {
                $migration->down();
                $this->fail("Populated $table rollback must be refused.");
            } catch (RuntimeException $error) {
                $this->assertSame($message, $error->getMessage());
            }
            $this->assertSame($count, $this->database->table($table)->count(), $table);
        }
        $this->assertSame(1, $this->database->transactionLevel());
    }

    public function test_uncommitted_guard_blocks_only_its_request_until_commit_then_duplicates(): void
    {
        // A peer session cannot see transactional fixtures, so this scenario commits its own uniquely coded rows and removes them by id.
        $this->database->rollBack();
        $this->ids = [];
        config()->set('database.connections.mariadb_peer', config('database.connections.mariadb'));
        $peer = DB::connection('mariadb_peer');
        $guards = 'visa_active_review_guards';
        try {
            $this->createFixtures('VREVLOCK', 930011);
            $this->database->beginTransaction();
            $this->database->table($guards)->insert($this->row('guard'));

            $peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $peer->beginTransaction();
            $this->assertSame(0, $peer->table($guards)->where('visa_request_id', $this->ids['request'])->count());
            $this->assertRejected(fn () => $peer->table($guards)->insert($this->row('guard', ['entry_round_id' => null, 'change_request_id' => '@change'])), 1205);
            $this->assertTrue($peer->table($guards)->insert($this->row('guard', ['visa_request_id' => '@other_request', 'entry_round_id' => '@other_round'])));
            $peer->rollBack();

            $this->database->commit();
            $this->assertRejected(fn () => $peer->table($guards)->insert($this->row('guard', ['entry_round_id' => null, 'change_request_id' => '@change'])), 1062);
            $this->assertSame([$this->ids['round']], $peer->table($guards)->whereIn('visa_request_id', [$this->ids['request'], $this->ids['other_request']])
                ->pluck('entry_round_id')->map(fn ($id) => (int) $id)->all());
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
        $this->assertSame(0, $this->database->table('visa_requests')->whereIn('id', [$this->ids['request'], $this->ids['other_request']])->count());
    }
}
