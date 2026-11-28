<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * EMP-LEAVE first slice (D-056, D-069, D-110). employee_leave_requests keeps one employee's request for an inclusive run of
     * work dates with their reason, the department they were in when submitting (whose head decides it) and its state. Each
     * decision keeps its actor, outcome, time and reason in its own columns and is never overwritten: the head approves
     * (forwarding to HR) or rejects with a reason; HR decides only after the head's approval and needs a reason to reject;
     * the Owner may decide finally at either pending stage, always with a reason. The status check admits only those paths:
     * pending_head, pending_hr, approved and rejected, with no cancellation or return for editing. Overlap and lead time are
     * checked by the service under the employee's account lock. No shared table changes here. Comparisons on nullable
     * decision columns are null-safe (<=>), since a CHECK that evaluates to NULL passes.
     */
    private const HISTORY = 'Refusing rollback of employee leave requests with leave history.';

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE employee_leave_requests (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                start_work_date DATE NOT NULL,
                end_work_date DATE NOT NULL,
                reason VARCHAR(1000) NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                creation_command_id BIGINT UNSIGNED NOT NULL,
                submitted_at DATETIME(6) NOT NULL,
                head_user_id BIGINT UNSIGNED NULL,
                head_decision VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                head_reason VARCHAR(1000) NULL,
                head_decided_at DATETIME(6) NULL,
                hr_user_id BIGINT UNSIGNED NULL,
                hr_decision VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                hr_reason VARCHAR(1000) NULL,
                hr_decided_at DATETIME(6) NULL,
                owner_user_id BIGINT UNSIGNED NULL,
                owner_decision VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                owner_reason VARCHAR(1000) NULL,
                owner_decided_at DATETIME(6) NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY employee_leave_requests_command_unique (creation_command_id),
                KEY employee_leave_requests_user_dates_index (user_id, status, start_work_date, end_work_date),
                KEY employee_leave_requests_department_index (department_id, status, submitted_at, id),
                KEY employee_leave_requests_status_index (status, submitted_at, id),
                KEY employee_leave_requests_head_index (head_user_id),
                KEY employee_leave_requests_hr_index (hr_user_id),
                KEY employee_leave_requests_owner_index (owner_user_id),
                CONSTRAINT employee_leave_requests_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT employee_leave_requests_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT employee_leave_requests_command_foreign FOREIGN KEY (creation_command_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT employee_leave_requests_head_foreign FOREIGN KEY (head_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT employee_leave_requests_hr_foreign FOREIGN KEY (hr_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT employee_leave_requests_owner_foreign FOREIGN KEY (owner_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_employee_leave_requests_dates CHECK (end_work_date >= start_work_date),
                CONSTRAINT chk_employee_leave_requests_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
                CONSTRAINT chk_employee_leave_requests_head CHECK (
                    (head_user_id IS NULL AND head_decision IS NULL AND head_reason IS NULL AND head_decided_at IS NULL)
                    OR (head_user_id IS NOT NULL AND head_decided_at IS NOT NULL AND head_decided_at >= submitted_at
                        AND ((BINARY head_decision <=> 'approved' AND (head_reason IS NULL OR CHAR_LENGTH(TRIM(head_reason)) > 0))
                            OR (BINARY head_decision <=> 'rejected' AND head_reason IS NOT NULL AND CHAR_LENGTH(TRIM(head_reason)) > 0)))
                ),
                CONSTRAINT chk_employee_leave_requests_hr CHECK (
                    (hr_user_id IS NULL AND hr_decision IS NULL AND hr_reason IS NULL AND hr_decided_at IS NULL)
                    OR (hr_user_id IS NOT NULL AND hr_decided_at IS NOT NULL AND BINARY head_decision <=> 'approved' AND head_decided_at IS NOT NULL
                        AND hr_decided_at >= head_decided_at
                        AND ((BINARY hr_decision <=> 'approved' AND (hr_reason IS NULL OR CHAR_LENGTH(TRIM(hr_reason)) > 0))
                            OR (BINARY hr_decision <=> 'rejected' AND hr_reason IS NOT NULL AND CHAR_LENGTH(TRIM(hr_reason)) > 0)))
                ),
                CONSTRAINT chk_employee_leave_requests_owner CHECK (
                    (owner_user_id IS NULL AND owner_decision IS NULL AND owner_reason IS NULL AND owner_decided_at IS NULL)
                    OR (owner_user_id IS NOT NULL AND owner_decided_at IS NOT NULL AND owner_decided_at >= submitted_at
                        AND (BINARY owner_decision <=> 'approved' OR BINARY owner_decision <=> 'rejected')
                        AND owner_reason IS NOT NULL AND CHAR_LENGTH(TRIM(owner_reason)) > 0
                        AND hr_user_id IS NULL AND (head_decision IS NULL OR BINARY head_decision <=> 'approved'))
                ),
                CONSTRAINT chk_employee_leave_requests_status CHECK (
                    (BINARY status = 'pending_head' AND head_user_id IS NULL AND hr_user_id IS NULL AND owner_user_id IS NULL)
                    OR (BINARY status = 'pending_hr' AND BINARY head_decision <=> 'approved' AND hr_user_id IS NULL AND owner_user_id IS NULL)
                    OR (BINARY status = 'approved' AND (BINARY hr_decision <=> 'approved' OR BINARY owner_decision <=> 'approved'))
                    OR (BINARY status = 'rejected' AND ((BINARY head_decision <=> 'rejected' AND owner_user_id IS NULL)
                        OR BINARY hr_decision <=> 'rejected' OR BINARY owner_decision <=> 'rejected'))
                ),
                CONSTRAINT chk_employee_leave_requests_time CHECK (submitted_at >= created_at AND updated_at >= created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: a deployed system with any leave request keeps this schema; nothing is deleted.
        if (DB::table('employee_leave_requests')->exists()) {
            throw new RuntimeException(self::HISTORY);
        }
        DB::statement('DROP TABLE employee_leave_requests');
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
