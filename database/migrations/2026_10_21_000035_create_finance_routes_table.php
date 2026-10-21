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
        // Effective-dated finance recipients per department and finance event kind (D-087, VISA_WORKFLOW_SPEC 259).
        // An address is not a user account. Only the end of an open period is ever written after insert; the half-open
        // period [effective_from, effective_until) may be empty when both share one microsecond. open_marker is 1 while
        // the period is open and NULL afterwards, so the unique key allows one open period per address and any history.
        DB::statement(<<<'SQL'
            CREATE TABLE finance_routes (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                department_id BIGINT UNSIGNED NOT NULL,
                event_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                email_address VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                effective_from DATETIME(6) NOT NULL,
                effective_until DATETIME(6) NULL,
                created_by_user_id BIGINT UNSIGNED NOT NULL,
                ended_by_user_id BIGINT UNSIGNED NULL,
                open_marker TINYINT UNSIGNED AS (IF(effective_until IS NULL, 1, NULL)) PERSISTENT,
                PRIMARY KEY (id),
                UNIQUE KEY finance_routes_open_address_unique (department_id, event_type, email_address, open_marker),
                KEY finance_routes_department_period_index (department_id, event_type, effective_from, id),
                KEY finance_routes_created_by_index (created_by_user_id),
                KEY finance_routes_ended_by_index (ended_by_user_id),
                CONSTRAINT finance_routes_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_routes_created_by_foreign FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT finance_routes_ended_by_foreign FOREIGN KEY (ended_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_finance_routes_event_type CHECK (BINARY event_type IN ('request', 'approved_change', 'administrative_correction', 'void')),
                CONSTRAINT chk_finance_routes_email CHECK (
                    CHAR_LENGTH(email_address) BETWEEN 3 AND 254
                    AND BINARY email_address = BINARY LOWER(email_address)
                    AND BINARY email_address NOT REGEXP '[[:space:][:cntrl:]]'
                    AND BINARY email_address REGEXP '^[^@[:space:][:cntrl:]]+@[^@[:space:][:cntrl:]]+$'
                ),
                CONSTRAINT chk_finance_routes_period CHECK (effective_until IS NULL OR effective_until >= effective_from),
                CONSTRAINT chk_finance_routes_end_actor CHECK ((effective_until IS NULL) = (ended_by_user_id IS NULL))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('finance_routes')->exists()) {
            throw new RuntimeException('Refusing rollback of populated finance recipient routes.');
        }
        Schema::drop('finance_routes');
    }
};
