<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ATT6-INTEGRATION manual attendance exports. attendance_export_requests is one durable request per idempotent command: the
     * requester with the role and actual department it held when asking (a ceiling for every later step, never a grant), the
     * report (daily work date, or a month and its person), the file format and language, and its state. A claim is a token
     * digest, a per-attempt file key and an expiring lease; read instant, row count and the seven-day expiry are kept after
     * the bytes are gone. attendance_export_files keeps the metadata of every attempt's private file (never a path): at most one
     * published file per request, always of the request's format. Ready and failed notices reuse the shared event and inbox
     * tables through a dedicated reference fixed to the requester's actual department, so an Owner request (no department)
     * can never have a notice. Every earlier kind, reference, state and department check keeps its meaning.
     */
    private const HISTORY = 'Refusing rollback of attendance exports with export history.';

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE attendance_export_requests (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                requester_user_id BIGINT UNSIGNED NOT NULL,
                requester_role_id BIGINT UNSIGNED NOT NULL,
                requester_role VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                requester_department_id BIGINT UNSIGNED NULL,
                report_kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                work_date DATE NULL,
                month CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NULL,
                subject_user_id BIGINT UNSIGNED NULL,
                format VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                locale CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                command_attempt_id BIGINT UNSIGNED NOT NULL,
                state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                attempts TINYINT UNSIGNED NOT NULL,
                retries TINYINT UNSIGNED NOT NULL,
                available_at DATETIME(6) NOT NULL,
                claim_token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                claim_file_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
                lease_expires_at DATETIME(6) NULL,
                read_at_utc DATETIME(6) NULL,
                row_count INT UNSIGNED NULL,
                failure_code VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
                ready_at DATETIME(6) NULL,
                expires_at DATETIME(6) NULL,
                finished_at DATETIME(6) NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_export_requests_command_unique (command_attempt_id),
                UNIQUE KEY attendance_export_requests_notice_unique (id, requester_department_id),
                UNIQUE KEY attendance_export_requests_format_unique (id, format),
                KEY attendance_export_requests_requester_index (requester_user_id, created_at, id),
                KEY attendance_export_requests_queue_index (state, available_at, id),
                KEY attendance_export_requests_lease_index (state, lease_expires_at, id),
                KEY attendance_export_requests_expiry_index (state, expires_at, id),
                KEY attendance_export_requests_role_index (requester_role_id),
                KEY attendance_export_requests_department_index (requester_department_id),
                KEY attendance_export_requests_subject_index (subject_user_id),
                CONSTRAINT attendance_export_requests_requester_foreign FOREIGN KEY (requester_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_export_requests_role_foreign FOREIGN KEY (requester_role_id) REFERENCES roles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_export_requests_department_foreign FOREIGN KEY (requester_department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_export_requests_subject_foreign FOREIGN KEY (subject_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_export_requests_command_foreign FOREIGN KEY (command_attempt_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_export_requests_requester CHECK (
                    (BINARY requester_role = 'owner' AND requester_department_id IS NULL)
                    OR (BINARY requester_role IN ('hr', 'department_head', 'employee') AND requester_department_id IS NOT NULL)
                ),
                CONSTRAINT chk_attendance_export_requests_report CHECK (
                    (BINARY report_kind = 'daily' AND work_date IS NOT NULL AND month IS NULL AND subject_user_id IS NULL AND BINARY requester_role <> 'employee')
                    OR (BINARY report_kind = 'monthly' AND work_date IS NULL AND month IS NOT NULL
                        AND BINARY month REGEXP '^[1-9][0-9]{3}-(0[1-9]|1[0-2])$' AND (BINARY requester_role = 'employee') = (subject_user_id IS NULL))
                ),
                CONSTRAINT chk_attendance_export_requests_file CHECK (BINARY format IN ('pdf', 'xlsx') AND BINARY locale IN ('ar', 'en')),
                CONSTRAINT chk_attendance_export_requests_counts CHECK (attempts <= 3 AND retries <= 3),
                CONSTRAINT chk_attendance_export_requests_claim CHECK (
                    (claim_token_hash IS NULL OR BINARY claim_token_hash REGEXP '^[0-9a-f]{64}$')
                    AND (claim_file_key IS NULL OR BINARY claim_file_key REGEXP '^[0-9a-f]{32}$')
                ),
                CONSTRAINT chk_attendance_export_requests_failure CHECK (failure_code IS NULL OR BINARY failure_code IN ('export_failed', 'access_changed', 'too_large_for_pdf')),
                CONSTRAINT chk_attendance_export_requests_state CHECK (
                    (BINARY state = 'queued' AND claim_token_hash IS NULL AND claim_file_key IS NULL AND lease_expires_at IS NULL
                        AND read_at_utc IS NULL AND row_count IS NULL AND failure_code IS NULL AND ready_at IS NULL AND expires_at IS NULL AND finished_at IS NULL)
                    OR (BINARY state = 'processing' AND claim_token_hash IS NOT NULL AND claim_file_key IS NOT NULL AND lease_expires_at IS NOT NULL AND attempts > 0
                        AND read_at_utc IS NULL AND row_count IS NULL AND failure_code IS NULL AND ready_at IS NULL AND expires_at IS NULL AND finished_at IS NULL)
                    OR (BINARY state = 'ready' AND claim_token_hash IS NULL AND claim_file_key IS NULL AND lease_expires_at IS NULL
                        AND read_at_utc IS NOT NULL AND row_count IS NOT NULL AND failure_code IS NULL AND ready_at IS NOT NULL AND expires_at IS NOT NULL
                        AND TIMESTAMPDIFF(SECOND, ready_at, expires_at) = 604800 AND finished_at IS NULL)
                    OR (BINARY state = 'expired' AND claim_token_hash IS NULL AND claim_file_key IS NULL AND lease_expires_at IS NULL
                        AND read_at_utc IS NOT NULL AND row_count IS NOT NULL AND failure_code IS NULL AND ready_at IS NOT NULL AND expires_at IS NOT NULL
                        AND TIMESTAMPDIFF(SECOND, ready_at, expires_at) = 604800 AND finished_at IS NOT NULL AND finished_at >= expires_at)
                    OR (BINARY state = 'failed' AND claim_token_hash IS NULL AND claim_file_key IS NULL AND lease_expires_at IS NULL
                        AND read_at_utc IS NULL AND row_count IS NULL AND failure_code IS NOT NULL AND ready_at IS NULL AND expires_at IS NULL
                        AND finished_at IS NOT NULL)
                ),
                CONSTRAINT chk_attendance_export_requests_time CHECK (updated_at >= created_at AND (ready_at IS NULL OR ready_at >= created_at))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE attendance_export_files (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                request_id BIGINT UNSIGNED NOT NULL,
                file_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                format VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                published TINYINT(1) NULL,
                bytes BIGINT UNSIGNED NULL,
                sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                created_at DATETIME(6) NOT NULL,
                published_at DATETIME(6) NULL,
                deleted_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_export_files_key_unique (file_key),
                UNIQUE KEY attendance_export_files_published_unique (request_id, published),
                KEY attendance_export_files_request_format_index (request_id, format),
                KEY attendance_export_files_sweep_index (state, deleted_at, id),
                CONSTRAINT attendance_export_files_request_foreign FOREIGN KEY (request_id, format) REFERENCES attendance_export_requests (id, format) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_export_files_key CHECK (BINARY file_key REGEXP '^[0-9a-f]{32}$' AND BINARY format IN ('pdf', 'xlsx')),
                CONSTRAINT chk_attendance_export_files_state CHECK (
                    (BINARY state = 'pending' AND published IS NULL AND bytes IS NULL AND sha256 IS NULL AND published_at IS NULL AND deleted_at IS NULL)
                    OR (BINARY state = 'abandoned' AND published IS NULL AND bytes IS NULL AND sha256 IS NULL AND published_at IS NULL)
                    OR (BINARY state = 'published' AND published IS NOT NULL AND published = 1 AND bytes IS NOT NULL AND bytes > 0 AND sha256 IS NOT NULL AND BINARY sha256 REGEXP '^[0-9a-f]{64}$'
                        AND published_at IS NOT NULL AND deleted_at IS NULL)
                    OR (BINARY state = 'expired' AND published IS NOT NULL AND published = 1 AND bytes IS NOT NULL AND bytes > 0 AND sha256 IS NOT NULL AND BINARY sha256 REGEXP '^[0-9a-f]{64}$'
                        AND published_at IS NOT NULL)
                ),
                CONSTRAINT chk_attendance_export_files_time CHECK ((published_at IS NULL OR published_at >= created_at) AND (deleted_at IS NULL OR deleted_at >= created_at))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD COLUMN attendance_export_request_id BIGINT UNSIGNED NULL,
                ADD UNIQUE KEY notification_events_export_kind_unique (attendance_export_request_id, kind),
                ADD KEY notification_events_export_index (attendance_export_request_id, department_id)
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD CONSTRAINT notification_events_export_request_foreign FOREIGN KEY (attendance_export_request_id, department_id)
                    REFERENCES attendance_export_requests (id, requester_department_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                    OR (BINARY kind IN ('calendar_event', 'calendar_scope_removed') AND BINARY source_module = 'calendar')
                    OR (BINARY kind IN ('attendance_adjusted', 'attendance_auto_closed', 'attendance_missing_checkin') AND BINARY source_module = 'attendance')
                    OR (BINARY kind IN ('attendance_export_ready', 'attendance_export_failed') AND BINARY source_module = 'attendance')
                ),
                ADD CONSTRAINT chk_notification_events_export_reference CHECK (
                    (BINARY kind IN ('attendance_export_ready', 'attendance_export_failed')) = (attendance_export_request_id IS NOT NULL)
                    AND (BINARY kind NOT IN ('attendance_export_ready', 'attendance_export_failed') OR (BINARY state = 'open' AND department_id IS NOT NULL))
                )
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: any request, file metadata or export notice keeps this schema; nothing is deleted.
        if (DB::table('attendance_export_requests')->exists() || DB::table('attendance_export_files')->exists()
            || DB::table('notification_events')->whereIn('kind', ['attendance_export_ready', 'attendance_export_failed'])->exists()
            || DB::table('notification_events')->whereNotNull('attendance_export_request_id')->exists()) {
            throw new RuntimeException(self::HISTORY);
        }
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP CONSTRAINT chk_notification_events_export_reference,
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                    OR (BINARY kind IN ('calendar_event', 'calendar_scope_removed') AND BINARY source_module = 'calendar')
                    OR (BINARY kind IN ('attendance_adjusted', 'attendance_auto_closed', 'attendance_missing_checkin') AND BINARY source_module = 'attendance')
                ),
                DROP FOREIGN KEY notification_events_export_request_foreign
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP INDEX notification_events_export_index,
                DROP INDEX notification_events_export_kind_unique,
                DROP COLUMN attendance_export_request_id
            SQL);
        DB::statement('DROP TABLE attendance_export_files');
        DB::statement('DROP TABLE attendance_export_requests');
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
