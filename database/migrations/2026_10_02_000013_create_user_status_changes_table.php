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
        DB::statement(<<<'SQL'
            CREATE TABLE user_status_changes (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                from_status VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                to_status VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                reason VARCHAR(1000) NULL,
                changed_by_user_id BIGINT UNSIGNED NOT NULL,
                effective_at DATETIME(6) NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                KEY user_status_changes_user_index (user_id, effective_at, id),
                KEY user_status_changes_actor_index (changed_by_user_id),
                CONSTRAINT status_changes_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT status_changes_actor_foreign FOREIGN KEY (changed_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_status_changes_from CHECK (BINARY from_status IN ('pending_first_login', 'active', 'suspended', 'terminated')),
                CONSTRAINT chk_status_changes_to CHECK (BINARY to_status IN ('pending_first_login', 'active', 'suspended', 'terminated')),
                CONSTRAINT chk_status_changes_noop CHECK (from_status <> to_status),
                CONSTRAINT chk_status_changes_time CHECK (effective_at <= created_at),
                CONSTRAINT chk_status_changes_reason CHECK (reason IS NULL OR CHAR_LENGTH(TRIM(reason)) > 0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('user_status_changes')->exists()) {
            throw new RuntimeException('Refusing rollback of populated user status changes.');
        }
        Schema::drop('user_status_changes');
    }
};
