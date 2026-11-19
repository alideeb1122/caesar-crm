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
        // FIN-WORKSPACE: one personal read mark per Finance account and finance handoff. The handoff itself stays the existing
        // finance_notifications row; a missing mark means unread. Nothing here changes delivery, recipients or retries.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_inbox_reads (
                user_id BIGINT UNSIGNED NOT NULL,
                finance_notification_id BIGINT UNSIGNED NOT NULL,
                read_at DATETIME(6) NOT NULL,
                PRIMARY KEY (user_id, finance_notification_id),
                KEY finance_inbox_reads_notification_index (finance_notification_id),
                CONSTRAINT finance_inbox_reads_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_inbox_reads_notification_foreign FOREIGN KEY (finance_notification_id) REFERENCES finance_notifications (id) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('finance_inbox_reads')->exists()) {
            throw new RuntimeException('Refusing rollback of populated finance inbox read marks.');
        }
        Schema::drop('finance_inbox_reads');
    }
};
