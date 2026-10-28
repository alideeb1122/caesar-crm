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
        // One scheduled pre-trip reminder per ground order version (D-054, D-258). The version, trip instant and offset are frozen
        // copies of the order when planned, and the due instant is derived from them exactly, so a later order change cannot move
        // an existing reminder: the reminder service cancels it and plans the new version instead. event_key is fixed by the order
        // and version alone, so it can never be rewritten into another reminder's identity. The emitted shared event references
        // this row, never the other way round, so there is no foreign-key cycle. The order row carries no reminder state.
        DB::statement(<<<'SQL'
            CREATE TABLE ground_trip_reminders (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                ground_transport_order_id BIGINT UNSIGNED NOT NULL,
                order_version BIGINT UNSIGNED NOT NULL,
                trip_at_utc DATETIME(6) NOT NULL,
                offset_hours TINYINT UNSIGNED NOT NULL,
                due_at_utc DATETIME(6) NULL,
                event_key VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                cancel_reason VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
                created_at DATETIME(6) NOT NULL,
                notified_at DATETIME(6) NULL,
                cancelled_at DATETIME(6) NULL,
                last_checked_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY ground_trip_reminders_order_version_unique (ground_transport_order_id, order_version),
                UNIQUE KEY ground_trip_reminders_event_key_unique (event_key),
                KEY ground_trip_reminders_due_index (status, due_at_utc, id),
                CONSTRAINT ground_trip_reminders_order_foreign FOREIGN KEY (ground_transport_order_id) REFERENCES ground_transport_orders (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_ground_trip_reminders_version CHECK (order_version >= 1),
                CONSTRAINT chk_ground_trip_reminders_offset CHECK (offset_hours IN (12, 24)),
                CONSTRAINT chk_ground_trip_reminders_due CHECK (
                    (due_at_utc IS NOT NULL AND due_at_utc = trip_at_utc - INTERVAL offset_hours HOUR)
                    OR (due_at_utc IS NULL AND BINARY status = 'cancelled' AND BINARY cancel_reason = 'trip_passed'
                        AND trip_at_utc < CAST('1000-01-01 00:00:00' AS DATETIME) + INTERVAL offset_hours HOUR)
                ),
                CONSTRAINT chk_ground_trip_reminders_checked_time CHECK (last_checked_at IS NULL OR last_checked_at >= created_at),
                CONSTRAINT chk_ground_trip_reminders_event_key CHECK (
                    BINARY event_key = BINARY CONCAT('ground_trip_reminder:', ground_transport_order_id, ':v', order_version)
                ),
                CONSTRAINT chk_ground_trip_reminders_status CHECK (
                    (BINARY status = 'pending' AND cancel_reason IS NULL AND notified_at IS NULL AND cancelled_at IS NULL)
                    OR (BINARY status = 'notified' AND cancel_reason IS NULL AND notified_at IS NOT NULL AND notified_at >= created_at AND cancelled_at IS NULL)
                    OR (BINARY status = 'cancelled' AND cancel_reason IS NOT NULL AND BINARY cancel_reason IN ('superseded', 'trip_passed')
                        AND notified_at IS NULL AND cancelled_at IS NOT NULL AND cancelled_at >= created_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('ground_trip_reminders')->exists()) {
            throw new RuntimeException('Refusing rollback of populated ground trip reminders.');
        }
        Schema::drop('ground_trip_reminders');
    }
};
