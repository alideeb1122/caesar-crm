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
        // D-195: typed references also bind the review to this exact request, not merely to any existing review.
        DB::statement(<<<'SQL'
            CREATE TABLE visa_active_review_guards (
                visa_request_id BIGINT UNSIGNED NOT NULL,
                entry_round_id BIGINT UNSIGNED NULL,
                change_request_id BIGINT UNSIGNED NULL,
                created_by_user_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (visa_request_id),
                CONSTRAINT visa_review_guards_request_foreign FOREIGN KEY (visa_request_id) REFERENCES visa_requests (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_review_guards_round_foreign FOREIGN KEY (visa_request_id, entry_round_id) REFERENCES visa_entry_correction_rounds (visa_request_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_review_guards_change_foreign FOREIGN KEY (visa_request_id, change_request_id) REFERENCES visa_change_requests (visa_request_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_review_guards_created_by_foreign FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_visa_review_guards_reference CHECK ((entry_round_id IS NULL) <> (change_request_id IS NULL))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_active_review_guards')->exists()) {
            throw new RuntimeException('Refusing rollback of populated visa active review guards.');
        }
        Schema::drop('visa_active_review_guards');
    }
};
