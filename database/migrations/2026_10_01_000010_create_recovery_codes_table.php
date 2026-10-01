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
            CREATE TABLE recovery_codes (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                set_version INT UNSIGNED NOT NULL,
                code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                created_at DATETIME(6) NOT NULL,
                used_at DATETIME(6) NULL,
                revoked_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY recovery_code_set_hash_unique (user_id, set_version, code_hash),
                KEY recovery_codes_available_index (user_id, set_version, used_at, revoked_at),
                CONSTRAINT recovery_codes_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_recovery_codes_version CHECK (set_version > 0),
                CONSTRAINT chk_recovery_codes_hash CHECK (code_hash REGEXP '^[0-9a-f]{64}$')
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('recovery_codes')->exists()) {
            throw new RuntimeException('Refusing rollback of populated recovery codes.');
        }
        Schema::drop('recovery_codes');
    }
};
