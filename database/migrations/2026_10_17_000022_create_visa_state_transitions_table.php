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
        // Only the initial transition has no previous status and it can only produce submitted (D-155).
        // event_type and source_kind stay open identifiers; the command reference lands with command_attempts.
        DB::statement(<<<'SQL'
            CREATE TABLE visa_state_transitions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                visa_request_id BIGINT UNSIGNED NOT NULL,
                from_status VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
                to_status VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                event_type VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                source_kind VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
                source_id BIGINT UNSIGNED NULL,
                actor_user_id BIGINT UNSIGNED NOT NULL,
                actor_role_snapshot VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                reason TEXT NULL,
                occurred_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                KEY visa_state_transitions_request_occurred_id_index (visa_request_id, occurred_at, id),
                KEY visa_state_transitions_actor_index (actor_user_id),
                CONSTRAINT visa_state_transitions_request_foreign FOREIGN KEY (visa_request_id) REFERENCES visa_requests (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_state_transitions_actor_foreign FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_visa_state_transitions_to_status CHECK (BINARY to_status IN ('submitted', 'under_review', 'issued', 'rejected', 'rejected_non_refundable', 'cancelled')),
                CONSTRAINT chk_visa_state_transitions_path CHECK (
                    (from_status IS NULL AND BINARY to_status = 'submitted')
                    OR (from_status IS NOT NULL
                        AND BINARY from_status IN ('submitted', 'under_review', 'issued', 'rejected', 'rejected_non_refundable', 'cancelled')
                        AND BINARY from_status <> BINARY to_status)
                ),
                CONSTRAINT chk_visa_state_transitions_event_type CHECK (BINARY event_type REGEXP '^[a-z][a-z0-9_]*([.][a-z][a-z0-9_]*)*$' AND LOCATE(CHAR(10), event_type) = 0),
                CONSTRAINT chk_visa_state_transitions_source CHECK (
                    (source_kind IS NULL AND source_id IS NULL)
                    OR (source_kind IS NOT NULL AND source_id IS NOT NULL AND source_id > 0
                        AND BINARY source_kind REGEXP '^[a-z][a-z0-9_]*$' AND LOCATE(CHAR(10), source_kind) = 0)
                ),
                CONSTRAINT chk_visa_state_transitions_actor_role CHECK (BINARY actor_role_snapshot IN ('employee', 'department_head', 'hr', 'owner')),
                CONSTRAINT chk_visa_state_transitions_reason CHECK (reason IS NULL OR CHAR_LENGTH(TRIM(reason)) > 0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_state_transitions')->exists()) {
            throw new RuntimeException('Refusing rollback of populated visa state transitions.');
        }
        Schema::drop('visa_state_transitions');
    }
};
