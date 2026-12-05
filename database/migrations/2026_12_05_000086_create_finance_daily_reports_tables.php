<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = ['finance_daily_report_metrics', 'finance_daily_reports', 'finance_daily_report_templates'];

    public function up(): void
    {
        $this->requireMariaDb();
        // FIN-DAILY-REPORT: the approved comprehensive report workbook, provisioned privately by an operator command. Each row is
        // immutable: provisioning again adds a row and the newest one is used for reports started afterwards. The bytes stay on
        // the private administrative-file disk under a server key. metric_cells_json is the approved metric-cell mapping (named
        // output => sheet and cell) and exists exactly when the metrics were approved for this template.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_daily_report_templates (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                storage_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                size_bytes INT UNSIGNED NOT NULL,
                sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                metric_cells_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
                metrics_approved_at DATETIME(6) NULL,
                provisioned_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_daily_report_templates_storage_unique (storage_key),
                CONSTRAINT chk_finance_daily_report_templates_key CHECK (BINARY storage_key REGEXP '^[0-9a-f]{64}$' AND BINARY sha256 REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_finance_daily_report_templates_size CHECK (size_bytes BETWEEN 1 AND 10485760),
                CONSTRAINT chk_finance_daily_report_templates_name CHECK (CHAR_LENGTH(TRIM(original_name)) > 0 AND original_name NOT REGEXP '[[:cntrl:]]'),
                CONSTRAINT chk_finance_daily_report_templates_metrics CHECK (
                    (metrics_approved_at IS NULL AND metric_cells_json IS NULL)
                    OR (metrics_approved_at IS NOT NULL AND metric_cells_json IS NOT NULL AND JSON_VALID(metric_cells_json) AND metrics_approved_at >= provisioned_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        // One comprehensive report per Damascus business date, shared by the Finance group. The workbook itself is an
        // administrative file of the Finance department (versions, editor sessions and saves stay there); this row is the
        // group grant and the date. The unique date makes a repeated or concurrent start return the same report, never a
        // second file that would replace the first.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_daily_reports (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                business_date DATE NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                department_file_id BIGINT UNSIGNED NOT NULL,
                template_id BIGINT UNSIGNED NOT NULL,
                started_by_user_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_daily_reports_date_unique (business_date),
                UNIQUE KEY finance_daily_reports_file_unique (department_file_id),
                KEY finance_daily_reports_department_index (department_id),
                KEY finance_daily_reports_template_index (template_id),
                KEY finance_daily_reports_starter_index (started_by_user_id),
                CONSTRAINT finance_daily_reports_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_daily_reports_file_foreign FOREIGN KEY (department_file_id) REFERENCES department_files (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_daily_reports_template_foreign FOREIGN KEY (template_id) REFERENCES finance_daily_report_templates (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_daily_reports_starter_foreign FOREIGN KEY (started_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_daily_reports_date CHECK (business_date >= '2000-01-01')
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        // The headline figures read once from one persisted editor save (an immutable version) under one reader contract.
        // values_json holds each metric's per-currency outcome; an unusable workbook stores only its reason. Nothing here is
        // ever recalculated: a newer save is a newer version with its own row.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_daily_report_metrics (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                finance_daily_report_id BIGINT UNSIGNED NOT NULL,
                department_file_version_id BIGINT UNSIGNED NOT NULL,
                contract_version SMALLINT UNSIGNED NOT NULL,
                outcome VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                reason VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
                values_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
                computed_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_daily_report_metrics_version_unique (department_file_version_id, contract_version),
                KEY finance_daily_report_metrics_report_index (finance_daily_report_id),
                CONSTRAINT finance_daily_report_metrics_report_foreign FOREIGN KEY (finance_daily_report_id) REFERENCES finance_daily_reports (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_daily_report_metrics_version_foreign FOREIGN KEY (department_file_version_id) REFERENCES department_file_versions (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_daily_report_metrics_outcome CHECK (
                    (BINARY outcome = 'values' AND reason IS NULL AND values_json IS NOT NULL AND JSON_VALID(values_json))
                    OR (BINARY outcome = 'unavailable' AND values_json IS NULL AND reason IS NOT NULL AND BINARY reason REGEXP '^[a-z_]{3,40}$')
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: provisioned templates and started reports are Finance history and are never dropped.
        foreach (self::TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Refusing rollback of populated finance daily reports.');
            }
        }
        foreach (self::TABLES as $table) {
            DB::statement('DROP TABLE '.$table);
        }
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
