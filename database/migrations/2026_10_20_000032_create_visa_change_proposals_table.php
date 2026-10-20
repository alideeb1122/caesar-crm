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
        // Decisions belong to each proposal so a later rejection/resubmission cannot erase earlier decisions.
        DB::statement(<<<'SQL'
            CREATE TABLE visa_change_proposals (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                change_request_id BIGINT UNSIGNED NOT NULL,
                proposal_number INT UNSIGNED NOT NULL,
                proposed_snapshot JSON NOT NULL,
                traveler_passports_snapshot JSON NOT NULL,
                attachment_ids_snapshot JSON NOT NULL,
                created_by_user_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                submitted_at DATETIME(6) NOT NULL,
                state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                decided_by_user_id BIGINT UNSIGNED NULL,
                decided_at DATETIME(6) NULL,
                decision_reason TEXT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY visa_change_proposals_change_number_unique (change_request_id, proposal_number),
                CONSTRAINT visa_change_proposals_change_foreign FOREIGN KEY (change_request_id) REFERENCES visa_change_requests (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_change_proposals_created_by_foreign FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_change_proposals_decided_by_foreign FOREIGN KEY (decided_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_visa_change_proposals_number CHECK (proposal_number >= 1),
                CONSTRAINT chk_visa_change_proposals_snapshot CHECK (JSON_VALID(proposed_snapshot) AND JSON_TYPE(proposed_snapshot) = 'OBJECT'),
                CONSTRAINT chk_visa_change_proposals_travelers CHECK (JSON_VALID(traveler_passports_snapshot) AND JSON_TYPE(traveler_passports_snapshot) = 'ARRAY' AND JSON_LENGTH(traveler_passports_snapshot) BETWEEN 1 AND 20),
                CONSTRAINT chk_visa_change_proposals_attachments CHECK (JSON_VALID(attachment_ids_snapshot) AND JSON_TYPE(attachment_ids_snapshot) = 'ARRAY'),
                CONSTRAINT chk_visa_change_proposals_reason CHECK (decision_reason IS NULL OR decision_reason REGEXP '[^[:space:]]'),
                CONSTRAINT chk_visa_change_proposals_state CHECK (
                    (BINARY state = 'pending' AND decided_by_user_id IS NULL AND decided_at IS NULL AND decision_reason IS NULL)
                    OR (BINARY state = 'approved' AND decided_by_user_id IS NOT NULL AND decided_at IS NOT NULL)
                    OR (BINARY state IN ('rejected', 'cancelled_by_void') AND decided_by_user_id IS NOT NULL AND decided_at IS NOT NULL AND decision_reason IS NOT NULL)
                ),
                CONSTRAINT chk_visa_change_proposals_times CHECK (submitted_at >= created_at AND (decided_at IS NULL OR decided_at >= submitted_at))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_change_proposals')->exists()) {
            throw new RuntimeException('Refusing rollback of populated visa change proposals.');
        }
        Schema::drop('visa_change_proposals');
    }
};
