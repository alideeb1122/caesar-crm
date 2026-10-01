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
            CREATE TABLE roles (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `key` VARCHAR(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                name_ar VARCHAR(100) NOT NULL,
                name_en VARCHAR(100) NOT NULL,
                is_system TINYINT(1) NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY roles_key_unique (`key`),
                CONSTRAINT chk_roles_key CHECK (`key` IN ('employee', 'department_head', 'hr', 'owner')),
                CONSTRAINT chk_roles_name_ar CHECK (CHAR_LENGTH(TRIM(name_ar)) > 0),
                CONSTRAINT chk_roles_name_en CHECK (CHAR_LENGTH(TRIM(name_en)) > 0),
                CONSTRAINT chk_roles_is_system CHECK (is_system IN (0, 1))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('roles');
    }
};
