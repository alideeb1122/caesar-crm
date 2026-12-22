<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * CRM-V5-22: the Owner's additional recipients of the department daily report and attendance summary mails.
     *
     * - report_recipients: one address the Owner added; removed is final and frees the address for a new row.
     * - report_copies: one private delivery per recipient and sent report, created with the report itself. The Owner's own
     *   outcome stays on the report row; a copy follows the same states, and only failed or pending may be attempted again.
     */
    private const HISTORY = 'Refusing rollback of report recipients with recipient or delivery history.';

    private const TABLES = ['report_copies', 'report_recipients'];

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE report_recipients (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                email_address VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                listed_marker TINYINT UNSIGNED AS (IF(status = 'removed', NULL, 1)) PERSISTENT,
                created_by_user_id BIGINT UNSIGNED NOT NULL,
                updated_by_user_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY report_recipients_listed_address_unique (email_address, listed_marker),
                KEY report_recipients_created_by_index (created_by_user_id),
                KEY report_recipients_updated_by_index (updated_by_user_id),
                CONSTRAINT report_recipients_created_by_foreign FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT report_recipients_updated_by_foreign FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_report_recipients_address CHECK (email_address = LOWER(email_address) AND email_address REGEXP '^[!-?A-~]+@[!-?A-~]+$'),
                CONSTRAINT chk_report_recipients_status CHECK (BINARY status IN ('active', 'disabled', 'removed')),
                CONSTRAINT chk_report_recipients_time CHECK (updated_at >= created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE report_copies (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                recipient_id BIGINT UNSIGNED NOT NULL,
                department_report_id BIGINT UNSIGNED NULL,
                day_summary_id BIGINT UNSIGNED NULL,
                delivery_state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                delivery_attempts INT UNSIGNED NOT NULL,
                attempted_at DATETIME(6) NULL,
                completed_at DATETIME(6) NULL,
                delivery_error VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY report_copies_department_report_unique (department_report_id, recipient_id),
                UNIQUE KEY report_copies_day_summary_unique (day_summary_id, recipient_id),
                KEY report_copies_recipient_index (recipient_id, id),
                CONSTRAINT report_copies_recipient_foreign FOREIGN KEY (recipient_id) REFERENCES report_recipients (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT report_copies_department_report_foreign FOREIGN KEY (department_report_id) REFERENCES department_daily_reports (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT report_copies_day_summary_foreign FOREIGN KEY (day_summary_id) REFERENCES attendance_day_summaries (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_report_copies_source CHECK ((department_report_id IS NULL) <> (day_summary_id IS NULL)),
                CONSTRAINT chk_report_copies_state CHECK (
                    (BINARY delivery_state = 'pending' AND attempted_at IS NULL AND completed_at IS NULL AND delivery_error IS NULL AND delivery_attempts = 0)
                    OR (BINARY delivery_state = 'sending' AND attempted_at IS NOT NULL AND completed_at IS NULL AND delivery_error IS NULL AND delivery_attempts >= 1)
                    OR (BINARY delivery_state = 'delivered' AND attempted_at IS NOT NULL AND completed_at IS NOT NULL AND delivery_error IS NULL AND delivery_attempts >= 1)
                    OR (BINARY delivery_state IN ('failed', 'unknown') AND attempted_at IS NOT NULL AND completed_at IS NOT NULL AND delivery_attempts >= 1
                        AND delivery_error IS NOT NULL AND delivery_error REGEXP '^[a-z_]{3,40}$')
                ),
                CONSTRAINT chk_report_copies_time CHECK (
                    (attempted_at IS NULL OR attempted_at >= created_at) AND (completed_at IS NULL OR completed_at >= attempted_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: an address the Owner added or a delivery is history and is never dropped with the schema.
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
