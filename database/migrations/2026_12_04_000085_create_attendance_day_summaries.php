<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * HR-WORKSPACE "send today's summary": one row per deliberate snapshot of the company's attendance as known at the click
     * instant. The frozen payload (and its SHA-256) is the report itself, so the file is rendered again from exactly the same
     * facts for the HR download, the Owner's mail and the Owner's archive; nothing is regenerated from later data. The
     * requester and the form key make a repeated submission return the same row instead of a second snapshot or mail. The
     * delivery outcome to the Owner (D-284) is kept on the row: pending before any attempt, sending while one attempt is in
     * flight, then delivered (accepted by the SMTP server), failed (certainly not accepted) or unknown (may have been).
     */
    private const HISTORY = 'Refusing rollback of attendance day summaries with summary history.';

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE attendance_day_summaries (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                requested_by_user_id BIGINT UNSIGNED NOT NULL,
                idempotency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                work_date DATE NOT NULL,
                captured_at DATETIME(6) NOT NULL,
                on_duty_count INT UNSIGNED NOT NULL,
                people_count INT UNSIGNED NOT NULL,
                payload_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                delivery_state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                recipient_user_id BIGINT UNSIGNED NULL,
                attempted_at DATETIME(6) NULL,
                completed_at DATETIME(6) NULL,
                delivery_error VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_day_summaries_key_unique (requested_by_user_id, idempotency_key),
                KEY attendance_day_summaries_captured_index (captured_at, id),
                KEY attendance_day_summaries_recipient_index (recipient_user_id),
                CONSTRAINT attendance_day_summaries_requester_foreign FOREIGN KEY (requested_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_day_summaries_recipient_foreign FOREIGN KEY (recipient_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_day_summaries_key CHECK (idempotency_key REGEXP '^[A-Za-z0-9-]{16,64}$'),
                CONSTRAINT chk_attendance_day_summaries_payload CHECK (JSON_VALID(payload_json) AND payload_sha256 REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_attendance_day_summaries_state CHECK (
                    (BINARY delivery_state = 'pending' AND attempted_at IS NULL AND completed_at IS NULL AND delivery_error IS NULL)
                    OR (BINARY delivery_state = 'sending' AND attempted_at IS NOT NULL AND completed_at IS NULL AND delivery_error IS NULL)
                    OR (BINARY delivery_state = 'delivered' AND attempted_at IS NOT NULL AND completed_at IS NOT NULL AND delivery_error IS NULL AND recipient_user_id IS NOT NULL)
                    OR (BINARY delivery_state IN ('failed', 'unknown') AND attempted_at IS NOT NULL AND completed_at IS NOT NULL AND delivery_error IS NOT NULL AND delivery_error REGEXP '^[a-z_]{3,40}$')
                ),
                CONSTRAINT chk_attendance_day_summaries_time CHECK (
                    work_date >= '2000-01-01' AND captured_at <= created_at AND (attempted_at IS NULL OR attempted_at >= created_at)
                    AND (completed_at IS NULL OR completed_at >= attempted_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: a sent or attempted summary is company history and is never dropped with the schema.
        if (DB::table('attendance_day_summaries')->exists()) {
            throw new RuntimeException(self::HISTORY);
        }
        DB::statement('DROP TABLE attendance_day_summaries');
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
