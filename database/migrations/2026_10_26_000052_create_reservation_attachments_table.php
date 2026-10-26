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
        // Air ticket file metadata only; bytes live on the private reservation_attachments disk. Ground transport files
        // join when their table exists, so there is no polymorphic owner. The scan columns follow the visa metadata model
        // for a future real scanner; creation writes only pending_scan. The 1-10 files per ticket rule is a service invariant.
        DB::statement(<<<'SQL'
            CREATE TABLE reservation_attachments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                air_ticket_id BIGINT UNSIGNED NOT NULL,
                storage_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                safe_name VARCHAR(255) NOT NULL,
                mime_type VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                size_bytes INT UNSIGNED NOT NULL,
                sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                scan_status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                uploaded_by_user_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                scanned_at DATETIME(6) NULL,
                available_at DATETIME(6) NULL,
                removed_at DATETIME(6) NULL,
                removed_by_user_id BIGINT UNSIGNED NULL,
                PRIMARY KEY (id),
                UNIQUE KEY reservation_attachments_storage_key_unique (storage_key),
                KEY reservation_attachments_ticket_id_index (air_ticket_id, id),
                KEY reservation_attachments_uploaded_by_index (uploaded_by_user_id),
                KEY reservation_attachments_removed_by_index (removed_by_user_id),
                CONSTRAINT reservation_attachments_ticket_foreign FOREIGN KEY (air_ticket_id) REFERENCES air_tickets (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT reservation_attachments_uploaded_by_foreign FOREIGN KEY (uploaded_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT reservation_attachments_removed_by_foreign FOREIGN KEY (removed_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_reservation_attachments_storage_key CHECK (BINARY storage_key REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_reservation_attachments_original_name CHECK (CHAR_LENGTH(TRIM(original_name)) > 0 AND LOCATE(CHAR(10), original_name) = 0),
                CONSTRAINT chk_reservation_attachments_safe_name CHECK (CHAR_LENGTH(TRIM(safe_name)) > 0 AND LOCATE(CHAR(10), safe_name) = 0),
                CONSTRAINT chk_reservation_attachments_mime_type CHECK (BINARY mime_type IN ('image/jpeg', 'image/png', 'image/webp', 'application/pdf')),
                CONSTRAINT chk_reservation_attachments_size CHECK (size_bytes BETWEEN 1 AND 10485760),
                CONSTRAINT chk_reservation_attachments_sha256 CHECK (BINARY sha256 REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_reservation_attachments_scan_status CHECK (BINARY scan_status IN ('pending_scan', 'quarantined', 'available', 'removed')),
                CONSTRAINT chk_reservation_attachments_scan_times CHECK (
                    (BINARY scan_status = 'pending_scan' AND scanned_at IS NULL AND available_at IS NULL)
                    OR (BINARY scan_status = 'available' AND scanned_at IS NOT NULL AND available_at IS NOT NULL AND available_at >= scanned_at)
                    OR BINARY scan_status IN ('quarantined', 'removed')
                ),
                CONSTRAINT chk_reservation_attachments_removal CHECK (
                    (removed_at IS NULL AND removed_by_user_id IS NULL AND BINARY scan_status <> 'removed')
                    OR (removed_at IS NOT NULL AND removed_by_user_id IS NOT NULL AND BINARY scan_status = 'removed' AND removed_at >= created_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('reservation_attachments')->exists()) {
            throw new RuntimeException('Refusing rollback of populated reservation attachments.');
        }
        Schema::drop('reservation_attachments');
    }
};
