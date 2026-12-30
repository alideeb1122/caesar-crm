<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * Migration 96 only (FIN-V5-29): rows written directly prove the workbook, choice and copy invariants below the service; an
 * empty schema round-trips and any stored workbook refuses rollback before any DDL.
 */
class FinanceWorkspaceSchemaTest extends StaffSetupTestCase
{
    private const NOW = '2026-12-29 10:00:00.000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->activeStaff('department_head');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            if (! Schema::connection('mariadb')->hasTable('finance_workbooks')) {
                $this->migration()->up();
            }
            foreach (['finance_workbook_report_copies', 'finance_workbook_report_picks', 'department_daily_reports', 'finance_workbooks'] as $table) {
                $this->database->table($table)->delete();
            }
        }
        parent::tearDown();
    }

    public function test_a_workbook_row_holds_only_valid_values(): void
    {
        $this->workbook([]);
        $this->rejected(1062, fn () => $this->workbook(['storage_key' => str_repeat('a', 32)]));
        foreach ([['title' => '  '], ['source_format' => 'exe'], ['revision' => 0], ['storage_key' => str_repeat('G', 32)], ['sha256' => 'x'], ['size_bytes' => 0],
            ['sheet_count' => 0], ['sheet_count' => 65], ['active_sheet' => '../x'], ['import_notes_json' => '{bad'], ['macro_removed' => 2], ['updated_at' => '2026-12-28 10:00:00']] as $bad) {
            $this->rejected(4025, fn () => $this->workbook($bad + ['storage_key' => bin2hex(random_bytes(16))]));
        }
    }

    public function test_choices_and_copies_belong_to_one_report_and_keep_their_workbook(): void
    {
        $workbook = $this->workbook([]);
        $report = (int) $this->database->table('department_daily_reports')->insertGetId(['department_id' => $this->staff['department'], 'report_date' => '2026-12-29',
            'status' => 'draft', 'title' => 'x', 'lock_version' => 1, 'created_by_user_id' => $this->staff['id'], 'updated_by_user_id' => $this->staff['id'],
            'delivery_attempts' => 0, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        $pick = ['department_report_id' => $report, 'workbook_id' => $workbook, 'picked_by_user_id' => $this->staff['id'], 'created_at' => self::NOW];
        $this->database->table('finance_workbook_report_picks')->insert($pick);
        $this->rejected(1062, fn () => $this->database->table('finance_workbook_report_picks')->insert($pick));
        $copy = ['department_report_id' => $report, 'workbook_id' => $workbook, 'workbook_revision' => 1, 'workbook_saved_at' => self::NOW, 'title' => 'Cash',
            'storage_key' => str_repeat('b', 32), 'size_bytes' => 10, 'sha256' => str_repeat('c', 64), 'sheet_count' => 1, 'created_at' => self::NOW];
        $this->rejected(4025, fn () => $this->database->table('finance_workbook_report_copies')->insert(['workbook_revision' => 0] + $copy));
        $this->database->table('finance_workbook_report_copies')->insert($copy);
        $this->rejected(1062, fn () => $this->database->table('finance_workbook_report_copies')->insert(['storage_key' => str_repeat('d', 32)] + $copy));
        $this->rejected(1451, fn () => $this->database->table('finance_workbooks')->where('id', $workbook)->delete());
        $this->rejected(1451, fn () => $this->database->table('department_daily_reports')->where('id', $report)->delete());
    }

    public function test_an_empty_schema_round_trips_and_history_refuses_rollback_before_any_ddl(): void
    {
        $this->migration()->down();
        foreach (['finance_workbooks', 'finance_workbook_report_picks', 'finance_workbook_report_copies'] as $table) {
            $this->assertFalse(Schema::connection('mariadb')->hasTable($table), $table);
        }
        $this->migration()->up();
        $this->workbook([]);
        try {
            $this->migration()->down();
            $this->fail('Rollback must preserve stored workbooks.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of Finance workbooks with stored workbooks or report copies.', $error->getMessage());
        }
        $this->assertTrue(Schema::connection('mariadb')->hasTable('finance_workbook_report_copies'));
    }

    private function workbook(array $changes): int
    {
        return (int) $this->database->table('finance_workbooks')->insertGetId($changes + ['department_id' => $this->staff['department'], 'owner_user_id' => $this->staff['id'],
            'title' => 'Cash', 'source_format' => 'blank', 'revision' => 1, 'storage_key' => str_repeat('a', 32), 'size_bytes' => 10, 'sha256' => str_repeat('c', 64),
            'sheet_count' => 1, 'active_sheet' => null, 'import_notes_json' => null, 'macro_removed' => 0, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
    }

    private function rejected(int $code, callable $write): void
    {
        try {
            $write();
            $this->fail('The workbook invariant must also hold below the service.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1]);
        }
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_29_000096_create_finance_workbook_tables.php');
    }
}
