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
        // D-254: one explicit head release per unscanned test file, bound to the exact bytes released. It is not a scan
        // result: the file stays pending_scan, and the release counts only on Staging with the exception enabled. The request/file pair
        // references visa_attachments_request_id_index (visa_request_id, id), so a release can never name another request's file.
        DB::statement(<<<'SQL'
            CREATE TABLE visa_attachment_test_releases (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                visa_attachment_id BIGINT UNSIGNED NOT NULL,
                visa_request_id BIGINT UNSIGNED NOT NULL,
                sha256_snapshot CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                released_by_user_id BIGINT UNSIGNED NOT NULL,
                released_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY visa_attachment_test_releases_attachment_unique (visa_attachment_id),
                KEY visa_attachment_test_releases_request_index (visa_request_id, visa_attachment_id),
                KEY visa_attachment_test_releases_released_by_index (released_by_user_id),
                CONSTRAINT visa_attachment_test_releases_attachment_foreign FOREIGN KEY (visa_attachment_id) REFERENCES visa_attachments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_attachment_test_releases_request_file_foreign FOREIGN KEY (visa_request_id, visa_attachment_id) REFERENCES visa_attachments (visa_request_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_attachment_test_releases_released_by_foreign FOREIGN KEY (released_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_visa_attachment_test_releases_sha256 CHECK (BINARY sha256_snapshot REGEXP '^[0-9a-f]{64}$')
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_attachment_test_releases')->exists()) {
            throw new RuntimeException('Refusing rollback of populated visa attachment test releases.');
        }
        Schema::drop('visa_attachment_test_releases');
    }
};
