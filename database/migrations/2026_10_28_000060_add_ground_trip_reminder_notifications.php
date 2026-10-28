<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // The ground trip reminder is the second shared event kind (D-041, D-258): a real typed reference to its reminder row,
        // at most one event per reminder, always from the reservations module and never resolved, because following it is
        // personal. Every finance kind, source, reference, state and resolution check stays exactly as it was; only the
        // kind/source check widens to the one new exact pair. The new column and its unique key are materialized before the
        // foreign key is resolved.
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD COLUMN ground_trip_reminder_id BIGINT UNSIGNED NULL AFTER finance_notification_id,
                ADD UNIQUE KEY notification_events_ground_trip_reminder_unique (ground_trip_reminder_id)
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                ADD CONSTRAINT notification_events_ground_trip_reminder_foreign FOREIGN KEY (ground_trip_reminder_id) REFERENCES ground_trip_reminders (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (
                    (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
                    OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
                ),
                ADD CONSTRAINT chk_notification_events_reminder_reference CHECK ((BINARY kind = 'ground_trip_reminder') = (ground_trip_reminder_id IS NOT NULL)),
                ADD CONSTRAINT chk_notification_events_reminder_state CHECK (BINARY kind <> 'ground_trip_reminder' OR BINARY state = 'open')
            SQL);
        // acknowledged_at is the recipient's own "followed" mark: it is neither read_at nor a shared resolution, and it never
        // changes the event, the order, finance or any other recipient's row. The reminder service only sets it on reminder rows.
        DB::statement(<<<'SQL'
            ALTER TABLE user_notifications
                ADD COLUMN acknowledged_at DATETIME(6) NULL AFTER read_at,
                ADD KEY user_notifications_recipient_follow_index (recipient_user_id, acknowledged_at, created_at, id)
            SQL);
        DB::statement('ALTER TABLE user_notifications ADD CONSTRAINT chk_user_notifications_acknowledged_time CHECK (acknowledged_at IS NULL OR acknowledged_at >= created_at)');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // Checked before any DDL: a reminder event or a follow mark would otherwise lose its meaning.
        if (DB::table('notification_events')->whereNotNull('ground_trip_reminder_id')->exists()
            || DB::table('notification_events')->where('kind', 'ground_trip_reminder')->exists()
            || DB::table('user_notifications')->whereNotNull('acknowledged_at')->exists()) {
            throw new RuntimeException('Refusing rollback of populated ground trip reminder notifications.');
        }
        DB::statement('ALTER TABLE user_notifications DROP CONSTRAINT chk_user_notifications_acknowledged_time');
        DB::statement('ALTER TABLE user_notifications DROP INDEX user_notifications_recipient_follow_index, DROP COLUMN acknowledged_at');
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP CONSTRAINT chk_notification_events_reminder_state,
                DROP CONSTRAINT chk_notification_events_reminder_reference,
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations')),
                DROP FOREIGN KEY notification_events_ground_trip_reminder_foreign
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE notification_events
                DROP INDEX notification_events_ground_trip_reminder_unique,
                DROP COLUMN ground_trip_reminder_id
            SQL);
    }
};
