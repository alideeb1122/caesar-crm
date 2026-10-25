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
        // Name lengths follow the reservations source (VARCHAR 190). Suppliers are managed in the CRM; nothing is seeded.
        DB::statement(<<<'SQL'
            CREATE TABLE reservation_suppliers (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                name_ar VARCHAR(190) NOT NULL,
                name_en VARCHAR(190) NULL,
                normalized_name VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                status VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY reservation_suppliers_normalized_name_unique (normalized_name),
                KEY reservation_suppliers_status_name_id_index (status, normalized_name, id),
                CONSTRAINT chk_reservation_suppliers_status CHECK (BINARY status IN ('active', 'inactive')),
                CONSTRAINT chk_reservation_suppliers_name_ar CHECK (CHAR_LENGTH(TRIM(name_ar)) > 0),
                CONSTRAINT chk_reservation_suppliers_name_en CHECK (name_en IS NULL OR CHAR_LENGTH(TRIM(name_en)) > 0),
                CONSTRAINT chk_reservation_suppliers_normalized_name CHECK (CHAR_LENGTH(normalized_name) > 0 AND BINARY normalized_name = BINARY TRIM(normalized_name))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('reservation_suppliers')->exists()) {
            throw new RuntimeException('Refusing rollback of populated reservation suppliers.');
        }
        Schema::drop('reservation_suppliers');
    }
};
