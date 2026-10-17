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
        // Hash and expiry stay NULL together until the send-time mint; used and revoked may coexist as history.
        DB::statement(<<<'SQL'
            CREATE TABLE password_reset_tokens (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                expires_at DATETIME(6) NULL,
                used_at DATETIME(6) NULL,
                revoked_at DATETIME(6) NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY password_reset_token_hash_unique (token_hash),
                KEY password_reset_tokens_user_index (user_id, created_at),
                CONSTRAINT password_reset_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_password_reset_token CHECK ((token_hash IS NULL) = (expires_at IS NULL)),
                CONSTRAINT chk_password_reset_hash CHECK (token_hash IS NULL OR token_hash REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_password_reset_expiry CHECK (expires_at IS NULL OR expires_at > created_at),
                CONSTRAINT chk_password_reset_used CHECK (used_at IS NULL OR (token_hash IS NOT NULL AND used_at >= created_at AND used_at <= expires_at)),
                CONSTRAINT chk_password_reset_revoked CHECK (revoked_at IS NULL OR revoked_at >= created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('password_reset_tokens')->exists()) {
            throw new RuntimeException('Refusing rollback of populated password reset tokens.');
        }
        Schema::drop('password_reset_tokens');
    }
};
