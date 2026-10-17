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
        // The future catalog normalizer owns canonicalization; this schema only rejects blank or padded keys.
        DB::statement(<<<'SQL'
            CREATE TABLE visa_countries (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                name_ar VARCHAR(120) NOT NULL,
                name_en VARCHAR(120) NULL,
                normalized_name VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                status VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                display_order SMALLINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY visa_countries_normalized_name_unique (normalized_name),
                KEY visa_countries_status_display_order_id_index (status, display_order, id),
                CONSTRAINT chk_visa_countries_status CHECK (BINARY status IN ('active', 'inactive')),
                CONSTRAINT chk_visa_countries_name_ar CHECK (CHAR_LENGTH(TRIM(name_ar)) > 0),
                CONSTRAINT chk_visa_countries_name_en CHECK (name_en IS NULL OR CHAR_LENGTH(TRIM(name_en)) > 0),
                CONSTRAINT chk_visa_countries_normalized_name CHECK (CHAR_LENGTH(normalized_name) > 0 AND BINARY normalized_name = BINARY TRIM(normalized_name))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_countries')->exists()) {
            throw new RuntimeException('Refusing rollback of populated visa countries.');
        }
        Schema::drop('visa_countries');
    }
};
