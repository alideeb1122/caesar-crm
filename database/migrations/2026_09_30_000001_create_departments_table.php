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
            CREATE TABLE departments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                code VARCHAR(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                name_ar VARCHAR(120) NOT NULL,
                name_en VARCHAR(120) NOT NULL,
                status VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                display_order SMALLINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY departments_code_unique (code),
                KEY departments_status_display_order_id_index (status, display_order, id),
                CONSTRAINT chk_departments_code_upper CHECK (BINARY code = BINARY UPPER(code) AND CHAR_LENGTH(TRIM(code)) > 0),
                CONSTRAINT chk_departments_status CHECK (status IN ('active', 'inactive')),
                CONSTRAINT chk_departments_name_ar CHECK (CHAR_LENGTH(TRIM(name_ar)) > 0),
                CONSTRAINT chk_departments_name_en CHECK (CHAR_LENGTH(TRIM(name_en)) > 0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('departments');
    }
};
