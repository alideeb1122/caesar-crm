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
        DB::statement(<<<'SQL'
            CREATE TABLE outbox_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                event_key VARCHAR(191) NOT NULL,
                event_type VARCHAR(80) NOT NULL,
                aggregate_kind VARCHAR(80) NOT NULL,
                aggregate_id BIGINT UNSIGNED NOT NULL,
                payload_ref VARCHAR(191) NOT NULL,
                state VARCHAR(20) NOT NULL DEFAULT 'queued',
                available_at DATETIME(6) NOT NULL,
                locked_until DATETIME(6) NULL,
                attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
                last_safe_error_code VARCHAR(80) NULL,
                created_at DATETIME(6) NOT NULL,
                completed_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY outbox_event_key_unique (event_key),
                KEY outbox_available_index (state, available_at, id),
                CONSTRAINT chk_outbox_state CHECK (state IN ('queued', 'processing', 'completed', 'failed', 'cancelled', 'unknown')),
                CONSTRAINT chk_outbox_identity CHECK (CHAR_LENGTH(TRIM(event_key)) > 0 AND aggregate_id > 0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        Schema::drop('outbox_events');
    }
};
