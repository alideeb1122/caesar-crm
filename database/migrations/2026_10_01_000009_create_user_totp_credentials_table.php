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
            CREATE TABLE user_totp_credentials (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                secret_ciphertext TEXT NOT NULL,
                enrollment_expires_at DATETIME(6) NULL,
                confirmed_at DATETIME(6) NULL,
                last_used_timestep BIGINT UNSIGNED NULL,
                failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                locked_until DATETIME(6) NULL,
                recovery_set_version INT UNSIGNED NOT NULL DEFAULT 0,
                recovery_codes_acknowledged_at DATETIME(6) NULL,
                rotated_at DATETIME(6) NULL,
                disabled_at DATETIME(6) NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY totp_user_unique (user_id),
                CONSTRAINT totp_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_totp_secret CHECK (CHAR_LENGTH(TRIM(secret_ciphertext)) > 0),
                CONSTRAINT chk_totp_confirmation CHECK ((confirmed_at IS NULL) = (last_used_timestep IS NULL)),
                CONSTRAINT chk_totp_enrollment CHECK (confirmed_at IS NOT NULL OR enrollment_expires_at IS NOT NULL),
                CONSTRAINT chk_totp_attempts CHECK (failed_attempts <= 5),
                CONSTRAINT chk_totp_lock CHECK (locked_until IS NULL OR failed_attempts = 5),
                CONSTRAINT chk_totp_set_version CHECK ((confirmed_at IS NULL AND recovery_set_version = 0) OR (confirmed_at IS NOT NULL AND recovery_set_version > 0)),
                CONSTRAINT chk_totp_acknowledgement CHECK (recovery_codes_acknowledged_at IS NULL OR confirmed_at IS NOT NULL)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('user_totp_credentials')->exists()) {
            throw new RuntimeException('Refusing rollback of populated TOTP credentials.');
        }
        Schema::drop('user_totp_credentials');
    }
};
