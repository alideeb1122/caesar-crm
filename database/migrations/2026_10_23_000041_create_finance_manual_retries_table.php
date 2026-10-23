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
        // One durable manual retry request per row for one fixed finance recipient snapshot (D-145, D-146, D-156, D-186,
        // D-187). A request is pending while it has neither a consuming delivery attempt nor a cancellation; pending_marker is
        // 1 while pending and NULL afterwards, so the unique key allows one pending request per recipient and any consumed or
        // cancelled history. An attempt consumes at most one request. These rows do not prove that the actor was authorized,
        // that the consuming attempt is the matching manual attempt for the same recipient and actor started after the
        // request, or that consumed and cancelled rows stay unchanged: the future retry command and sender own those.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_manual_retries (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                finance_recipient_id BIGINT UNSIGNED NOT NULL,
                actor_user_id BIGINT UNSIGNED NOT NULL,
                requested_at DATETIME(6) NOT NULL,
                delivery_attempt_id BIGINT UNSIGNED NULL,
                cancelled_at DATETIME(6) NULL,
                pending_marker TINYINT UNSIGNED AS (IF(delivery_attempt_id IS NULL AND cancelled_at IS NULL, 1, NULL)) PERSISTENT,
                PRIMARY KEY (id),
                UNIQUE KEY finance_manual_retries_pending_unique (finance_recipient_id, pending_marker),
                UNIQUE KEY finance_manual_retries_attempt_unique (delivery_attempt_id),
                KEY finance_manual_retries_actor_index (actor_user_id),
                CONSTRAINT finance_manual_retries_recipient_foreign FOREIGN KEY (finance_recipient_id) REFERENCES finance_recipients (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_manual_retries_actor_foreign FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_manual_retries_attempt_foreign FOREIGN KEY (delivery_attempt_id) REFERENCES finance_delivery_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_manual_retries_terminal CHECK (delivery_attempt_id IS NULL OR cancelled_at IS NULL),
                CONSTRAINT chk_finance_manual_retries_cancel_time CHECK (cancelled_at IS NULL OR cancelled_at >= requested_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('finance_manual_retries')->exists()) {
            throw new RuntimeException('Refusing rollback of populated finance manual retries.');
        }
        Schema::drop('finance_manual_retries');
    }
};
