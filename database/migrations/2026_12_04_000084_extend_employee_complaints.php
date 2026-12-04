<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * HR-WORKSPACE complaints, additive over 083 so every existing complaint keeps its row, reference and history:
     * employee_complaints gains a category (null on older complaints), the responsible HR reviewer and the employee-visible
     * outcome of a close; 'clarification' joins the statuses, and 'acknowledged' no longer requires an empty legacy reply,
     * so an older answered complaint can be asked a question and taken back into review. The clarification thread and HR's
     * internal notes live in employee_complaint_messages: an HR entry names its HR author, an employee reply names nobody
     * (the submitter stays only in employee_complaint_submitters). One optional private attachment per complaint lives in
     * employee_complaint_attachments with no uploader, name or time column. No shared notification, audit or command table
     * changes.
     */
    private const HISTORY = 'Refusing rollback of employee complaints that use the HR workspace fields.';

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            ALTER TABLE employee_complaints
                ADD COLUMN category VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER reference,
                ADD COLUMN assignee_user_id BIGINT UNSIGNED NULL AFTER acknowledged_by_user_id,
                ADD COLUMN assigned_at DATETIME(6) NULL AFTER assignee_user_id,
                ADD COLUMN outcome TEXT NULL AFTER closed_by_user_id,
                ADD KEY employee_complaints_assignee_index (assignee_user_id),
                ADD CONSTRAINT employee_complaints_assignee_foreign FOREIGN KEY (assignee_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT chk_employee_complaints_category CHECK (
                    category IS NULL OR BINARY category IN ('conduct', 'workload', 'schedule', 'pay', 'environment', 'other')
                ),
                ADD CONSTRAINT chk_employee_complaints_assignee CHECK (
                    (assignee_user_id IS NULL) = (assigned_at IS NULL) AND (assigned_at IS NULL OR assigned_at >= submitted_at)
                ),
                ADD CONSTRAINT chk_employee_complaints_outcome CHECK (
                    outcome IS NULL OR (CHAR_LENGTH(TRIM(outcome)) > 0 AND CHAR_LENGTH(outcome) <= 5000 AND closed_at IS NOT NULL)
                )
            SQL);
        DB::statement('ALTER TABLE employee_complaints DROP CONSTRAINT chk_employee_complaints_status');
        DB::statement(<<<'SQL'
            ALTER TABLE employee_complaints ADD CONSTRAINT chk_employee_complaints_status CHECK (
                (BINARY status = 'submitted' AND acknowledged_at IS NULL AND responded_at IS NULL AND closed_at IS NULL)
                OR (BINARY status IN ('acknowledged', 'clarification') AND acknowledged_at IS NOT NULL AND closed_at IS NULL)
                OR (BINARY status = 'responded' AND responded_at IS NOT NULL AND closed_at IS NULL)
                OR (BINARY status = 'closed' AND closed_at IS NOT NULL)
            )
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE employee_complaint_messages (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                complaint_id BIGINT UNSIGNED NOT NULL,
                kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                body TEXT NOT NULL,
                author_user_id BIGINT UNSIGNED NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                KEY employee_complaint_messages_complaint_index (complaint_id, id),
                KEY employee_complaint_messages_author_index (author_user_id),
                CONSTRAINT employee_complaint_messages_complaint_foreign FOREIGN KEY (complaint_id) REFERENCES employee_complaints (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT employee_complaint_messages_author_foreign FOREIGN KEY (author_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_employee_complaint_messages_kind CHECK (BINARY kind IN ('clarification', 'employee_reply', 'internal_note')),
                CONSTRAINT chk_employee_complaint_messages_author CHECK ((BINARY kind = 'employee_reply') = (author_user_id IS NULL)),
                CONSTRAINT chk_employee_complaint_messages_body CHECK (CHAR_LENGTH(TRIM(body)) > 0 AND CHAR_LENGTH(body) <= 5000)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE employee_complaint_attachments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                complaint_id BIGINT UNSIGNED NOT NULL,
                storage_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                mime_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                size_bytes INT UNSIGNED NOT NULL,
                sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY employee_complaint_attachments_complaint_unique (complaint_id),
                UNIQUE KEY employee_complaint_attachments_key_unique (storage_key),
                CONSTRAINT employee_complaint_attachments_complaint_foreign FOREIGN KEY (complaint_id) REFERENCES employee_complaints (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_employee_complaint_attachments_file CHECK (
                    storage_key REGEXP '^[0-9a-f]{64}$' AND sha256 REGEXP '^[0-9a-f]{64}$'
                    AND BINARY mime_type IN ('application/pdf', 'image/jpeg', 'image/png') AND size_bytes BETWEEN 1 AND 10485760
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: a complaint that uses any new field keeps this schema; nothing is deleted or rewritten.
        if (DB::table('employee_complaint_messages')->exists() || DB::table('employee_complaint_attachments')->exists()
            || DB::table('employee_complaints')->where(fn ($query) => $query->whereNotNull('category')->orWhereNotNull('assignee_user_id')
                ->orWhereNotNull('outcome')->orWhere('status', 'clarification')
                ->orWhere(fn ($legacy) => $legacy->where('status', 'acknowledged')->whereNotNull('responded_at')))->exists()) {
            throw new RuntimeException(self::HISTORY);
        }
        DB::statement('DROP TABLE employee_complaint_attachments');
        DB::statement('DROP TABLE employee_complaint_messages');
        DB::statement('ALTER TABLE employee_complaints DROP CONSTRAINT chk_employee_complaints_status');
        DB::statement(<<<'SQL'
            ALTER TABLE employee_complaints ADD CONSTRAINT chk_employee_complaints_status CHECK (
                (BINARY status = 'submitted' AND acknowledged_at IS NULL AND responded_at IS NULL AND closed_at IS NULL)
                OR (BINARY status = 'acknowledged' AND acknowledged_at IS NOT NULL AND responded_at IS NULL AND closed_at IS NULL)
                OR (BINARY status = 'responded' AND responded_at IS NOT NULL AND closed_at IS NULL)
                OR (BINARY status = 'closed' AND closed_at IS NOT NULL)
            )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE employee_complaints
                DROP CONSTRAINT chk_employee_complaints_outcome,
                DROP CONSTRAINT chk_employee_complaints_assignee,
                DROP CONSTRAINT chk_employee_complaints_category,
                DROP FOREIGN KEY employee_complaints_assignee_foreign,
                DROP KEY employee_complaints_assignee_index,
                DROP COLUMN outcome,
                DROP COLUMN assigned_at,
                DROP COLUMN assignee_user_id,
                DROP COLUMN category
            SQL);
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
