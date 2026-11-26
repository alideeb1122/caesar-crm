<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ADMIN-ANNOUNCEMENTS first slice (D-057, D-089, D-213, D-214). announcements keeps one published announcement with the
     * publisher's role and department at the time, its audience (the whole company, or exactly one department) and its state:
     * active, or withdrawn with the actor, time and reason. A withdrawal never deletes the row. The checks fix the approved
     * publishing scopes: the Owner (no department) for the company or one department, HR for the company only, a head for
     * their own department only. announcement_recipients is the snapshot taken at publication: one row per recipient with the
     * department they were in, and opened_at, the first actual opening of the announcement itself, which is independent of
     * the notification's read_at. Publication and withdrawal notices reuse the shared event and inbox tables through
     * announcement_id, at most one event per announcement and kind, department-less like calendar notices, and always open.
     * Every earlier kind, reference, state and department check keeps its meaning.
     */
    private const HISTORY = 'Refusing rollback of announcements with announcement history.';

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE announcements (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                creator_user_id BIGINT UNSIGNED NOT NULL,
                creator_role VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                creator_department_id BIGINT UNSIGNED NULL,
                audience VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                audience_department_id BIGINT UNSIGNED NULL,
                title VARCHAR(190) NOT NULL,
                body TEXT NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                creation_command_id BIGINT UNSIGNED NOT NULL,
                published_at DATETIME(6) NOT NULL,
                withdrawn_at DATETIME(6) NULL,
                withdrawn_by_user_id BIGINT UNSIGNED NULL,
                withdrawn_by_role VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
                withdrawal_reason VARCHAR(1000) NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY announcements_command_unique (creation_command_id),
                KEY announcements_status_index (status, published_at, id),
                KEY announcements_creator_index (creator_user_id, published_at, id),
                KEY announcements_audience_department_index (audience_department_id, published_at, id),
                KEY announcements_creator_department_index (creator_department_id),
                KEY announcements_withdrawn_by_index (withdrawn_by_user_id),
                CONSTRAINT announcements_creator_foreign FOREIGN KEY (creator_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT announcements_creator_department_foreign FOREIGN KEY (creator_department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT announcements_audience_department_foreign FOREIGN KEY (audience_department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT announcements_command_foreign FOREIGN KEY (creation_command_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT announcements_withdrawn_by_foreign FOREIGN KEY (withdrawn_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_announcements_audience CHECK (
                    (BINARY audience = 'company' AND audience_department_id IS NULL)
                    OR (BINARY audience = 'department' AND audience_department_id IS NOT NULL)
                ),
                CONSTRAINT chk_announcements_creator CHECK (
                    (BINARY creator_role = 'owner' AND creator_department_id IS NULL)
                    OR (BINARY creator_role = 'hr' AND creator_department_id IS NOT NULL AND BINARY audience = 'company')
                    OR (BINARY creator_role = 'department_head' AND creator_department_id IS NOT NULL AND BINARY audience = 'department'
                        AND audience_department_id = creator_department_id)
                ),
                CONSTRAINT chk_announcements_text CHECK (
                    CHAR_LENGTH(TRIM(title)) > 0 AND title NOT REGEXP '[[:cntrl:]]' AND CHAR_LENGTH(TRIM(body)) > 0 AND CHAR_LENGTH(body) <= 5000
                ),
                CONSTRAINT chk_announcements_status CHECK (
                    (BINARY status = 'active' AND withdrawn_at IS NULL AND withdrawn_by_user_id IS NULL AND withdrawn_by_role IS NULL AND withdrawal_reason IS NULL)
                    OR (BINARY status = 'withdrawn' AND withdrawn_at IS NOT NULL AND withdrawn_at >= published_at AND withdrawn_by_user_id IS NOT NULL
                        AND withdrawn_by_role IS NOT NULL AND BINARY withdrawn_by_role IN ('owner', 'hr', 'department_head')
                        AND withdrawal_reason IS NOT NULL AND CHAR_LENGTH(TRIM(withdrawal_reason)) > 0)
                ),
                CONSTRAINT chk_announcements_time CHECK (published_at >= created_at AND updated_at >= created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE announcement_recipients (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                announcement_id BIGINT UNSIGNED NOT NULL,
                recipient_user_id BIGINT UNSIGNED NOT NULL,
                recipient_department_id BIGINT UNSIGNED NOT NULL,
                opened_at DATETIME(6) NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY announcement_recipients_unique (announcement_id, recipient_user_id),
                KEY announcement_recipients_inbox_index (recipient_user_id, announcement_id),
                KEY announcement_recipients_opened_index (announcement_id, opened_at, recipient_user_id),
                KEY announcement_recipients_department_index (recipient_department_id),
                CONSTRAINT announcement_recipients_announcement_foreign FOREIGN KEY (announcement_id) REFERENCES announcements (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT announcement_recipients_user_foreign FOREIGN KEY (recipient_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT announcement_recipients_department_foreign FOREIGN KEY (recipient_department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_announcement_recipients_opened CHECK (opened_at IS NULL OR opened_at >= created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD COLUMN announcement_id BIGINT UNSIGNED NULL,
                ADD UNIQUE KEY notification_events_announcement_kind_unique (announcement_id, kind)
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD CONSTRAINT notification_events_announcement_foreign FOREIGN KEY (announcement_id) REFERENCES announcements (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                    OR (BINARY kind IN ('calendar_event', 'calendar_scope_removed') AND BINARY source_module = 'calendar')
                    OR (BINARY kind IN ('attendance_adjusted', 'attendance_auto_closed', 'attendance_missing_checkin') AND BINARY source_module = 'attendance')
                    OR (BINARY kind IN ('attendance_export_ready', 'attendance_export_failed') AND BINARY source_module = 'attendance')
                    OR (BINARY kind IN ('announcement_published', 'announcement_withdrawn') AND BINARY source_module = 'announcements')
                ),
                DROP CONSTRAINT chk_notification_events_department,
                ADD CONSTRAINT chk_notification_events_department CHECK (
                    (BINARY kind IN ('calendar_event', 'calendar_scope_removed', 'announcement_published', 'announcement_withdrawn')) = (department_id IS NULL)
                ),
                ADD CONSTRAINT chk_notification_events_announcement_reference CHECK (
                    (BINARY kind IN ('announcement_published', 'announcement_withdrawn')) = (announcement_id IS NOT NULL)
                    AND (BINARY kind NOT IN ('announcement_published', 'announcement_withdrawn') OR BINARY state = 'open')
                )
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: any announcement, recipient or announcement notice keeps this schema; nothing is deleted.
        if (DB::table('announcements')->exists() || DB::table('announcement_recipients')->exists()
            || DB::table('notification_events')->whereIn('kind', ['announcement_published', 'announcement_withdrawn'])->exists()
            || DB::table('notification_events')->where('source_module', 'announcements')->exists()
            || DB::table('notification_events')->whereNotNull('announcement_id')->exists()) {
            throw new RuntimeException(self::HISTORY);
        }
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP CONSTRAINT chk_notification_events_announcement_reference,
                DROP CONSTRAINT chk_notification_events_department,
                ADD CONSTRAINT chk_notification_events_department CHECK (
                    (BINARY kind IN ('calendar_event', 'calendar_scope_removed')) = (department_id IS NULL)
                ),
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                    OR (BINARY kind IN ('calendar_event', 'calendar_scope_removed') AND BINARY source_module = 'calendar')
                    OR (BINARY kind IN ('attendance_adjusted', 'attendance_auto_closed', 'attendance_missing_checkin') AND BINARY source_module = 'attendance')
                    OR (BINARY kind IN ('attendance_export_ready', 'attendance_export_failed') AND BINARY source_module = 'attendance')
                ),
                DROP FOREIGN KEY notification_events_announcement_foreign
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP INDEX notification_events_announcement_kind_unique,
                DROP COLUMN announcement_id
            SQL);
        DB::statement('DROP TABLE announcement_recipients');
        DB::statement('DROP TABLE announcements');
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
