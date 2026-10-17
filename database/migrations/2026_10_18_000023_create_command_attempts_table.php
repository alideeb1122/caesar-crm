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
        // Shared idempotency ledger (D-167): command and result namespaces stay open to every module.
        // Only a keyed payload digest is kept, never the submitted body.
        DB::statement(<<<'SQL'
            CREATE TABLE command_attempts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                actor_user_id BIGINT UNSIGNED NOT NULL,
                command_type VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                scope_key VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                idempotency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                result_kind VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL,
                result_id BIGINT UNSIGNED NULL,
                created_at DATETIME(6) NOT NULL,
                completed_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY command_attempts_actor_command_scope_key_unique (actor_user_id, command_type, scope_key, idempotency_key),
                KEY command_attempts_actor_created_id_index (actor_user_id, created_at, id),
                CONSTRAINT command_attempts_actor_foreign FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_command_attempts_command_type CHECK (BINARY command_type REGEXP '^[a-z][a-z0-9_.:-]*$' AND LOCATE(CHAR(10), command_type) = 0),
                CONSTRAINT chk_command_attempts_scope_key CHECK (BINARY scope_key REGEXP '^[a-z0-9][a-z0-9_.:-]*$' AND LOCATE(CHAR(10), scope_key) = 0),
                CONSTRAINT chk_command_attempts_idempotency_key CHECK (BINARY idempotency_key REGEXP '^[A-Za-z0-9-]{16,64}$' AND LOCATE(CHAR(10), idempotency_key) = 0),
                CONSTRAINT chk_command_attempts_payload_hash CHECK (BINARY payload_hash REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_command_attempts_state CHECK (
                    (BINARY state = 'processing' AND result_kind IS NULL AND result_id IS NULL AND completed_at IS NULL)
                    OR (BINARY state = 'completed' AND result_kind IS NOT NULL AND result_id IS NOT NULL AND completed_at IS NOT NULL
                        AND result_id > 0 AND BINARY result_kind REGEXP '^[a-z][a-z0-9_]*$' AND LOCATE(CHAR(10), result_kind) = 0)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('command_attempts')->exists()) {
            throw new RuntimeException('Refusing rollback of populated command attempts.');
        }
        Schema::drop('command_attempts');
    }
};
