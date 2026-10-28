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
        // S-07-S1-T: one explicit reservations head release per unscanned air ticket test file, bound to the exact bytes
        // released, like visa_attachment_test_releases. It is not a scan result: the file stays pending_scan, and the release
        // counts only on Staging with the reservations exception enabled. The ticket/file pair references
        // reservation_attachments_ticket_id_index (air_ticket_id, id), so a release can never name another ticket's or a
        // ground order's file. Ground transport files have no release.
        DB::statement(<<<'SQL'
            CREATE TABLE ticket_attachment_test_releases (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                reservation_attachment_id BIGINT UNSIGNED NOT NULL,
                air_ticket_id BIGINT UNSIGNED NOT NULL,
                sha256_snapshot CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                released_by_user_id BIGINT UNSIGNED NOT NULL,
                released_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY ticket_attachment_test_releases_attachment_unique (reservation_attachment_id),
                KEY ticket_attachment_test_releases_ticket_index (air_ticket_id, reservation_attachment_id),
                KEY ticket_attachment_test_releases_released_by_index (released_by_user_id),
                CONSTRAINT ticket_attachment_test_releases_attachment_foreign FOREIGN KEY (reservation_attachment_id) REFERENCES reservation_attachments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT ticket_attachment_test_releases_ticket_file_foreign FOREIGN KEY (air_ticket_id, reservation_attachment_id) REFERENCES reservation_attachments (air_ticket_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT ticket_attachment_test_releases_released_by_foreign FOREIGN KEY (released_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_ticket_attachment_test_releases_sha256 CHECK (BINARY sha256_snapshot REGEXP '^[0-9a-f]{64}$')
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // Checked before any DDL: a release row is the only record of who allowed an unscanned file and for which bytes.
        if (DB::table('ticket_attachment_test_releases')->exists()) {
            throw new RuntimeException('Refusing rollback of populated ticket attachment test releases.');
        }
        Schema::drop('ticket_attachment_test_releases');
    }
};
