<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * FIN-DAILY-REPORT migration 086 on real MariaDB: an approved template always carries its mapping, one report per business date
 * and per workbook, one frozen figure row per saved version and reader contract with a consistent outcome, and a populated
 * rollback is refused.
 */
class FinanceDailyReportSchemaTest extends StaffSetupTestCase
{
    private const AT = '2026-12-05 08:00:00.000000';

    private const TABLES = ['finance_daily_report_metrics', 'finance_daily_reports', 'finance_daily_report_templates',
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
        return (int) $this->database->table('finance_daily_report_templates')->insertGetId($overrides + [
            'storage_key' => bin2hex(random_bytes(32)), 'original_name' => 'template.xlsx', 'size_bytes' => 100, 'sha256' => str_repeat('a', 64),
            'metric_cells_json' => null, 'metrics_approved_at' => null, 'provisioned_at' => self::AT,
        ]);
    }

    /** A Finance-like file with one version, enough for the foreign keys. */
    private function file(string $suffix): array
    {
        $owner = $this->staff['id'];
        $department = $this->staff['department'];
        $folder = (int) $this->database->table('department_file_folders')->insertGetId(['department_id' => $department, 'owner_user_id' => $owner, 'parent_id' => null,
            'name' => 'finance-daily-report-'.$suffix, 'created_at' => self::AT, 'updated_at' => self::AT]);
        $file = (int) $this->database->table('department_files')->insertGetId(['department_id' => $department, 'owner_user_id' => $owner, 'folder_id' => $folder,
            'title' => 'التقرير الشامل', 'creator_role_key' => 'department_head', 'current_version_id' => null, 'created_at' => self::AT, 'updated_at' => self::AT]);
        $version = (int) $this->database->table('department_file_versions')->insertGetId(['department_file_id' => $file, 'version_number' => 1, 'created_by_user_id' => $owner,
            'source' => 'blank', 'edit_session_id' => null, 'storage_key' => bin2hex(random_bytes(32)), 'original_name' => 'r.xlsx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'size_bytes' => 100, 'sha256' => str_repeat('b', 64),
            'scan_status' => 'pending_scan', 'scanned_at' => null, 'created_at' => self::AT]);

        return [$file, $version];
    }

    public function test_constraints_keep_dates_unique_and_figures_consistent(): void
    {
        $this->refused(fn () => $this->template(['metrics_approved_at' => self::AT]), 4025);
        $this->refused(fn () => $this->template(['metric_cells_json' => '{}']), 4025);
        $template = $this->template(['metric_cells_json' => '{"CRM_CASH_USD":{"sheet":"S","cell":"E6"}}', 'metrics_approved_at' => self::AT]);
        [$file, $version] = $this->file('a');
        [$other] = $this->file('b');
        $report = fn (string $date, int $file): int => (int) $this->database->table('finance_daily_reports')->insertGetId(['business_date' => $date,
            'department_id' => $this->staff['department'], 'department_file_id' => $file, 'template_id' => $template, 'started_by_user_id' => $this->staff['id'], 'created_at' => self::AT]);
        $id = $report('2026-12-05', $file);
        $this->refused(fn () => $report('2026-12-05', $other), 1062);
        $this->refused(fn () => $report('2026-12-04', $file), 1062);

        $metric = fn (array $row): int => (int) $this->database->table('finance_daily_report_metrics')->insertGetId($row + ['finance_daily_report_id' => $id,
            'department_file_version_id' => $version, 'contract_version' => 1, 'computed_at' => self::AT]);
        $this->refused(fn () => $metric(['outcome' => 'values', 'reason' => null, 'values_json' => null]), 4025);
        $this->refused(fn () => $metric(['outcome' => 'unavailable', 'reason' => 'Stale Cache!', 'values_json' => null]), 4025);
        $this->refused(fn () => $metric(['outcome' => 'unavailable', 'reason' => 'stale_cache', 'values_json' => '{}']), 4025);
        $metric(['outcome' => 'values', 'reason' => null, 'values_json' => '{"cash":{"USD":{"state":"ok","value":"1.00"}}}']);
        $this->refused(fn () => $metric(['outcome' => 'unavailable', 'reason' => 'stale_cache', 'values_json' => null]), 1062);
        $metric(['outcome' => 'unavailable', 'reason' => 'stale_cache', 'values_json' => null, 'contract_version' => 2]);

        $migration = require base_path('database/migrations/2026_12_05_000086_create_finance_daily_reports_tables.php');
        try {
            $migration->down();
            $this->fail('A populated rollback must be refused.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Refusing rollback of populated finance daily reports', $error->getMessage());
        }
        $this->assertTrue($this->database->getSchemaBuilder()->hasTable('finance_daily_reports'));
    }
}
