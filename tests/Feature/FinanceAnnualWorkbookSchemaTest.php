<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * FIN-ANNUAL-WORKBOOK migration 087 on real MariaDB: an annual template's cutover lies in its own year and an approved one
 * carries its mapping; one workbook per year and per file; one opened row per business date; a submission is all of version,
 * submitter, time and figures or none of them, never before the day was opened; one frozen figure row per day, version and
 * reader contract with a consistent outcome; and a populated rollback is refused.
 */
class FinanceAnnualWorkbookSchemaTest extends StaffSetupTestCase
{
    private const AT = '2027-03-05 08:00:00.000000';

    private const TABLES = ['finance_annual_day_metrics', 'finance_annual_days', 'finance_annual_workbooks', 'finance_annual_templates',
        'department_file_versions', 'department_files', 'department_file_folders'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->activeStaff('department_head');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->statement('SET FOREIGN_KEY_CHECKS = 0');
            foreach (self::TABLES as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->statement('SET FOREIGN_KEY_CHECKS = 1');
        }
        parent::tearDown();
    }

    private function refused(callable $write, int $code): void
    {
        try {
            $write();
            $this->fail('The write must be refused.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) ($error->errorInfo[1] ?? 0), $error->getMessage());
        }
    }

    private function template(array $overrides = []): int
    {
        return (int) $this->database->table('finance_annual_templates')->insertGetId($overrides + [
            'business_year' => 2027, 'effective_from' => '2027-01-01', 'storage_key' => bin2hex(random_bytes(32)), 'original_name' => 'annual.xlsx',
            'size_bytes' => 100, 'sha256' => str_repeat('a', 64), 'day_sheet' => 'الملخص اليومي', 'day_row' => 5,
            'metric_cells_json' => null, 'metrics_approved_at' => null, 'provisioned_at' => self::AT,
        ]);
    }

    /** A Finance-like file with one version, enough for the foreign keys. */
    private function file(string $suffix): array
    {
        $owner = $this->staff['id'];
        $department = $this->staff['department'];
        $folder = (int) $this->database->table('department_file_folders')->insertGetId(['department_id' => $department, 'owner_user_id' => $owner, 'parent_id' => null,
            'name' => 'finance-annual-workbook-'.$suffix, 'created_at' => self::AT, 'updated_at' => self::AT]);
        $file = (int) $this->database->table('department_files')->insertGetId(['department_id' => $department, 'owner_user_id' => $owner, 'folder_id' => $folder,
            'title' => 'المصنف المالي السنوي', 'creator_role_key' => 'department_head', 'current_version_id' => null, 'created_at' => self::AT, 'updated_at' => self::AT]);
        $version = (int) $this->database->table('department_file_versions')->insertGetId(['department_file_id' => $file, 'version_number' => 1, 'created_by_user_id' => $owner,
            'source' => 'blank', 'edit_session_id' => null, 'storage_key' => bin2hex(random_bytes(32)), 'original_name' => 'a.xlsx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'size_bytes' => 100, 'sha256' => str_repeat('b', 64),
            'scan_status' => 'pending_scan', 'scanned_at' => null, 'created_at' => self::AT]);

        return [$file, $version];
    }

    public function test_constraints_keep_years_days_submissions_and_figures_consistent(): void
    {
        $this->refused(fn () => $this->template(['effective_from' => '2026-12-31']), 4025);
        $this->refused(fn () => $this->template(['day_row' => 0]), 4025);
        $this->refused(fn () => $this->template(['metrics_approved_at' => self::AT]), 4025);
        $template = $this->template(['metric_cells_json' => '{"CRM_REPORT_DATE":{"sheet":"S","cell":"A5"}}', 'metrics_approved_at' => self::AT, 'effective_from' => '2027-03-01']);
        [$file, $version] = $this->file('a');
        [$other] = $this->file('b');
        $workbook = fn (int $year, int $file): int => (int) $this->database->table('finance_annual_workbooks')->insertGetId(['business_year' => $year,
            'department_id' => $this->staff['department'], 'department_file_id' => $file, 'template_id' => $template, 'started_by_user_id' => $this->staff['id'], 'created_at' => self::AT]);
        $id = $workbook(2027, $file);
        $this->refused(fn () => $workbook(2027, $other), 1062);
        $this->refused(fn () => $workbook(2028, $file), 1062);

        $day = fn (string $date, array $submission = []): int => (int) $this->database->table('finance_annual_days')->insertGetId($submission + ['finance_annual_workbook_id' => $id,
            'business_date' => $date, 'opened_by_user_id' => $this->staff['id'], 'opened_at' => self::AT]);
        $opened = $day('2027-03-05');
        $this->refused(fn () => $day('2027-03-05'), 1062);
        $this->refused(fn () => $day('2027-03-06', ['submitted_version_id' => $version, 'submitted_at' => self::AT]), 4025);
        $this->refused(fn () => $day('2027-03-06', ['submitted_version_id' => $version, 'submitted_by_user_id' => $this->staff['id'],
            'submitted_at' => '2027-03-04 08:00:00.000000', 'submitted_values_json' => '{}']), 4025);
        $day('2027-03-06', ['submitted_version_id' => $version, 'submitted_by_user_id' => $this->staff['id'], 'submitted_at' => '2027-03-06 07:15:00.000000', 'submitted_values_json' => '{}']);

        $metric = fn (array $row): int => (int) $this->database->table('finance_annual_day_metrics')->insertGetId($row + ['finance_annual_day_id' => $opened,
            'department_file_version_id' => $version, 'contract_version' => 1, 'computed_at' => self::AT]);
        $this->refused(fn () => $metric(['outcome' => 'values', 'reason' => null, 'values_json' => null]), 4025);
        $this->refused(fn () => $metric(['outcome' => 'unavailable', 'reason' => 'Date Mismatch!', 'values_json' => null]), 4025);
        $metric(['outcome' => 'unavailable', 'reason' => 'revenue_date_mismatch', 'values_json' => null]);
        $this->refused(fn () => $metric(['outcome' => 'values', 'reason' => null, 'values_json' => '{}']), 1062);

        $migration = require base_path('database/migrations/2026_12_07_000087_create_finance_annual_workbooks_tables.php');
        try {
            $migration->down();
            $this->fail('A populated rollback must be refused.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Refusing rollback of populated finance annual workbooks', $error->getMessage());
        }
        $this->assertTrue($this->database->getSchemaBuilder()->hasTable('finance_annual_days'));
    }
}
