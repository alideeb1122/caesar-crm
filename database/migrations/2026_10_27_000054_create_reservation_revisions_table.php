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
        // One immutable revision per head correction of an air ticket (S-06-C1): exactly one version step, made by one completed
        // command, with the full business snapshots before and after, the changed field names and the head's reason. The ground
        // transport reference is added only when its table exists. Snapshots hold business fields, fare lines and active file
        // IDs/names, never storage keys, session or authentication material. Rows are never updated or deleted by the application.
        DB::statement(<<<'SQL'
            CREATE TABLE reservation_revisions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                air_ticket_id BIGINT UNSIGNED NOT NULL,
                command_id BIGINT UNSIGNED NOT NULL,
                from_version BIGINT UNSIGNED NOT NULL,
                to_version BIGINT UNSIGNED NOT NULL,
                before_snapshot JSON NOT NULL,
                after_snapshot JSON NOT NULL,
                changed_fields JSON NOT NULL,
                reason VARCHAR(1000) NOT NULL,
                actor_user_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY reservation_revisions_command_unique (command_id),
                UNIQUE KEY reservation_revisions_ticket_from_unique (air_ticket_id, from_version),
                UNIQUE KEY reservation_revisions_ticket_to_unique (air_ticket_id, to_version),
                KEY reservation_revisions_actor_created_index (actor_user_id, created_at, id),
                CONSTRAINT reservation_revisions_ticket_foreign FOREIGN KEY (air_ticket_id) REFERENCES air_tickets (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT reservation_revisions_command_foreign FOREIGN KEY (command_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT reservation_revisions_actor_foreign FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_reservation_revisions_versions CHECK (from_version >= 1 AND to_version = from_version + 1),
                CONSTRAINT chk_reservation_revisions_snapshots CHECK (
                    JSON_VALID(before_snapshot) AND JSON_TYPE(before_snapshot) = 'OBJECT' AND JSON_LENGTH(before_snapshot) > 0
                    AND JSON_VALID(after_snapshot) AND JSON_TYPE(after_snapshot) = 'OBJECT' AND JSON_LENGTH(after_snapshot) > 0
                ),
                CONSTRAINT chk_reservation_revisions_changed_fields CHECK (
                    JSON_VALID(changed_fields) AND JSON_TYPE(changed_fields) = 'ARRAY' AND JSON_LENGTH(changed_fields) > 0
                ),
                CONSTRAINT chk_reservation_revisions_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('reservation_revisions')->exists()) {
            throw new RuntimeException('Refusing rollback of populated reservation revisions.');
        }
        Schema::drop('reservation_revisions');
    }
};
