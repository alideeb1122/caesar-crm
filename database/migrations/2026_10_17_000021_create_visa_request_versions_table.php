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
        // source_kind stays an open identifier until the review paths that produce versions are implemented.
        // An empty attachment array is persistence only and never proves scan readiness (D-163).
        DB::statement(<<<'SQL'
            CREATE TABLE visa_request_versions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                visa_request_id BIGINT UNSIGNED NOT NULL,
                version_number INT UNSIGNED NOT NULL,
                approved_snapshot JSON NOT NULL,
                traveler_passports_snapshot JSON NOT NULL,
                attachment_ids_snapshot JSON NOT NULL,
                source_kind VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                source_id BIGINT UNSIGNED NULL,
                approved_by_user_id BIGINT UNSIGNED NOT NULL,
                approved_at DATETIME(6) NOT NULL,
                locked_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY visa_request_versions_request_version_unique (visa_request_id, version_number),
                KEY visa_request_versions_approved_by_index (approved_by_user_id),
                CONSTRAINT visa_request_versions_request_foreign FOREIGN KEY (visa_request_id) REFERENCES visa_requests (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_request_versions_approved_by_foreign FOREIGN KEY (approved_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_visa_request_versions_number CHECK (version_number >= 1),
                CONSTRAINT chk_visa_request_versions_approved_snapshot CHECK (JSON_VALID(approved_snapshot) AND JSON_TYPE(approved_snapshot) = 'OBJECT'),
                CONSTRAINT chk_visa_request_versions_travelers_snapshot CHECK (JSON_VALID(traveler_passports_snapshot) AND JSON_TYPE(traveler_passports_snapshot) = 'ARRAY' AND JSON_LENGTH(traveler_passports_snapshot) BETWEEN 1 AND 20),
                CONSTRAINT chk_visa_request_versions_attachments_snapshot CHECK (JSON_VALID(attachment_ids_snapshot) AND JSON_TYPE(attachment_ids_snapshot) = 'ARRAY'),
                CONSTRAINT chk_visa_request_versions_source_kind CHECK (BINARY source_kind REGEXP '^[a-z][a-z0-9_]*$' AND LOCATE(CHAR(10), source_kind) = 0),
                CONSTRAINT chk_visa_request_versions_source_id CHECK (source_id IS NULL OR source_id > 0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_request_versions')->exists()) {
            throw new RuntimeException('Refusing rollback of populated visa request versions.');
        }
        Schema::drop('visa_request_versions');
    }
};
