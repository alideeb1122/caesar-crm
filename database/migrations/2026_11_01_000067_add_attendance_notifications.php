<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ATT2 notices (D-278): attendance notices reuse the shared event and inbox tables. An attendance_adjusted event references
     * its immutable HR adjustment and an attendance_auto_closed event its server_auto clock_out movement, each through a composite
     * key that also fixes the subject user and the historical department, so a notice can never name another person, department
     * or movement type. Every reference column is all-or-none for its kind (no NULL escapes a composite key), at most one event
     * exists per source row, and the events stay open: reading is per recipient (read_at). Every earlier kind, reference,
     * state, resolution and department check stays exactly as it was. The source keys and the new columns' indexes are
     * materialized before their foreign keys, and nothing references a session status or version.
     */
    private const HISTORY = 'Refusing rollback of attendance notifications with attendance history.';

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement('ALTER TABLE attendance_adjustments ADD UNIQUE KEY attendance_adjustments_notice_unique (id, user_id, department_id)');
        DB::statement('ALTER TABLE attendance_events ADD UNIQUE KEY attendance_events_notice_unique (id, user_id, department_id, event_type, source)');
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD COLUMN attendance_user_id BIGINT UNSIGNED NULL,
                ADD COLUMN attendance_adjustment_id BIGINT UNSIGNED NULL,
                ADD COLUMN attendance_event_id BIGINT UNSIGNED NULL,
                ADD COLUMN attendance_event_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                ADD COLUMN attendance_event_source VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                ADD UNIQUE KEY notification_events_attendance_adjustment_unique (attendance_adjustment_id),
                ADD UNIQUE KEY notification_events_attendance_event_unique (attendance_event_id),
                ADD KEY notification_events_attendance_adjustment_index (attendance_adjustment_id, attendance_user_id, department_id),
                ADD KEY notification_events_attendance_event_index (attendance_event_id, attendance_user_id, department_id, attendance_event_type, attendance_event_source)
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD CONSTRAINT notification_events_attendance_adjustment_foreign FOREIGN KEY (attendance_adjustment_id, attendance_user_id, department_id)
                    REFERENCES attendance_adjustments (id, user_id, department_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT notification_events_attendance_event_foreign FOREIGN KEY (attendance_event_id, attendance_user_id, department_id, attendance_event_type, attendance_event_source)
                    REFERENCES attendance_events (id, user_id, department_id, event_type, source) ON DELETE RESTRICT ON UPDATE RESTRICT,
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                    OR (BINARY kind IN ('calendar_event', 'calendar_scope_removed') AND BINARY source_module = 'calendar')
                    OR (BINARY kind IN ('attendance_adjusted', 'attendance_auto_closed') AND BINARY source_module = 'attendance')
                ),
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
                ADD CONSTRAINT chk_notification_events_attendance_state CHECK (BINARY kind NOT IN ('attendance_adjusted', 'attendance_auto_closed') OR BINARY state = 'open')
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: attendance history or a delivered notice keeps this schema; nothing is deleted or rewritten.
        if (DB::table('notification_events')->whereIn('kind', ['attendance_adjusted', 'attendance_auto_closed'])->exists()
            || DB::table('notification_events')->where('source_module', 'attendance')->exists()
            || DB::table('notification_events')->whereNotNull('attendance_user_id')->exists()
            || DB::table('attendance_adjustments')->exists()
            || DB::table('attendance_events')->exists()) {
            throw new RuntimeException(self::HISTORY);
        }
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP CONSTRAINT chk_notification_events_attendance_state,
                DROP CONSTRAINT chk_notification_events_attendance_reference,
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                    OR (BINARY kind IN ('calendar_event', 'calendar_scope_removed') AND BINARY source_module = 'calendar')
                ),
                DROP FOREIGN KEY notification_events_attendance_event_foreign,
                DROP FOREIGN KEY notification_events_attendance_adjustment_foreign
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP INDEX notification_events_attendance_event_index,
                DROP INDEX notification_events_attendance_adjustment_index,
                DROP INDEX notification_events_attendance_event_unique,
                DROP INDEX notification_events_attendance_adjustment_unique,
                DROP COLUMN attendance_event_source,
                DROP COLUMN attendance_event_type,
                DROP COLUMN attendance_event_id,
                DROP COLUMN attendance_adjustment_id,
                DROP COLUMN attendance_user_id
            SQL);
        DB::statement('ALTER TABLE attendance_events DROP INDEX attendance_events_notice_unique');
        DB::statement('ALTER TABLE attendance_adjustments DROP INDEX attendance_adjustments_notice_unique');
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
