<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ATT4 missing clock-in reminders (D-121, D-138, D-272). attendance_reminder_settings keeps dated, append-only HR versions
     * per employee; with no version the default 12:00 Damascus applies. A version never rewrites an earlier work date: the
     * service refuses an effective date before the current work date. attendance_missing_checkin_alerts records the one
     * reminder actually sent for a person's work date, with the department and setting it was evaluated under; a day without
     * a row is not evidence of anything. Its notice reuses the shared event and inbox tables through a composite key that also
     * fixes the subject user and department. Every earlier notification kind, reference and state check keeps its meaning.
     */
    private const HISTORY = 'Refusing rollback of attendance reminders with reminder history.';

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE attendance_reminder_settings (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                effective_from_work_date DATE NOT NULL,
                enabled TINYINT(1) NOT NULL,
                local_reminder_time TIME NULL,
                reason VARCHAR(1000) NOT NULL,
                changed_by_user_id BIGINT UNSIGNED NOT NULL,
                command_attempt_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_reminder_settings_command_unique (command_attempt_id),
                KEY attendance_reminder_settings_user_index (user_id, effective_from_work_date, id),
                KEY attendance_reminder_settings_actor_index (changed_by_user_id),
                CONSTRAINT attendance_reminder_settings_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_reminder_settings_actor_foreign FOREIGN KEY (changed_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_reminder_settings_command_foreign FOREIGN KEY (command_attempt_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_reminder_settings_enabled CHECK (enabled IN (0, 1) AND (enabled = 1) = (local_reminder_time IS NOT NULL)),
                CONSTRAINT chk_attendance_reminder_settings_time CHECK (local_reminder_time IS NULL
                    OR (local_reminder_time >= '00:00:00' AND local_reminder_time < '24:00:00' AND SECOND(local_reminder_time) = 0)),
                CONSTRAINT chk_attendance_reminder_settings_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE attendance_missing_checkin_alerts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                work_date DATE NOT NULL,
                reminder_setting_id BIGINT UNSIGNED NULL,
                due_at_utc DATETIME(6) NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_missing_checkin_alerts_day_unique (user_id, work_date),
                UNIQUE KEY attendance_missing_checkin_alerts_notice_unique (id, user_id, department_id),
                KEY attendance_missing_checkin_alerts_department_index (department_id, work_date, id),
                KEY attendance_missing_checkin_alerts_setting_index (reminder_setting_id),
                CONSTRAINT attendance_missing_checkin_alerts_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_missing_checkin_alerts_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_missing_checkin_alerts_setting_foreign FOREIGN KEY (reminder_setting_id) REFERENCES attendance_reminder_settings (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_missing_checkin_alerts_time CHECK (due_at_utc <= created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD COLUMN attendance_missing_checkin_id BIGINT UNSIGNED NULL,
                ADD UNIQUE KEY notification_events_missing_checkin_unique (attendance_missing_checkin_id),
                ADD KEY notification_events_missing_checkin_index (attendance_missing_checkin_id, attendance_user_id, department_id)
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD CONSTRAINT notification_events_missing_checkin_foreign FOREIGN KEY (attendance_missing_checkin_id, attendance_user_id, department_id)
                    REFERENCES attendance_missing_checkin_alerts (id, user_id, department_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                    OR (BINARY kind IN ('calendar_event', 'calendar_scope_removed') AND BINARY source_module = 'calendar')
                    OR (BINARY kind IN ('attendance_adjusted', 'attendance_auto_closed', 'attendance_missing_checkin') AND BINARY source_module = 'attendance')
                ),
                DROP CONSTRAINT chk_notification_events_attendance_reference,
                ADD CONSTRAINT chk_notification_events_attendance_reference CHECK (
                    (BINARY kind IN ('attendance_adjusted', 'attendance_auto_closed', 'attendance_missing_checkin')) = (attendance_user_id IS NOT NULL)
                    AND (BINARY kind = 'attendance_adjusted') = (attendance_adjustment_id IS NOT NULL)
                    AND (BINARY kind = 'attendance_auto_closed') = (attendance_event_id IS NOT NULL)
                    AND (
                        (BINARY kind = 'attendance_auto_closed' AND attendance_event_type IS NOT NULL AND BINARY attendance_event_type = 'clock_out'
                            AND attendance_event_source IS NOT NULL AND BINARY attendance_event_source = 'server_auto')
                        OR (BINARY kind <> 'attendance_auto_closed' AND attendance_event_type IS NULL AND attendance_event_source IS NULL)
                    )
                ),
                ADD CONSTRAINT chk_notification_events_missing_checkin CHECK (
                    (BINARY kind = 'attendance_missing_checkin') = (attendance_missing_checkin_id IS NOT NULL)
                    AND (BINARY kind <> 'attendance_missing_checkin' OR BINARY state = 'open')
                )
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: any setting, sent reminder or reminder notice keeps this schema; nothing is deleted.
        if (DB::table('attendance_reminder_settings')->exists() || DB::table('attendance_missing_checkin_alerts')->exists()
            || DB::table('notification_events')->where('kind', 'attendance_missing_checkin')->exists()
            || DB::table('notification_events')->whereNotNull('attendance_missing_checkin_id')->exists()) {
            throw new RuntimeException(self::HISTORY);
        }
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP CONSTRAINT chk_notification_events_missing_checkin,
                DROP CONSTRAINT chk_notification_events_attendance_reference,
                ADD CONSTRAINT chk_notification_events_attendance_reference CHECK (
                    (BINARY kind IN ('attendance_adjusted', 'attendance_auto_closed')) = (attendance_user_id IS NOT NULL)
                    AND (BINARY kind = 'attendance_adjusted') = (attendance_adjustment_id IS NOT NULL)
                    AND (BINARY kind = 'attendance_auto_closed') = (attendance_event_id IS NOT NULL)
                    AND (
                        (BINARY kind = 'attendance_auto_closed' AND attendance_event_type IS NOT NULL AND BINARY attendance_event_type = 'clock_out'
                            AND attendance_event_source IS NOT NULL AND BINARY attendance_event_source = 'server_auto')
                        OR (BINARY kind <> 'attendance_auto_closed' AND attendance_event_type IS NULL AND attendance_event_source IS NULL)
                    )
                ),
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                    OR (BINARY kind IN ('calendar_event', 'calendar_scope_removed') AND BINARY source_module = 'calendar')
                    OR (BINARY kind IN ('attendance_adjusted', 'attendance_auto_closed') AND BINARY source_module = 'attendance')
                ),
                DROP FOREIGN KEY notification_events_missing_checkin_foreign
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP INDEX notification_events_missing_checkin_index,
                DROP INDEX notification_events_missing_checkin_unique,
                DROP COLUMN attendance_missing_checkin_id
            SQL);
        DB::statement('DROP TABLE attendance_missing_checkin_alerts');
        DB::statement('DROP TABLE attendance_reminder_settings');
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
