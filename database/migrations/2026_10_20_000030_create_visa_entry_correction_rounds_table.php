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
            CREATE TABLE visa_entry_correction_rounds (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                visa_request_id BIGINT UNSIGNED NOT NULL,
                round_number INT UNSIGNED NOT NULL,
                state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                returned_by_user_id BIGINT UNSIGNED NOT NULL,
                return_reason TEXT NOT NULL,
                returned_at DATETIME(6) NOT NULL,
                resubmitted_at DATETIME(6) NULL,
                decided_by_user_id BIGINT UNSIGNED NULL,
                decided_at DATETIME(6) NULL,
                decision_reason TEXT NULL,
                claimed_by_user_id BIGINT UNSIGNED NULL,
                claimed_at DATETIME(6) NULL,
                base_version INT UNSIGNED NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY visa_entry_rounds_request_number_unique (visa_request_id, round_number),
                UNIQUE KEY visa_entry_rounds_request_id_unique (visa_request_id, id),
                KEY visa_entry_rounds_request_state_index (visa_request_id, state, returned_at, id),
                CONSTRAINT visa_entry_rounds_request_foreign FOREIGN KEY (visa_request_id) REFERENCES visa_requests (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_entry_rounds_version_foreign FOREIGN KEY (visa_request_id, base_version) REFERENCES visa_request_versions (visa_request_id, version_number) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_entry_rounds_returned_by_foreign FOREIGN KEY (returned_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_entry_rounds_decided_by_foreign FOREIGN KEY (decided_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_entry_rounds_claimed_by_foreign FOREIGN KEY (claimed_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_visa_entry_rounds_number CHECK (round_number >= 1 AND base_version >= 1),
                CONSTRAINT chk_visa_entry_rounds_return_reason CHECK (return_reason REGEXP '[^[:space:]]'),
                CONSTRAINT chk_visa_entry_rounds_reason CHECK (decision_reason IS NULL OR decision_reason REGEXP '[^[:space:]]'),
                CONSTRAINT chk_visa_entry_rounds_claim CHECK (
                    (claimed_by_user_id IS NULL AND claimed_at IS NULL)
                    OR (claimed_by_user_id IS NOT NULL AND claimed_at IS NOT NULL AND BINARY state = 'awaiting_head')
                ),
                CONSTRAINT chk_visa_entry_rounds_state CHECK (
                    (BINARY state = 'awaiting_employee' AND resubmitted_at IS NULL AND decided_by_user_id IS NULL AND decided_at IS NULL AND decision_reason IS NULL)
                    OR (BINARY state = 'awaiting_head' AND resubmitted_at IS NOT NULL AND decided_by_user_id IS NULL AND decided_at IS NULL AND decision_reason IS NULL)
                    OR (BINARY state = 'accepted' AND resubmitted_at IS NOT NULL AND decided_by_user_id IS NOT NULL AND decided_at IS NOT NULL)
                    OR (BINARY state = 'rejected' AND resubmitted_at IS NOT NULL AND decided_by_user_id IS NOT NULL AND decided_at IS NOT NULL AND decision_reason IS NOT NULL)
                    OR (BINARY state = 'cancelled_by_void' AND decided_by_user_id IS NOT NULL AND decided_at IS NOT NULL AND decision_reason IS NOT NULL)
                ),
                CONSTRAINT chk_visa_entry_rounds_times CHECK (
                    (resubmitted_at IS NULL OR resubmitted_at >= returned_at)
                    AND (decided_at IS NULL OR (decided_at >= returned_at AND (resubmitted_at IS NULL OR decided_at >= resubmitted_at)))
                    AND (claimed_at IS NULL OR (resubmitted_at IS NOT NULL AND claimed_at >= resubmitted_at))
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_entry_correction_rounds')->exists()) {
            throw new RuntimeException('Refusing rollback of populated visa entry correction rounds.');
        }
        Schema::drop('visa_entry_correction_rounds');
    }
};
