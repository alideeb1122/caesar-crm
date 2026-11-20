<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // FIN-REPORTS: one immutable metadata row per uploaded official Finance report. Bytes live on the private
        // finance_reports disk under the fixed daily/weekly/monthly directory of report_type and the server key; no directory
        // row and no blob is stored here. A period is a whole Damascus day, a Saturday-to-Friday week (the app calendar's
        // first day) or a calendar month, checked in the row itself. Several uploads for one period are separate rows.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_reports (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                report_type VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                period_start DATE NOT NULL,
                period_end DATE NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                uploaded_by_user_id BIGINT UNSIGNED NOT NULL,
                uploader_role_key VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                storage_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                size_bytes INT UNSIGNED NOT NULL,
                sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_reports_storage_unique (storage_key),
                KEY finance_reports_type_period_index (report_type, period_start, created_at, id),
                KEY finance_reports_period_index (period_start, period_end, created_at, id),
                KEY finance_reports_created_index (created_at, id),
                KEY finance_reports_uploader_index (uploaded_by_user_id),
                KEY finance_reports_department_index (department_id),
                CONSTRAINT finance_reports_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_reports_uploader_foreign FOREIGN KEY (uploaded_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_reports_period CHECK (
                    period_start >= '2000-01-01' AND (
                        (BINARY report_type = 'daily' AND period_end = period_start)
                        OR (BINARY report_type = 'weekly' AND DAYOFWEEK(period_start) = 7 AND period_end = period_start + INTERVAL 6 DAY)
                        OR (BINARY report_type = 'monthly' AND DAYOFMONTH(period_start) = 1 AND period_end = LAST_DAY(period_start))
                    )
                ),
                CONSTRAINT chk_finance_reports_role CHECK (BINARY uploader_role_key IN ('employee', 'department_head')),
                CONSTRAINT chk_finance_reports_key CHECK (BINARY storage_key REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_finance_reports_sha CHECK (BINARY sha256 REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_finance_reports_size CHECK (size_bytes BETWEEN 1 AND 10485760),
                CONSTRAINT chk_finance_reports_name CHECK (CHAR_LENGTH(TRIM(original_name)) > 0 AND original_name NOT REGEXP '[[:cntrl:]]'),
                CONSTRAINT chk_finance_reports_mime CHECK (BINARY mime_type IN (
                    'application/pdf', 'image/jpeg', 'image/png', 'image/webp',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/vnd.openxmlformats-officedocument.presentationml.presentation'
                ))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('finance_reports')->exists()) {
            throw new RuntimeException('Refusing rollback of populated finance reports.');
        }
        Schema::drop('finance_reports');
    }
};
