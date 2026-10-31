<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * CAL2a (D-264, D-267, D-268, D-269): calendar notices reuse the shared event and inbox tables. Each event references the
     * immutable revision that caused it, at most one event per revision and kind, always from the calendar module and never
     * resolved, because reading is per recipient (read_at). A calendar event has no origin department, so department_id
     * becomes NULL for the two calendar kinds only; finance and ground reminder events still require their department. Every
     * earlier kind, reference, state and resolution check stays exactly as it was. The department foreign key is dropped and
     * recreated unchanged around the NULL change, and the new column and its unique key are materialized before its foreign key.
     */
    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement('ALTER TABLE notification_events DROP FOREIGN KEY notification_events_department_foreign');
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                MODIFY department_id BIGINT UNSIGNED NULL,
                ADD COLUMN calendar_event_revision_id BIGINT UNSIGNED NULL AFTER ground_trip_reminder_id,
                ADD UNIQUE KEY notification_events_calendar_revision_kind_unique (calendar_event_revision_id, kind)
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD CONSTRAINT notification_events_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT notification_events_calendar_revision_foreign FOREIGN KEY (calendar_event_revision_id) REFERENCES calendar_event_revisions (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                    OR (BINARY kind IN ('calendar_event', 'calendar_scope_removed') AND BINARY source_module = 'calendar')
                ),
                ADD CONSTRAINT chk_notification_events_calendar_reference CHECK (
                    (BINARY kind IN ('calendar_event', 'calendar_scope_removed')) = (calendar_event_revision_id IS NOT NULL)
                ),
                ADD CONSTRAINT chk_notification_events_calendar_state CHECK (BINARY kind NOT IN ('calendar_event', 'calendar_scope_removed') OR BINARY state = 'open'),
                ADD CONSTRAINT chk_notification_events_department CHECK (
                    (BINARY kind IN ('calendar_event', 'calendar_scope_removed')) = (department_id IS NULL)
                )
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: a calendar notice or a department-less event cannot fit the earlier schema; refuse instead
        // of deleting or rewriting delivered notices.
        if (DB::table('notification_events')->whereIn('kind', ['calendar_event', 'calendar_scope_removed'])->exists()
            || DB::table('notification_events')->where('source_module', 'calendar')->exists()
            || DB::table('notification_events')->whereNotNull('calendar_event_revision_id')->exists()
            || DB::table('notification_events')->whereNull('department_id')->exists()) {
            throw new RuntimeException('Refusing rollback of populated calendar notifications.');
        }
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP CONSTRAINT chk_notification_events_department,
                DROP CONSTRAINT chk_notification_events_calendar_state,
                DROP CONSTRAINT chk_notification_events_calendar_reference,
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                ),
                DROP FOREIGN KEY notification_events_calendar_revision_foreign,
                DROP FOREIGN KEY notification_events_department_foreign
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP INDEX notification_events_calendar_revision_kind_unique,
                DROP COLUMN calendar_event_revision_id,
                MODIFY department_id BIGINT UNSIGNED NOT NULL
            SQL);
        DB::statement('ALTER TABLE notification_events ADD CONSTRAINT notification_events_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT');
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
