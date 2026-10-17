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
        // Unique positions 1-20 cap the list; the minimum of one traveler is enforced by the create service (D-139).
        DB::statement(<<<'SQL'
            CREATE TABLE visa_travelers (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                visa_request_id BIGINT UNSIGNED NOT NULL,
                passport_number VARCHAR(80) NOT NULL,
                normalized_passport_number VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                display_order TINYINT UNSIGNED NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY visa_travelers_request_passport_unique (visa_request_id, normalized_passport_number),
                UNIQUE KEY visa_travelers_request_order_unique (visa_request_id, display_order),
                KEY visa_travelers_passport_request_index (normalized_passport_number, visa_request_id),
                CONSTRAINT visa_travelers_request_foreign FOREIGN KEY (visa_request_id) REFERENCES visa_requests (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_visa_travelers_passport_number CHECK (CHAR_LENGTH(TRIM(passport_number)) > 0),
                CONSTRAINT chk_visa_travelers_normalized_passport CHECK (BINARY normalized_passport_number REGEXP '^[A-Z0-9]{1,80}$' AND LOCATE(CHAR(10), normalized_passport_number) = 0),
                CONSTRAINT chk_visa_travelers_display_order CHECK (display_order BETWEEN 1 AND 20)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_travelers')->exists()) {
            throw new RuntimeException('Refusing rollback of populated visa travelers.');
        }
        Schema::drop('visa_travelers');
    }
};
