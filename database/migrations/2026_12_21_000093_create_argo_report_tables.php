<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * CRM-V5-22: the RESERVATIONS employees' internal Argo reports, handled by the department's heads and never emailed by
     * themselves.
     *
     * - argo_reports: one report per form key of its submitter; escalation links at most one external argo_tickets row.
     * - argo_report_attachments: the private files as uploaded; an escalation copies chosen ones to the ticket.
     * - argo_report_messages: the heads' replies and solution (seen by the submitter) and their private notes.
     *
     * notification_events gains a report reference: a new report for the heads, an update for the submitter. A report may
     * have several updates, so its uniqueness stays in event_key. Every earlier kind and check keeps its meaning.
     */
    private const HISTORY = 'Refusing rollback of Argo reports with report history.';

    private const TABLES = ['argo_report_messages', 'argo_report_attachments', 'argo_reports'];

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE argo_reports (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                reference CHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                submitted_by_user_id BIGINT UNSIGNED NOT NULL,
                idempotency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                title VARCHAR(200) NOT NULL,
                description TEXT NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                ticket_id BIGINT UNSIGNED NULL,
                escalated_at DATETIME(6) NULL,
                resolved_at DATETIME(6) NULL,
                submitted_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY argo_reports_reference_unique (reference),
                UNIQUE KEY argo_reports_attempt_unique (submitted_by_user_id, idempotency_key),
                UNIQUE KEY argo_reports_ticket_unique (ticket_id),
                KEY argo_reports_queue_index (department_id, status, id),
                CONSTRAINT argo_reports_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_reports_submitted_by_foreign FOREIGN KEY (submitted_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_reports_ticket_foreign FOREIGN KEY (ticket_id) REFERENCES argo_tickets (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_reports_reference CHECK (reference REGEXP '^ARI-[A-HJ-NP-Z2-9]{8}$'),
                CONSTRAINT chk_argo_reports_key CHECK (idempotency_key REGEXP '^[A-Za-z0-9-]{16,64}$'),
                CONSTRAINT chk_argo_reports_text CHECK (
                    CHAR_LENGTH(TRIM(title)) > 0 AND title NOT REGEXP '[[:cntrl:]]' AND CHAR_LENGTH(TRIM(description)) > 0 AND CHAR_LENGTH(description) <= 10000
                ),
                CONSTRAINT chk_argo_reports_status CHECK (
                    BINARY status IN ('submitted', 'under_review', 'escalated', 'resolved') AND (BINARY status = 'resolved') = (resolved_at IS NOT NULL)
                    AND (ticket_id IS NULL) = (escalated_at IS NULL)
                    AND (BINARY status <> 'escalated' OR ticket_id IS NOT NULL) AND (BINARY status NOT IN ('submitted', 'under_review') OR ticket_id IS NULL)
                ),
                CONSTRAINT chk_argo_reports_time CHECK (
                    updated_at >= submitted_at AND (escalated_at IS NULL OR escalated_at >= submitted_at) AND (resolved_at IS NULL OR resolved_at >= submitted_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_report_attachments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                report_id BIGINT UNSIGNED NOT NULL,
                position TINYINT UNSIGNED NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                storage_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                mime_type VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                size_bytes BIGINT UNSIGNED NOT NULL,
                sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY argo_report_attachments_position_unique (report_id, position),
                UNIQUE KEY argo_report_attachments_key_unique (storage_key),
                CONSTRAINT argo_report_attachments_report_foreign FOREIGN KEY (report_id) REFERENCES argo_reports (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_report_attachments_file CHECK (
                    position BETWEEN 1 AND 10 AND storage_key REGEXP '^[0-9a-f]{64}$' AND sha256 REGEXP '^[0-9a-f]{64}$'
                    AND size_bytes BETWEEN 1 AND 10485760 AND CHAR_LENGTH(TRIM(original_name)) > 0 AND original_name NOT REGEXP '[[:cntrl:]]'
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_report_messages (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                report_id BIGINT UNSIGNED NOT NULL,
                author_user_id BIGINT UNSIGNED NOT NULL,
                idempotency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                body TEXT NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY argo_report_messages_attempt_unique (author_user_id, idempotency_key),
                KEY argo_report_messages_report_index (report_id, id),
                CONSTRAINT argo_report_messages_report_foreign FOREIGN KEY (report_id) REFERENCES argo_reports (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_report_messages_author_foreign FOREIGN KEY (author_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_report_messages_key CHECK (idempotency_key REGEXP '^[A-Za-z0-9-]{16,64}$'),
                CONSTRAINT chk_argo_report_messages_kind CHECK (BINARY kind IN ('reply', 'note', 'solution')),
                CONSTRAINT chk_argo_report_messages_body CHECK (CHAR_LENGTH(TRIM(body)) > 0 AND CHAR_LENGTH(body) <= 5000)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD COLUMN argo_report_id BIGINT UNSIGNED NULL,
                ADD KEY notification_events_argo_report_index (argo_report_id)
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD CONSTRAINT notification_events_argo_report_foreign FOREIGN KEY (argo_report_id) REFERENCES argo_reports (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                    OR (BINARY kind IN ('calendar_event', 'calendar_scope_removed') AND BINARY source_module = 'calendar')
                    OR (BINARY kind IN ('attendance_adjusted', 'attendance_auto_closed', 'attendance_missing_checkin') AND BINARY source_module = 'attendance')
                    OR (BINARY kind IN ('attendance_export_ready', 'attendance_export_failed') AND BINARY source_module = 'attendance')
                    OR (BINARY kind IN ('announcement_published', 'announcement_withdrawn') AND BINARY source_module = 'announcements')
                    OR (BINARY kind IN ('argo_report_submitted', 'argo_report_updated') AND BINARY source_module = 'argo')
                ),
                ADD CONSTRAINT chk_notification_events_argo_report_reference CHECK (
                    (BINARY kind IN ('argo_report_submitted', 'argo_report_updated')) = (argo_report_id IS NOT NULL)
                    AND (BINARY kind NOT IN ('argo_report_submitted', 'argo_report_updated') OR BINARY state = 'open')
                )
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: any report, message or report notice keeps this schema; nothing is deleted.
        foreach (self::TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException(self::HISTORY);
            }
        }
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP CONSTRAINT chk_notification_events_argo_report_reference,
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                    OR (BINARY kind IN ('calendar_event', 'calendar_scope_removed') AND BINARY source_module = 'calendar')
                    OR (BINARY kind IN ('attendance_adjusted', 'attendance_auto_closed', 'attendance_missing_checkin') AND BINARY source_module = 'attendance')
                    OR (BINARY kind IN ('attendance_export_ready', 'attendance_export_failed') AND BINARY source_module = 'attendance')
                    OR (BINARY kind IN ('announcement_published', 'announcement_withdrawn') AND BINARY source_module = 'announcements')
                ),
                DROP FOREIGN KEY notification_events_argo_report_foreign
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP INDEX notification_events_argo_report_index,
                DROP COLUMN argo_report_id
            SQL);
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
