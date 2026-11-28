<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * EMP-COMPLAINTS first slice. employee_complaints is what HR handles: a random public reference, the subject and body, the
     * employee's identity choice and a small lifecycle (submitted, acknowledged, responded with one HR reply, closed) with the
     * HR actor and time of each step. An anonymous complaint has no account on this row at all; only an identified one keeps
     * the account whose name HR sees. The account that submitted, needed for the employee's own tracking, lives on its own in
     * employee_complaint_submitters, which no HR read joins, with no time column of its own. Neither table touches the shared
     * notification, audit or command tables, so no other module's constraint changes.
     */
    private const HISTORY = 'Refusing rollback of employee complaints with complaint history.';

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE employee_complaints (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                reference CHAR(14) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                identity_mode VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                identified_user_id BIGINT UNSIGNED NULL,
                subject VARCHAR(190) NOT NULL,
                body TEXT NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                submitted_at DATETIME(6) NOT NULL,
                acknowledged_at DATETIME(6) NULL,
                acknowledged_by_user_id BIGINT UNSIGNED NULL,
                hr_reply TEXT NULL,
                responded_at DATETIME(6) NULL,
                responded_by_user_id BIGINT UNSIGNED NULL,
                closed_at DATETIME(6) NULL,
                closed_by_user_id BIGINT UNSIGNED NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY employee_complaints_reference_unique (reference),
                KEY employee_complaints_status_index (status, id),
                KEY employee_complaints_identified_index (identified_user_id),
                KEY employee_complaints_acknowledged_by_index (acknowledged_by_user_id),
                KEY employee_complaints_responded_by_index (responded_by_user_id),
                KEY employee_complaints_closed_by_index (closed_by_user_id),
                CONSTRAINT employee_complaints_identified_foreign FOREIGN KEY (identified_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT employee_complaints_acknowledged_by_foreign FOREIGN KEY (acknowledged_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT employee_complaints_responded_by_foreign FOREIGN KEY (responded_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT employee_complaints_closed_by_foreign FOREIGN KEY (closed_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_employee_complaints_reference CHECK (reference REGEXP '^CMP-[A-HJ-NP-Z2-9]{10}$'),
                CONSTRAINT chk_employee_complaints_identity CHECK (
                    (BINARY identity_mode = 'anonymous' AND identified_user_id IS NULL)
                    OR (BINARY identity_mode = 'identified' AND identified_user_id IS NOT NULL)
                ),
                CONSTRAINT chk_employee_complaints_text CHECK (
                    CHAR_LENGTH(TRIM(subject)) > 0 AND subject NOT REGEXP '[[:cntrl:]]' AND CHAR_LENGTH(TRIM(body)) > 0 AND CHAR_LENGTH(body) <= 5000
                    AND (hr_reply IS NULL OR (CHAR_LENGTH(TRIM(hr_reply)) > 0 AND CHAR_LENGTH(hr_reply) <= 5000))
                ),
                CONSTRAINT chk_employee_complaints_steps CHECK (
                    (acknowledged_at IS NULL) = (acknowledged_by_user_id IS NULL)
                    AND (responded_at IS NULL) = (responded_by_user_id IS NULL) AND (responded_at IS NULL) = (hr_reply IS NULL)
                    AND (closed_at IS NULL) = (closed_by_user_id IS NULL)
                ),
                CONSTRAINT chk_employee_complaints_status CHECK (
                    (BINARY status = 'submitted' AND acknowledged_at IS NULL AND responded_at IS NULL AND closed_at IS NULL)
                    OR (BINARY status = 'acknowledged' AND acknowledged_at IS NOT NULL AND responded_at IS NULL AND closed_at IS NULL)
                    OR (BINARY status = 'responded' AND responded_at IS NOT NULL AND closed_at IS NULL)
                    OR (BINARY status = 'closed' AND closed_at IS NOT NULL)
                ),
                CONSTRAINT chk_employee_complaints_time CHECK (
                    (acknowledged_at IS NULL OR acknowledged_at >= submitted_at) AND (responded_at IS NULL OR responded_at >= submitted_at)
                    AND (closed_at IS NULL OR closed_at >= submitted_at) AND updated_at >= submitted_at
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE employee_complaint_submitters (
                complaint_id BIGINT UNSIGNED NOT NULL,
                submitter_user_id BIGINT UNSIGNED NOT NULL,
                idempotency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                PRIMARY KEY (complaint_id),
                UNIQUE KEY employee_complaint_submitters_key_unique (submitter_user_id, idempotency_key),
                KEY employee_complaint_submitters_own_index (submitter_user_id, complaint_id),
                CONSTRAINT employee_complaint_submitters_complaint_foreign FOREIGN KEY (complaint_id) REFERENCES employee_complaints (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT employee_complaint_submitters_user_foreign FOREIGN KEY (submitter_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_employee_complaint_submitters_key CHECK (idempotency_key REGEXP '^[A-Za-z0-9-]{16,64}$')
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: any complaint or submitter row keeps this schema; nothing is deleted.
        if (DB::table('employee_complaints')->exists() || DB::table('employee_complaint_submitters')->exists()) {
            throw new RuntimeException(self::HISTORY);
        }
        DB::statement('DROP TABLE employee_complaint_submitters');
        DB::statement('DROP TABLE employee_complaints');
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
