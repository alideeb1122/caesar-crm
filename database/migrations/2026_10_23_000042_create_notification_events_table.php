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
        // One durable shared internal event per event_key (D-185, D-187, D-188, D-189, shared-services 05). Only the implemented
        // visa finance delivery failure is a supported kind/source; it must reference exactly one finance notification, and
        // that notification has at most one event. The open/resolved state is shared by every recipient and never derived from
        // per-user reads. A resolved finance event keeps its resolution time and attempt. These rows do not prove that the
        // resolution attempt belongs to the same notification, succeeded last, or that every required recipient was delivered:
        // the future atomic alert service owns those rules. Other modules add their own kind/source constraints when built.
        DB::statement(<<<'SQL'
            CREATE TABLE notification_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                event_key VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                kind VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                source_module VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                finance_notification_id BIGINT UNSIGNED NULL,
                state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                occurred_at DATETIME(6) NOT NULL,
                resolved_at DATETIME(6) NULL,
                resolved_by_attempt_id BIGINT UNSIGNED NULL,
                PRIMARY KEY (id),
                UNIQUE KEY notification_events_event_key_unique (event_key),
                UNIQUE KEY notification_events_finance_notification_unique (finance_notification_id),
                UNIQUE KEY notification_events_resolved_by_attempt_unique (resolved_by_attempt_id),
                KEY notification_events_state_department_index (state, department_id, occurred_at, id),
                KEY notification_events_department_index (department_id),
                CONSTRAINT notification_events_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT notification_events_finance_notification_foreign FOREIGN KEY (finance_notification_id) REFERENCES finance_notifications (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT notification_events_resolved_by_attempt_foreign FOREIGN KEY (resolved_by_attempt_id) REFERENCES finance_delivery_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_notification_events_event_key CHECK (BINARY event_key REGEXP '^[[:graph:]]+$' AND BINARY event_key NOT REGEXP '[[:cntrl:]]'),
                CONSTRAINT chk_notification_events_kind_source CHECK (BINARY kind = 'finance_delivery_failed' AND BINARY source_module = 'visa'),
                CONSTRAINT chk_notification_events_finance_reference CHECK ((BINARY kind = 'finance_delivery_failed') = (finance_notification_id IS NOT NULL)),
                CONSTRAINT chk_notification_events_state CHECK (
                    (BINARY state = 'open' AND resolved_at IS NULL AND resolved_by_attempt_id IS NULL)
                    OR (BINARY state = 'resolved' AND resolved_at IS NOT NULL AND resolved_at >= occurred_at)
                ),
                CONSTRAINT chk_notification_events_resolution_attempt CHECK (
                    (resolved_by_attempt_id IS NOT NULL) = (BINARY state = 'resolved' AND BINARY kind = 'finance_delivery_failed')
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('notification_events')->exists()) {
            throw new RuntimeException('Refusing rollback of populated notification events.');
        }
        Schema::drop('notification_events');
    }
};
