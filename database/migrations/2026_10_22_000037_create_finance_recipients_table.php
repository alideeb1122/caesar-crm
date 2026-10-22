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
        // Recipient snapshot taken when the notification is created (D-156); the address shape matches finance_routes.
        // Each recipient has its own state, so the aggregate partial state is never stored as one recipient's success.
        // unknown keeps an uncertain SMTP outcome for reconciliation instead of forcing failure or delivery.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_recipients (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                finance_notification_id BIGINT UNSIGNED NOT NULL,
                email_snapshot VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                delivery_status VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                delivered_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_recipients_notification_email_unique (finance_notification_id, email_snapshot),
                KEY finance_recipients_notification_status_index (finance_notification_id, delivery_status),
                CONSTRAINT finance_recipients_notification_foreign FOREIGN KEY (finance_notification_id) REFERENCES finance_notifications (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_recipients_email CHECK (
                    CHAR_LENGTH(email_snapshot) BETWEEN 3 AND 254
                    AND BINARY email_snapshot = BINARY LOWER(email_snapshot)
                    AND BINARY email_snapshot NOT REGEXP '[[:space:][:cntrl:]]'
                    AND BINARY email_snapshot REGEXP '^[^@[:space:][:cntrl:]]+@[^@[:space:][:cntrl:]]+$'
                ),
                CONSTRAINT chk_finance_recipients_status CHECK (
                    BINARY delivery_status IN ('queued', 'processing', 'retry_wait', 'delivered', 'failed_attention', 'unknown')
                ),
                CONSTRAINT chk_finance_recipients_delivery CHECK ((BINARY delivery_status = 'delivered') = (delivered_at IS NOT NULL))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('finance_recipients')->exists()) {
            throw new RuntimeException('Refusing rollback of populated finance recipients.');
        }
        Schema::drop('finance_recipients');
    }
};
