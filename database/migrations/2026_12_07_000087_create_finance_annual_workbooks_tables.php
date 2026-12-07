<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = ['finance_annual_day_metrics', 'finance_annual_days', 'finance_annual_workbooks', 'finance_annual_templates'];

    public function up(): void
    {
        $this->requireMariaDb();
        // FIN-ANNUAL-WORKBOOK: the approved annual template of one business year, provisioned privately by an operator command
        // and immutable like the daily templates. effective_from is the deliberate cutover: dates of that year from it onwards
        // use the annual workbook, earlier dates keep the daily reports. day_sheet and day_row are where January 1 sits; every
        // later day is one row below the day before, as checked against the template's own dates when it was provisioned.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_annual_templates (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                business_year SMALLINT UNSIGNED NOT NULL,
                effective_from DATE NOT NULL,
                storage_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                size_bytes INT UNSIGNED NOT NULL,
                sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                day_sheet VARCHAR(31) NOT NULL,
                day_row INT UNSIGNED NOT NULL,
                metric_cells_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
                metrics_approved_at DATETIME(6) NULL,
                provisioned_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_annual_templates_storage_unique (storage_key),
                KEY finance_annual_templates_year_index (business_year),
                CONSTRAINT chk_finance_annual_templates_key CHECK (BINARY storage_key REGEXP '^[0-9a-f]{64}$' AND BINARY sha256 REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_finance_annual_templates_size CHECK (size_bytes BETWEEN 1 AND 10485760),
                CONSTRAINT chk_finance_annual_templates_name CHECK (CHAR_LENGTH(TRIM(original_name)) > 0 AND original_name NOT REGEXP '[[:cntrl:]]'),
                CONSTRAINT chk_finance_annual_templates_year CHECK (business_year BETWEEN 2000 AND 2999 AND YEAR(effective_from) = business_year),
                CONSTRAINT chk_finance_annual_templates_day CHECK (CHAR_LENGTH(TRIM(day_sheet)) > 0 AND day_row BETWEEN 1 AND 1048211),
                CONSTRAINT chk_finance_annual_templates_metrics CHECK (
                    (metrics_approved_at IS NULL AND metric_cells_json IS NULL)
                    OR (metrics_approved_at IS NOT NULL AND metric_cells_json IS NOT NULL AND JSON_VALID(metric_cells_json) AND metrics_approved_at >= provisioned_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        // One shared workbook per business year, an administrative file of the Finance department like the daily reports (its
        // versions, editor sessions and saves stay there). The unique year makes a repeated or concurrent start return the
        // same workbook, never a second file.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_annual_workbooks (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                business_year SMALLINT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                department_file_id BIGINT UNSIGNED NOT NULL,
                template_id BIGINT UNSIGNED NOT NULL,
                started_by_user_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_annual_workbooks_year_unique (business_year),
                UNIQUE KEY finance_annual_workbooks_file_unique (department_file_id),
                KEY finance_annual_workbooks_department_index (department_id),
                KEY finance_annual_workbooks_template_index (template_id),
                KEY finance_annual_workbooks_starter_index (started_by_user_id),
                CONSTRAINT finance_annual_workbooks_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_annual_workbooks_file_foreign FOREIGN KEY (department_file_id) REFERENCES department_files (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_annual_workbooks_template_foreign FOREIGN KEY (template_id) REFERENCES finance_annual_templates (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_annual_workbooks_starter_foreign FOREIGN KEY (started_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_annual_workbooks_year CHECK (business_year BETWEEN 2000 AND 2999)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        // One business day a Finance member deliberately opened in its year's workbook: the server-validated identity of that
        // day. The submission is separate from the business date and from any save: once set, the day's figures are those read
        // from submitted_version_id and copied here, and a later save of the workbook never replaces them.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_annual_days (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                finance_annual_workbook_id BIGINT UNSIGNED NOT NULL,
                business_date DATE NOT NULL,
                opened_by_user_id BIGINT UNSIGNED NOT NULL,
                opened_at DATETIME(6) NOT NULL,
                submitted_version_id BIGINT UNSIGNED NULL,
                submitted_by_user_id BIGINT UNSIGNED NULL,
                submitted_at DATETIME(6) NULL,
                submitted_values_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_annual_days_date_unique (business_date),
                KEY finance_annual_days_workbook_index (finance_annual_workbook_id),
                KEY finance_annual_days_opener_index (opened_by_user_id),
                KEY finance_annual_days_version_index (submitted_version_id),
                KEY finance_annual_days_submitter_index (submitted_by_user_id),
                CONSTRAINT finance_annual_days_workbook_foreign FOREIGN KEY (finance_annual_workbook_id) REFERENCES finance_annual_workbooks (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_annual_days_opener_foreign FOREIGN KEY (opened_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_annual_days_version_foreign FOREIGN KEY (submitted_version_id) REFERENCES department_file_versions (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_annual_days_submitter_foreign FOREIGN KEY (submitted_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_annual_days_date CHECK (business_date >= '2000-01-01'),
                CONSTRAINT chk_finance_annual_days_submission CHECK (
                    (submitted_version_id IS NULL AND submitted_by_user_id IS NULL AND submitted_at IS NULL AND submitted_values_json IS NULL)
                    OR (submitted_version_id IS NOT NULL AND submitted_by_user_id IS NOT NULL AND submitted_at IS NOT NULL AND submitted_values_json IS NOT NULL
                        AND JSON_VALID(submitted_values_json) AND submitted_at >= opened_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        // One day's figures read once from one persisted save under one reader contract and frozen, as for the daily reports.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_annual_day_metrics (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                finance_annual_day_id BIGINT UNSIGNED NOT NULL,
                department_file_version_id BIGINT UNSIGNED NOT NULL,
                contract_version SMALLINT UNSIGNED NOT NULL,
                outcome VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                reason VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
                values_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
                computed_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_annual_day_metrics_unique (finance_annual_day_id, department_file_version_id, contract_version),
                KEY finance_annual_day_metrics_version_index (department_file_version_id),
                CONSTRAINT finance_annual_day_metrics_day_foreign FOREIGN KEY (finance_annual_day_id) REFERENCES finance_annual_days (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_annual_day_metrics_version_foreign FOREIGN KEY (department_file_version_id) REFERENCES department_file_versions (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_annual_day_metrics_outcome CHECK (
                    (BINARY outcome = 'values' AND reason IS NULL AND values_json IS NOT NULL AND JSON_VALID(values_json))
                    OR (BINARY outcome = 'unavailable' AND values_json IS NULL AND reason IS NOT NULL AND BINARY reason REGEXP '^[a-z_]{3,40}$')
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: provisioned templates, workbooks, opened days and their figures are Finance history.
        foreach (self::TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Refusing rollback of populated finance annual workbooks.');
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
