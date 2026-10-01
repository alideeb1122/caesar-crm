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
            CREATE TABLE users (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                account_code VARCHAR(24) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                display_name_ar VARCHAR(160) NOT NULL,
                display_name_en VARCHAR(160) NOT NULL,
                recovery_email VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
                recovery_email_verified_at DATETIME(6) NULL,
                password_hash VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
                must_change_password TINYINT(1) NOT NULL,
                temporary_password_expires_at DATETIME(6) NULL,
                current_department_id BIGINT UNSIGNED NULL,
                current_role_id BIGINT UNSIGNED NOT NULL,
                preferred_locale CHAR(2) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'ar',
                status VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                failed_login_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                locked_until DATETIME(6) NULL,
                password_changed_at DATETIME(6) NULL,
                created_by_user_id BIGINT UNSIGNED NULL,
                previous_user_id BIGINT UNSIGNED NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY users_account_code_unique (account_code),
                UNIQUE KEY users_recovery_email_unique (recovery_email),
                KEY users_department_role_status_id_index (current_department_id, current_role_id, status, id),
                KEY users_role_status_index (current_role_id, status),
                KEY users_created_by_user_id_index (created_by_user_id),
                KEY users_previous_user_id_index (previous_user_id),
                CONSTRAINT users_current_department_id_foreign FOREIGN KEY (current_department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT users_current_role_id_foreign FOREIGN KEY (current_role_id) REFERENCES roles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT users_created_by_user_id_foreign FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT users_previous_user_id_foreign FOREIGN KEY (previous_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_users_account_code CHECK (CHAR_LENGTH(account_code) > 0 AND CHAR_LENGTH(account_code) = CHAR_LENGTH(TRIM(account_code)) AND BINARY account_code = BINARY UPPER(account_code)),
                CONSTRAINT chk_users_display_name_ar CHECK (CHAR_LENGTH(TRIM(display_name_ar)) > 0),
                CONSTRAINT chk_users_display_name_en CHECK (CHAR_LENGTH(TRIM(display_name_en)) > 0),
                CONSTRAINT chk_users_recovery_email CHECK (recovery_email IS NULL OR (CHAR_LENGTH(recovery_email) > 0 AND BINARY recovery_email = BINARY LOWER(recovery_email) AND CHAR_LENGTH(recovery_email) = CHAR_LENGTH(TRIM(recovery_email)))),
                CONSTRAINT chk_users_email_verified_requires_email CHECK (recovery_email_verified_at IS NULL OR recovery_email IS NOT NULL),
                CONSTRAINT chk_users_password_hash CHECK (password_hash IS NULL OR CHAR_LENGTH(TRIM(password_hash)) > 0),
                CONSTRAINT chk_users_must_change_password CHECK (must_change_password IN (0, 1)),
                CONSTRAINT chk_users_preferred_locale CHECK (preferred_locale IN ('ar', 'en')),
                CONSTRAINT chk_users_status CHECK (BINARY status IN ('pending_first_login', 'active', 'suspended', 'terminated')),
                CONSTRAINT chk_users_terminated_credentials_cleared CHECK (status <> 'terminated' OR (password_hash IS NULL AND recovery_email IS NULL))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
