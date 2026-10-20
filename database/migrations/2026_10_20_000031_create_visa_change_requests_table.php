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
            CREATE TABLE visa_change_requests (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                visa_request_id BIGINT UNSIGNED NOT NULL,
                requested_by_user_id BIGINT UNSIGNED NOT NULL,
                state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                created_at DATETIME(6) NOT NULL,
                submitted_at DATETIME(6) NOT NULL,
                decided_by_user_id BIGINT UNSIGNED NULL,
                decided_at DATETIME(6) NULL,
                decision_reason TEXT NULL,
                claimed_by_user_id BIGINT UNSIGNED NULL,
                claimed_at DATETIME(6) NULL,
                base_version INT UNSIGNED NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY visa_change_requests_request_id_unique (visa_request_id, id),
                KEY visa_change_requests_request_state_index (visa_request_id, state, submitted_at, id),
                CONSTRAINT visa_change_requests_request_foreign FOREIGN KEY (visa_request_id) REFERENCES visa_requests (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_change_requests_version_foreign FOREIGN KEY (visa_request_id, base_version) REFERENCES visa_request_versions (visa_request_id, version_number) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_change_requests_requested_by_foreign FOREIGN KEY (requested_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_change_requests_decided_by_foreign FOREIGN KEY (decided_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_change_requests_claimed_by_foreign FOREIGN KEY (claimed_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_visa_change_requests_version CHECK (base_version >= 1),
                CONSTRAINT chk_visa_change_requests_reason CHECK (decision_reason IS NULL OR decision_reason REGEXP '[^[:space:]]'),
                CONSTRAINT chk_visa_change_requests_claim CHECK (
                    (claimed_by_user_id IS NULL AND claimed_at IS NULL)
                    OR (claimed_by_user_id IS NOT NULL AND claimed_at IS NOT NULL AND BINARY state = 'awaiting_head')
                ),
                CONSTRAINT chk_visa_change_requests_state CHECK (
                    (BINARY state = 'awaiting_head' AND decided_by_user_id IS NULL AND decided_at IS NULL AND decision_reason IS NULL)
                    OR (BINARY state = 'approved' AND decided_by_user_id IS NOT NULL AND decided_at IS NOT NULL)
                    OR (BINARY state IN ('rejected', 'cancelled_by_void') AND decided_by_user_id IS NOT NULL AND decided_at IS NOT NULL AND decision_reason IS NOT NULL)
                ),
                CONSTRAINT chk_visa_change_requests_times CHECK (
                    submitted_at >= created_at AND (decided_at IS NULL OR decided_at >= submitted_at)
                    AND (claimed_at IS NULL OR claimed_at >= submitted_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_change_requests')->exists()) {
            throw new RuntimeException('Refusing rollback of populated visa change requests.');
        }
        Schema::drop('visa_change_requests');
    }
};
