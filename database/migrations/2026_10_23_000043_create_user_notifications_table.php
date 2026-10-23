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
        // One durable inbox row per shared event and recipient (D-185, D-187, D-188, D-189, shared-services 05). read_at is the
        // recipient's own read state and never resolves, hides or deletes the shared event. target_path is a server-generated
        // internal relative path (no scheme, host, protocol-relative or backslash form) that grants nothing: opening it must
        // re-authorize. These rows do not prove the recipient was an active original-department head or active creator, or
        // exclude the personal Owner; the future alert service selects and deduplicates recipients.
        DB::statement(<<<'SQL'
            CREATE TABLE user_notifications (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                notification_event_id BIGINT UNSIGNED NOT NULL,
                recipient_user_id BIGINT UNSIGNED NOT NULL,
                title_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                safe_summary VARCHAR(255) NOT NULL,
                target_path VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                priority VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                read_at DATETIME(6) NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY user_notifications_event_recipient_unique (notification_event_id, recipient_user_id),
                KEY user_notifications_recipient_read_index (recipient_user_id, read_at, created_at, id),
                CONSTRAINT user_notifications_event_foreign FOREIGN KEY (notification_event_id) REFERENCES notification_events (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT user_notifications_recipient_foreign FOREIGN KEY (recipient_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_user_notifications_title_key CHECK (BINARY title_key REGEXP '^[a-z][a-z0-9_]*([.][a-z0-9_]+)*$' AND BINARY title_key NOT REGEXP '[[:cntrl:]]'),
                CONSTRAINT chk_user_notifications_safe_summary CHECK (CHAR_LENGTH(TRIM(safe_summary)) > 0 AND safe_summary NOT REGEXP '[[:cntrl:]]'),
                CONSTRAINT chk_user_notifications_target_path CHECK (
                    BINARY target_path REGEXP '^/[[:graph:]]*$' AND BINARY target_path NOT REGEXP '^//' AND LOCATE('\\', target_path) = 0
                    AND BINARY target_path NOT REGEXP '[[:cntrl:]]'
                ),
                CONSTRAINT chk_user_notifications_priority CHECK (BINARY priority IN ('normal', 'critical')),
                CONSTRAINT chk_user_notifications_read_time CHECK (read_at IS NULL OR read_at >= created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('user_notifications')->exists()) {
            throw new RuntimeException('Refusing rollback of populated user notifications.');
        }
        Schema::drop('user_notifications');
    }
};
