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
            CREATE TABLE user_sessions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                session_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                device_key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                device_name VARCHAR(100) NOT NULL,
                user_agent_summary VARCHAR(255) NOT NULL,
                ip_address VARCHAR(45) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                created_at DATETIME(6) NOT NULL,
                last_activity_at DATETIME(6) NOT NULL,
                idle_expires_at DATETIME(6) NOT NULL,
                absolute_expires_at DATETIME(6) NOT NULL,
                revoked_at DATETIME(6) NULL,
                revoked_by_user_id BIGINT UNSIGNED NULL,
                revocation_reason VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
                PRIMARY KEY (id),
                UNIQUE KEY user_sessions_session_hash_unique (session_hash),
                KEY user_sessions_active_index (user_id, revoked_at, absolute_expires_at, id),
                KEY user_sessions_revoked_by_index (revoked_by_user_id),
                CONSTRAINT sessions_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT sessions_revoker_foreign FOREIGN KEY (revoked_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_sessions_hash CHECK (session_hash REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_sessions_device_hash CHECK (device_key_hash REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_sessions_device_name CHECK (CHAR_LENGTH(TRIM(device_name)) > 0),
                CONSTRAINT chk_sessions_agent CHECK (CHAR_LENGTH(TRIM(user_agent_summary)) > 0),
                CONSTRAINT chk_sessions_ip CHECK (CHAR_LENGTH(TRIM(ip_address)) > 0),
                CONSTRAINT chk_sessions_activity CHECK (last_activity_at >= created_at),
                CONSTRAINT chk_sessions_absolute CHECK (absolute_expires_at > created_at AND absolute_expires_at <= created_at + INTERVAL 12 HOUR),
                CONSTRAINT chk_sessions_idle CHECK (idle_expires_at > last_activity_at AND idle_expires_at <= last_activity_at + INTERVAL 3600 SECOND AND idle_expires_at <= absolute_expires_at),
                CONSTRAINT chk_sessions_revoked_time CHECK (revoked_at IS NULL OR revoked_at >= created_at),
                CONSTRAINT chk_sessions_revocation_pair CHECK ((revoked_at IS NULL) = (revocation_reason IS NULL)),
                CONSTRAINT chk_sessions_revoker CHECK (revoked_by_user_id IS NULL OR revoked_at IS NOT NULL),
                CONSTRAINT chk_sessions_reason CHECK (revocation_reason IS NULL OR revocation_reason IN ('logout', 'user_revoked', 'admin_revoked', 'password_changed', 'password_reset', 'role_changed', 'department_changed', 'status_changed', 'totp_reset')),
                CONSTRAINT chk_sessions_self_revocation CHECK (revocation_reason IS NULL OR revocation_reason NOT IN ('logout', 'user_revoked') OR (revoked_by_user_id IS NOT NULL AND revoked_by_user_id = user_id)),
                CONSTRAINT chk_sessions_admin_revocation CHECK (revocation_reason IS NULL OR revocation_reason <> 'admin_revoked' OR (revoked_by_user_id IS NOT NULL AND revoked_by_user_id <> user_id))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('user_sessions')->exists()) {
            throw new RuntimeException('Refusing rollback of populated user sessions.');
        }
        Schema::drop('user_sessions');
    }
};
