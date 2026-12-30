<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * FIN-V5-29: the Finance spreadsheet workspace. Additive only; no existing table changes.
     *
     * - finance_workbooks: one private working workbook of one Finance account. Its current content is one private file
     *   (FinanceWorkbookFiles) named by storage_key; revision counts accepted saves, and a save must name the revision it
     *   started from, so a stale tab or device never overwrites a newer save.
     * - finance_workbook_report_picks: the workbooks a Finance writer chose for today's daily report while it is a draft.
     * - finance_workbook_report_copies: what was attached when the report was sent: an own copy of each chosen workbook as it
     *   was at sending, never written again. The working workbook stays editable.
     */
    private const HISTORY = 'Refusing rollback of Finance workbooks with stored workbooks or report copies.';

    private const TABLES = ['finance_workbook_report_copies', 'finance_workbook_report_picks', 'finance_workbooks'];

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE finance_workbooks (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                department_id BIGINT UNSIGNED NOT NULL,
                owner_user_id BIGINT UNSIGNED NOT NULL,
                title VARCHAR(120) NOT NULL,
                source_format VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                revision INT UNSIGNED NOT NULL,
                storage_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                size_bytes INT UNSIGNED NOT NULL,
                sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                sheet_count SMALLINT UNSIGNED NOT NULL,
                active_sheet VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                import_notes_json LONGTEXT NULL,
                macro_removed TINYINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_workbooks_storage_key_unique (storage_key),
                KEY finance_workbooks_owner_index (owner_user_id, department_id, updated_at, id),
                KEY finance_workbooks_department_index (department_id),
                CONSTRAINT finance_workbooks_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_workbooks_owner_foreign FOREIGN KEY (owner_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_workbooks_title CHECK (CHAR_LENGTH(TRIM(title)) BETWEEN 1 AND 120),
                CONSTRAINT chk_finance_workbooks_source CHECK (BINARY source_format IN ('blank', 'xlsx', 'xlsm', 'xls', 'xlsb', 'ods', 'csv', 'tsv')),
                CONSTRAINT chk_finance_workbooks_revision CHECK (revision >= 1),
                CONSTRAINT chk_finance_workbooks_file CHECK (storage_key REGEXP '^[0-9a-f]{32}$' AND sha256 REGEXP '^[0-9a-f]{64}$' AND size_bytes > 0),
                CONSTRAINT chk_finance_workbooks_sheets CHECK (sheet_count BETWEEN 1 AND 64),
                CONSTRAINT chk_finance_workbooks_active_sheet CHECK (active_sheet IS NULL OR active_sheet REGEXP '^[A-Za-z0-9_-]{1,64}$'),
                CONSTRAINT chk_finance_workbooks_notes CHECK (import_notes_json IS NULL OR JSON_VALID(import_notes_json)),
                CONSTRAINT chk_finance_workbooks_macro CHECK (macro_removed IN (0, 1)),
                CONSTRAINT chk_finance_workbooks_time CHECK (updated_at >= created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE finance_workbook_report_picks (
                department_report_id BIGINT UNSIGNED NOT NULL,
                workbook_id BIGINT UNSIGNED NOT NULL,
                picked_by_user_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (department_report_id, workbook_id),
                KEY finance_workbook_report_picks_workbook_index (workbook_id),
                KEY finance_workbook_report_picks_user_index (picked_by_user_id),
                CONSTRAINT finance_workbook_report_picks_report_foreign FOREIGN KEY (department_report_id) REFERENCES department_daily_reports (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_workbook_report_picks_workbook_foreign FOREIGN KEY (workbook_id) REFERENCES finance_workbooks (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_workbook_report_picks_user_foreign FOREIGN KEY (picked_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE finance_workbook_report_copies (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                department_report_id BIGINT UNSIGNED NOT NULL,
                workbook_id BIGINT UNSIGNED NOT NULL,
                workbook_revision INT UNSIGNED NOT NULL,
                workbook_saved_at DATETIME(6) NOT NULL,
                title VARCHAR(120) NOT NULL,
                storage_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                size_bytes INT UNSIGNED NOT NULL,
                sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                sheet_count SMALLINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_workbook_report_copies_report_workbook_unique (department_report_id, workbook_id),
                UNIQUE KEY finance_workbook_report_copies_storage_key_unique (storage_key),
                KEY finance_workbook_report_copies_workbook_index (workbook_id),
                CONSTRAINT finance_workbook_report_copies_report_foreign FOREIGN KEY (department_report_id) REFERENCES department_daily_reports (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_workbook_report_copies_workbook_foreign FOREIGN KEY (workbook_id) REFERENCES finance_workbooks (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_workbook_report_copies_title CHECK (CHAR_LENGTH(TRIM(title)) BETWEEN 1 AND 120),
                CONSTRAINT chk_finance_workbook_report_copies_file CHECK (storage_key REGEXP '^[0-9a-f]{32}$' AND sha256 REGEXP '^[0-9a-f]{64}$' AND size_bytes > 0),
                CONSTRAINT chk_finance_workbook_report_copies_revision CHECK (workbook_revision >= 1 AND sheet_count BETWEEN 1 AND 64)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: a stored workbook or report copy is history and is never dropped with the schema.
        foreach (self::TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException(self::HISTORY);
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
