<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * DEPARTMENT-DAILY-REPORTS: one daily report per department and Damascus business date. A draft is the department
     * writers' own text and is never shown to the Owner; sending freezes it once into payload_json (with its SHA-256) and the
     * two private files rendered from that payload (the Word document always, the spreadsheet only when the payload has
     * detail rows), and nothing of a sent row's content, payload or files is ever written again. The unique key on
     * (department_id, report_date) is what keeps a double click, a retry or two writers racing from creating a second report
     * for the same day. The Owner mail outcome follows attendance_day_summaries: pending before any attempt, sending while
     * one is in flight, then delivered (accepted by the SMTP server), failed (certainly not) or unknown (may have been); only
     * failed (or a never-attempted pending) may be attempted again, with the same stored files.
     */
    private const HISTORY = 'Refusing rollback of department daily reports with report history.';

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE department_daily_reports (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                department_id BIGINT UNSIGNED NOT NULL,
                report_date DATE NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                title VARCHAR(200) NOT NULL,
                summary_text TEXT NULL,
                obstacles_text TEXT NULL,
                lock_version INT UNSIGNED NOT NULL,
                created_by_user_id BIGINT UNSIGNED NOT NULL,
                updated_by_user_id BIGINT UNSIGNED NOT NULL,
                submitted_by_user_id BIGINT UNSIGNED NULL,
                submitted_at DATETIME(6) NULL,
                payload_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
                payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                docx_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
                docx_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                docx_size BIGINT UNSIGNED NULL,
                xlsx_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
                xlsx_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                xlsx_size BIGINT UNSIGNED NULL,
                delivery_state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                delivery_attempts INT UNSIGNED NOT NULL,
                recipient_user_id BIGINT UNSIGNED NULL,
                attempted_at DATETIME(6) NULL,
                completed_at DATETIME(6) NULL,
                delivery_error VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY department_daily_reports_day_unique (department_id, report_date),
                KEY department_daily_reports_date_index (report_date, department_id),
                KEY department_daily_reports_created_by_index (created_by_user_id),
                KEY department_daily_reports_updated_by_index (updated_by_user_id),
                KEY department_daily_reports_submitted_by_index (submitted_by_user_id),
                KEY department_daily_reports_recipient_index (recipient_user_id),
                CONSTRAINT department_daily_reports_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT department_daily_reports_created_by_foreign FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT department_daily_reports_updated_by_foreign FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT department_daily_reports_submitted_by_foreign FOREIGN KEY (submitted_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT department_daily_reports_recipient_foreign FOREIGN KEY (recipient_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_department_daily_reports_text CHECK (
                    CHAR_LENGTH(TRIM(title)) > 0 AND (summary_text IS NULL OR CHAR_LENGTH(summary_text) <= 10000)
                    AND (obstacles_text IS NULL OR CHAR_LENGTH(obstacles_text) <= 5000) AND lock_version >= 1
                ),
                CONSTRAINT chk_department_daily_reports_status CHECK (
                    (BINARY status = 'draft' AND submitted_by_user_id IS NULL AND submitted_at IS NULL AND payload_json IS NULL
                        AND payload_sha256 IS NULL AND docx_key IS NULL AND docx_sha256 IS NULL AND docx_size IS NULL
                        AND xlsx_key IS NULL AND xlsx_sha256 IS NULL AND xlsx_size IS NULL AND delivery_state IS NULL AND delivery_attempts = 0
                        AND recipient_user_id IS NULL AND attempted_at IS NULL AND completed_at IS NULL AND delivery_error IS NULL)
                    OR (BINARY status = 'submitted' AND submitted_by_user_id IS NOT NULL AND submitted_at IS NOT NULL
                        AND summary_text IS NOT NULL AND CHAR_LENGTH(TRIM(summary_text)) > 0
                        AND payload_json IS NOT NULL AND JSON_VALID(payload_json) AND payload_sha256 REGEXP '^[0-9a-f]{64}$'
                        AND docx_key REGEXP '^[0-9a-f]{32}$' AND docx_sha256 REGEXP '^[0-9a-f]{64}$' AND docx_size > 0
                        AND ((xlsx_key IS NULL AND xlsx_sha256 IS NULL AND xlsx_size IS NULL)
                            OR (xlsx_key REGEXP '^[0-9a-f]{32}$' AND xlsx_sha256 REGEXP '^[0-9a-f]{64}$' AND xlsx_size > 0))
                        AND delivery_state IS NOT NULL)
                ),
                CONSTRAINT chk_department_daily_reports_delivery CHECK (
                    delivery_state IS NULL
                    OR (BINARY delivery_state = 'pending' AND completed_at IS NULL AND delivery_error IS NULL)
                    OR (BINARY delivery_state = 'sending' AND attempted_at IS NOT NULL AND completed_at IS NULL AND delivery_error IS NULL AND delivery_attempts >= 1)
                    OR (BINARY delivery_state = 'delivered' AND attempted_at IS NOT NULL AND completed_at IS NOT NULL AND delivery_error IS NULL
                        AND recipient_user_id IS NOT NULL AND delivery_attempts >= 1)
                    OR (BINARY delivery_state IN ('failed', 'unknown') AND attempted_at IS NOT NULL AND completed_at IS NOT NULL AND delivery_attempts >= 1
                        AND delivery_error IS NOT NULL AND delivery_error REGEXP '^[a-z_]{3,40}$')
                ),
                CONSTRAINT chk_department_daily_reports_time CHECK (
                    report_date >= '2000-01-01' AND created_at <= updated_at AND (submitted_at IS NULL OR submitted_at >= created_at)
                    AND (attempted_at IS NULL OR submitted_at IS NULL OR attempted_at >= submitted_at)
                    AND (completed_at IS NULL OR completed_at >= attempted_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: a draft or a sent report is company history and is never dropped with the schema.
        if (DB::table('department_daily_reports')->exists()) {
            throw new RuntimeException(self::HISTORY);
        }
        DB::statement('DROP TABLE department_daily_reports');
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
