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
        // Filename/hash snapshot of a file sent with one finance notification (D-194); bytes stay on the private disk.
        // These keys do not prove the file belongs to the notification's request or is available: the producing transaction
        // must check both. reservation_attachment_id is added with its reviewed table, not ahead of it.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_notification_attachments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                finance_notification_id BIGINT UNSIGNED NOT NULL,
                visa_attachment_id BIGINT UNSIGNED NOT NULL,
                filename_snapshot VARCHAR(255) NOT NULL,
                sha256_snapshot CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_notification_attachments_pair_unique (finance_notification_id, visa_attachment_id),
                KEY finance_notification_attachments_visa_index (visa_attachment_id),
                CONSTRAINT finance_notification_attachments_notification_foreign FOREIGN KEY (finance_notification_id) REFERENCES finance_notifications (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_notification_attachments_visa_foreign FOREIGN KEY (visa_attachment_id) REFERENCES visa_attachments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_notification_attachments_filename CHECK (
                    CHAR_LENGTH(filename_snapshot) > 0
                    AND filename_snapshot NOT REGEXP '[[:cntrl:]]'
                    AND filename_snapshot NOT REGEXP '^[[:space:]]|[[:space:]]$'
                ),
                CONSTRAINT chk_finance_notification_attachments_sha256 CHECK (BINARY sha256_snapshot REGEXP '^[0-9a-f]{64}$')
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('finance_notification_attachments')->exists()) {
            throw new RuntimeException('Refusing rollback of populated finance notification attachments.');
        }
        Schema::drop('finance_notification_attachments');
    }
};
