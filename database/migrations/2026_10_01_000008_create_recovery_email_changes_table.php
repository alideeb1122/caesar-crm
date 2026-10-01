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
            CREATE TABLE recovery_email_changes (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                old_email VARCHAR(254) NULL,
                pending_email VARCHAR(254) NOT NULL,
                verification_token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                requested_by_user_id BIGINT UNSIGNED NOT NULL,
                reason VARCHAR(1000) NULL,
                expires_at DATETIME(6) NULL,
                verified_at DATETIME(6) NULL,
                cancelled_at DATETIME(6) NULL,
                created_at DATETIME(6) NOT NULL,
                active_user_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(verified_at IS NULL AND cancelled_at IS NULL, user_id, NULL)) STORED,
                PRIMARY KEY (id),
                UNIQUE KEY recovery_email_token_unique (verification_token_hash),
                UNIQUE KEY recovery_email_active_user_unique (active_user_id),
                KEY recovery_email_rate_index (user_id, created_at),
                CONSTRAINT recovery_email_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT recovery_email_requester_foreign FOREIGN KEY (requested_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_recovery_email_token CHECK ((verification_token_hash IS NULL) = (expires_at IS NULL)),
                CONSTRAINT chk_recovery_email_hash CHECK (verification_token_hash IS NULL OR verification_token_hash REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_recovery_email_completion CHECK (verified_at IS NULL OR (verification_token_hash IS NOT NULL AND cancelled_at IS NULL)),
                CONSTRAINT chk_recovery_email_pending CHECK (CHAR_LENGTH(pending_email) > 0 AND BINARY pending_email = BINARY LOWER(TRIM(pending_email)))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        Schema::drop('recovery_email_changes');
    }
};
