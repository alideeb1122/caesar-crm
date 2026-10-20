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
            CREATE TABLE visa_review_fields (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                entry_round_id BIGINT UNSIGNED NULL,
                proposal_id BIGINT UNSIGNED NULL,
                field_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                before_value JSON NULL,
                proposed_value JSON NULL,
                is_flagged TINYINT UNSIGNED NOT NULL,
                reviewer_note TEXT NULL,
                display_order SMALLINT UNSIGNED NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY visa_review_fields_round_key_unique (entry_round_id, field_key),
                UNIQUE KEY visa_review_fields_proposal_key_unique (proposal_id, field_key),
                CONSTRAINT visa_review_fields_round_foreign FOREIGN KEY (entry_round_id) REFERENCES visa_entry_correction_rounds (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_review_fields_proposal_foreign FOREIGN KEY (proposal_id) REFERENCES visa_change_proposals (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_visa_review_fields_reference CHECK ((entry_round_id IS NULL) <> (proposal_id IS NULL)),
                CONSTRAINT chk_visa_review_fields_key CHECK (BINARY field_key REGEXP '^[a-z][a-z0-9_]*$' AND LOCATE(CHAR(10), field_key) = 0 AND BINARY field_key <> 'profit_amount'),
                CONSTRAINT chk_visa_review_fields_flag CHECK (is_flagged IN (0, 1) AND (entry_round_id IS NULL OR is_flagged = 1)),
                CONSTRAINT chk_visa_review_fields_note CHECK (reviewer_note IS NULL OR reviewer_note REGEXP '[^[:space:]]'),
                CONSTRAINT chk_visa_review_fields_order CHECK (display_order >= 1)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_review_fields')->exists()) {
            throw new RuntimeException('Refusing rollback of populated visa review fields.');
        }
        Schema::drop('visa_review_fields');
    }
};
