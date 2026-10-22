<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Migration 39: the optional employee note stored on each change proposal (V-CHG2). */
class VisaChangeNoteSchemaTest extends TestCase
{
    private const T0 = '2026-10-22 08:00:00.000000';

    private ConnectionInterface $database;

    private int $change;

    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Visa change note schema requires isolated MariaDB CI.');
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

        $times = ['created_at' => self::T0, 'updated_at' => self::T0];
        $role = $this->database->table('roles')->where('key', 'employee')->value('id')
            ?? $this->database->table('roles')->insertGetId(['key' => 'employee', 'name_ar' => 'موظف', 'name_en' => 'Employee', 'is_system' => 1] + $times);
        $department = $this->database->table('departments')->insertGetId(['code' => 'VNOTE', 'name_ar' => 'قسم', 'name_en' => 'Department', 'status' => 'active', 'display_order' => 1] + $times);
        $this->user = $this->database->table('users')->insertGetId([
            'account_code' => 'CR-VNOTE1', 'display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'must_change_password' => 0,
            'current_department_id' => $department, 'current_role_id' => $role, 'status' => 'active',
        ] + $times);
        $request = $this->database->table('visa_requests')->insertGetId([
            'public_id' => 'VIS-939001', 'creator_user_id' => $this->user, 'department_id' => $department, 'request_mode' => 'other',
            'requires_transport_route_snapshot' => 0, 'payment_status' => 'on_account', 'cash_location' => null, 'customer_type' => 'regular_customer',
            'customer_name' => 'عميل', 'submission_date' => '2026-10-22', 'status' => 'submitted', 'preparation_status' => 'preparing', 'currency_code' => 'USD',
            'sale_amount' => '1.000', 'cost_amount' => '0.000', 'initial_notes' => 'ملاحظة', 'current_version' => 1,
        ] + $times);
        $this->database->table('visa_request_versions')->insert([
            'visa_request_id' => $request, 'version_number' => 1, 'approved_snapshot' => '{"request_mode":"other"}', 'traveler_passports_snapshot' => '["N1234567"]',
            'attachment_ids_snapshot' => '[]', 'source_kind' => 'employee_create', 'source_id' => null, 'approved_by_user_id' => $this->user,
            'approved_at' => self::T0, 'locked_at' => null,
        ]);
        $this->change = $this->database->table('visa_change_requests')->insertGetId([
            'visa_request_id' => $request, 'requested_by_user_id' => $this->user, 'state' => 'awaiting_head', 'created_at' => self::T0,
            'submitted_at' => self::T0, 'base_version' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->transactionLevel() > 0) {
            $this->database->rollBack();
        }
        parent::tearDown();
    }

    private function proposal(?string $note, int $number = 1): int
    {
        return $this->database->table('visa_change_proposals')->insertGetId([
            'change_request_id' => $this->change, 'proposal_number' => $number, 'proposed_snapshot' => '{"status":"issued"}',
            'traveler_passports_snapshot' => '["N1234567"]', 'attachment_ids_snapshot' => '[1]', 'employee_note' => $note,
            'created_by_user_id' => $this->user, 'created_at' => self::T0, 'submitted_at' => self::T0, 'state' => 'pending',
        ]);
    }

    public function test_column_and_check_match_the_contract(): void
    {
        $column = $this->database->selectOne("SELECT COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'visa_change_proposals' AND COLUMN_NAME = 'employee_note'");
        $this->assertSame(['text', 'YES', 'utf8mb4_unicode_ci'], [$column->COLUMN_TYPE, $column->IS_NULLABLE, $column->COLLATION_NAME]);
        $this->assertTrue($column->COLUMN_DEFAULT === null || $column->COLUMN_DEFAULT === 'NULL');
        $this->assertSame(1, (int) $this->database->selectOne("SELECT COUNT(*) AS n FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'visa_change_proposals' AND CONSTRAINT_NAME = 'chk_visa_change_proposals_employee_note'")->n);
    }

    public static function acceptedNotes(): array
    {
        return [
            'no note' => [null],
            'one line' => ['يرجى اعتماد الحالة الجديدة'],
            'several lines' => ["سطر أول\nسطر ثانٍ"],
            'text limit' => [str_repeat('a', 65535)],
        ];
    }

    #[DataProvider('acceptedNotes')]
    public function test_null_and_visible_text_up_to_the_text_limit_are_stored_unchanged(?string $note): void
    {
        $id = $this->proposal($note);
        $this->assertSame($note, $this->database->table('visa_change_proposals')->where('id', $id)->value('employee_note'));
    }

    public static function refusedNotes(): array
    {
        return [
            'empty' => ['', 4025],
            'spaces only' => ['   ', 4025],
            'line breaks only' => ["\n\n", 4025],
            'tab' => ["ملاحظة\tمع جدولة", 4025],
            'carriage return' => ["سطر\r\nسطر", 4025],
            'nul byte' => ["ملاحظة\0", 4025],
            'over the text limit' => [str_repeat('a', 65536), 1406],
        ];
    }

    #[DataProvider('refusedNotes')]
    public function test_blank_control_and_oversized_notes_are_refused(string $note, int $code): void
    {
        try {
            $this->proposal($note);
            $this->fail('Invalid note was accepted.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) ($error->errorInfo[1] ?? 0), $error->getMessage());
        }
        $this->assertSame(0, $this->database->table('visa_change_proposals')->where('change_request_id', $this->change)->count());
    }

    public function test_populated_reverse_migration_refuses_and_keeps_the_notes(): void
    {
        $this->proposal('ملاحظة محفوظة');
        $migration = require database_path('migrations/2026_10_22_000039_add_employee_note_to_visa_change_proposals.php');
        try {
            $migration->down();
            $this->fail('Populated proposal history rollback must be refused.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of employee notes on populated visa change proposals.', $error->getMessage());
        }
        $this->assertSame(['ملاحظة محفوظة'], $this->database->table('visa_change_proposals')->where('change_request_id', $this->change)->pluck('employee_note')->all());
        $this->assertSame(1, $this->database->transactionLevel());
    }
}
