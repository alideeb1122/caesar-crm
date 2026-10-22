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
        // One immutable finance event per business version (D-145, D-152, D-157). VISA is the only business module so far;
        // tickets/transport add reviewed typed references when they exist. department_id/creator_user_id are snapshots that the
        // producing transaction must copy from the request; the foreign keys alone do not prove they match it. previous and
        // superseded references stay inside the same visa request through the (visa_request_id, id) self key.
        // MariaDB forbids AUTO_INCREMENT columns in CHECKs; the producer must reject self-links and cycles.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_notifications (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                visa_request_id BIGINT UNSIGNED NOT NULL,
                record_version INT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                creator_user_id BIGINT UNSIGNED NOT NULL,
                event_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                event_key VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                payload_snapshot JSON NOT NULL,
                status VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                created_at DATETIME(6) NOT NULL,
                next_attempt_at DATETIME(6) NULL,
                delivered_at DATETIME(6) NULL,
                previous_notification_id BIGINT UNSIGNED NULL,
                superseded_by_id BIGINT UNSIGNED NULL,
                PRIMARY KEY (id),
                UNIQUE KEY finance_notifications_event_key_unique (event_key),
                UNIQUE KEY finance_notifications_business_event_unique (visa_request_id, record_version, event_type),
                UNIQUE KEY finance_notifications_request_id_unique (visa_request_id, id),
                KEY finance_notifications_status_schedule_index (status, next_attempt_at, id),
                KEY finance_notifications_department_status_index (department_id, status, created_at, id),
                KEY finance_notifications_creator_index (creator_user_id),
                CONSTRAINT finance_notifications_request_foreign FOREIGN KEY (visa_request_id) REFERENCES visa_requests (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_notifications_version_foreign FOREIGN KEY (visa_request_id, record_version) REFERENCES visa_request_versions (visa_request_id, version_number) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_notifications_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_notifications_creator_foreign FOREIGN KEY (creator_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_notifications_previous_foreign FOREIGN KEY (visa_request_id, previous_notification_id) REFERENCES finance_notifications (visa_request_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_notifications_superseded_by_foreign FOREIGN KEY (visa_request_id, superseded_by_id) REFERENCES finance_notifications (visa_request_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_notifications_event_type CHECK (BINARY event_type IN ('request', 'approved_change', 'administrative_correction', 'void')),
                CONSTRAINT chk_finance_notifications_event_key CHECK (BINARY event_key REGEXP '^[[:graph:]]+$' AND BINARY event_key NOT REGEXP '[[:cntrl:]]'),
                CONSTRAINT chk_finance_notifications_payload CHECK (JSON_VALID(payload_snapshot) AND JSON_TYPE(payload_snapshot) = 'OBJECT' AND JSON_LENGTH(payload_snapshot) > 0),
                CONSTRAINT chk_finance_notifications_status CHECK (
                    BINARY status IN ('queued', 'processing', 'retry_wait', 'partial', 'delivered', 'failed_attention', 'unknown', 'superseded_by_correction')
                ),
                CONSTRAINT chk_finance_notifications_delivery CHECK ((BINARY status = 'delivered') = (delivered_at IS NOT NULL)),
                CONSTRAINT chk_finance_notifications_supersession CHECK ((BINARY status = 'superseded_by_correction') = (superseded_by_id IS NOT NULL)),
                CONSTRAINT chk_finance_notifications_schedule CHECK (
                    (BINARY status <> 'retry_wait' OR next_attempt_at IS NOT NULL)
                    AND (BINARY status NOT IN ('delivered', 'superseded_by_correction') OR next_attempt_at IS NULL)
                ),
                CONSTRAINT chk_finance_notifications_times CHECK (
                    (next_attempt_at IS NULL OR next_attempt_at >= created_at) AND (delivered_at IS NULL OR delivered_at >= created_at)
                ),
                CONSTRAINT chk_finance_notifications_references CHECK (
                    previous_notification_id IS NULL OR superseded_by_id IS NULL OR previous_notification_id <> superseded_by_id
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('finance_notifications')->exists()) {
            throw new RuntimeException('Refusing rollback of populated finance notifications.');
        }
        Schema::drop('finance_notifications');
    }
};
