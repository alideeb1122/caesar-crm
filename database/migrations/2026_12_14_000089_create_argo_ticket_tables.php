<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ARGO-INCIDENT-TICKETS (D-288): incident tickets the RESERVATIONS heads report to the separately operated Argo system's
     * developers by email. Nothing here reaches Argo itself; replies continue by email outside the CRM.
     *
     * - argo_tickets: the shared ticket of a department (open, under_review, closed, set by hand). The unique key on
     *   (submitted_by_user_id, idempotency_key) keeps a double click or a resubmitted form from creating a second ticket.
     * - argo_ticket_attachments: private files of one ticket, stored under server keys outside the web root.
     * - argo_ticket_deliveries: the one email of a ticket and its two separate outcomes. smtp_state: pending before any
     *   attempt, sending while one is in flight, accepted (the SMTP server accepted it, not an inbox receipt), failed (it
     *   certainly was not) or unknown (it may have been; never resent). Only an accepted message has a Sent-copy state:
     *   pending, saving, saved, failed or unknown. The exact message bytes that were sent are kept privately (message_key),
     *   so the Sent copy, and every retry of it, appends those same bytes and never sends by SMTP again.
     * - argo_recipients: effective-dated Argo addresses per department, after finance_routes but separate from it.
     * - argo_mailboxes: each head's own corporate mailbox link; the mailbox password is stored only encrypted with APP_KEY.
     * - argo_reminder_days: the one grouped in-CRM reminder per head and Damascus day.
     */
    private const HISTORY = 'Refusing rollback of Argo tickets with ticket, recipient, mailbox or reminder history.';

    private const TABLES = ['argo_reminder_days', 'argo_mailboxes', 'argo_recipients', 'argo_ticket_deliveries', 'argo_ticket_attachments', 'argo_tickets'];

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE argo_tickets (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                reference CHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                title VARCHAR(200) NOT NULL,
                description TEXT NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                submitted_by_user_id BIGINT UNSIGNED NOT NULL,
                idempotency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                submitted_at DATETIME(6) NOT NULL,
                status_changed_at DATETIME(6) NULL,
                status_changed_by_user_id BIGINT UNSIGNED NULL,
                closed_at DATETIME(6) NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY argo_tickets_reference_unique (reference),
                UNIQUE KEY argo_tickets_attempt_unique (submitted_by_user_id, idempotency_key),
                KEY argo_tickets_department_index (department_id, id),
                KEY argo_tickets_follow_up_index (department_id, status, submitted_at),
                KEY argo_tickets_status_changed_by_index (status_changed_by_user_id),
                CONSTRAINT argo_tickets_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_tickets_submitted_by_foreign FOREIGN KEY (submitted_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_tickets_status_changed_by_foreign FOREIGN KEY (status_changed_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_tickets_reference CHECK (reference REGEXP '^ARG-[A-HJ-NP-Z2-9]{8}$'),
                CONSTRAINT chk_argo_tickets_key CHECK (idempotency_key REGEXP '^[A-Za-z0-9-]{16,64}$'),
                CONSTRAINT chk_argo_tickets_text CHECK (
                    CHAR_LENGTH(TRIM(title)) > 0 AND title NOT REGEXP '[[:cntrl:]]' AND CHAR_LENGTH(TRIM(description)) > 0 AND CHAR_LENGTH(description) <= 10000
                ),
                CONSTRAINT chk_argo_tickets_status CHECK (
                    BINARY status IN ('open', 'under_review', 'closed') AND (BINARY status = 'closed') = (closed_at IS NOT NULL)
                    AND (status_changed_at IS NULL) = (status_changed_by_user_id IS NULL)
                ),
                CONSTRAINT chk_argo_tickets_time CHECK (
                    updated_at >= submitted_at AND (status_changed_at IS NULL OR status_changed_at >= submitted_at)
                    AND (closed_at IS NULL OR closed_at >= submitted_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_ticket_attachments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                ticket_id BIGINT UNSIGNED NOT NULL,
                position TINYINT UNSIGNED NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                storage_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                mime_type VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                size_bytes BIGINT UNSIGNED NOT NULL,
                sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY argo_ticket_attachments_position_unique (ticket_id, position),
                UNIQUE KEY argo_ticket_attachments_key_unique (storage_key),
                CONSTRAINT argo_ticket_attachments_ticket_foreign FOREIGN KEY (ticket_id) REFERENCES argo_tickets (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_ticket_attachments_file CHECK (
                    position BETWEEN 1 AND 10 AND storage_key REGEXP '^[0-9a-f]{64}$' AND sha256 REGEXP '^[0-9a-f]{64}$'
                    AND size_bytes BETWEEN 1 AND 10485760 AND CHAR_LENGTH(TRIM(original_name)) > 0 AND original_name NOT REGEXP '[[:cntrl:]]'
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_ticket_deliveries (
                ticket_id BIGINT UNSIGNED NOT NULL,
                sender_user_id BIGINT UNSIGNED NOT NULL,
                sender_email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NULL,
                recipients_json TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
                message_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
                message_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                message_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                message_size BIGINT UNSIGNED NULL,
                smtp_state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                smtp_attempts INT UNSIGNED NOT NULL,
                smtp_attempted_at DATETIME(6) NULL,
                smtp_completed_at DATETIME(6) NULL,
                smtp_error VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
                copy_state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                copy_attempts INT UNSIGNED NOT NULL,
                copy_attempted_at DATETIME(6) NULL,
                copy_completed_at DATETIME(6) NULL,
                copy_error VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (ticket_id),
                UNIQUE KEY argo_ticket_deliveries_message_unique (message_key),
                KEY argo_ticket_deliveries_sender_index (sender_user_id),
                CONSTRAINT argo_ticket_deliveries_ticket_foreign FOREIGN KEY (ticket_id) REFERENCES argo_tickets (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_ticket_deliveries_sender_foreign FOREIGN KEY (sender_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_ticket_deliveries_message CHECK (
                    (message_key IS NULL AND message_sha256 IS NULL AND message_size IS NULL AND message_id IS NULL AND sender_email IS NULL AND recipients_json IS NULL)
                    OR (message_key REGEXP '^[0-9a-f]{64}$' AND message_sha256 REGEXP '^[0-9a-f]{64}$' AND message_size > 0
                        AND CHAR_LENGTH(message_id) > 2 AND message_id NOT REGEXP '[[:space:][:cntrl:]]'
                        AND sender_email REGEXP '^[^@[:space:][:cntrl:]]+@[^@[:space:][:cntrl:]]+$'
                        AND JSON_VALID(recipients_json) AND JSON_TYPE(recipients_json) = 'ARRAY' AND JSON_LENGTH(recipients_json) >= 1)
                ),
                CONSTRAINT chk_argo_ticket_deliveries_smtp CHECK (
                    (BINARY smtp_state = 'pending' AND smtp_completed_at IS NULL AND smtp_error IS NULL)
                    OR (BINARY smtp_state = 'sending' AND smtp_attempted_at IS NOT NULL AND smtp_completed_at IS NULL AND smtp_error IS NULL AND smtp_attempts >= 1)
                    OR (BINARY smtp_state = 'accepted' AND smtp_attempted_at IS NOT NULL AND smtp_completed_at IS NOT NULL AND smtp_error IS NULL
                        AND smtp_attempts >= 1 AND message_key IS NOT NULL)
                    OR (BINARY smtp_state IN ('failed', 'unknown') AND smtp_attempted_at IS NOT NULL AND smtp_completed_at IS NOT NULL AND smtp_attempts >= 1
                        AND smtp_error REGEXP '^[a-z_]{3,40}$')
                ),
                CONSTRAINT chk_argo_ticket_deliveries_copy CHECK (
                    (copy_state IS NULL AND copy_attempts = 0 AND copy_attempted_at IS NULL AND copy_completed_at IS NULL AND copy_error IS NULL)
                    OR (BINARY smtp_state = 'accepted' AND (
                        (BINARY copy_state = 'pending' AND copy_completed_at IS NULL AND copy_error IS NULL)
                        OR (BINARY copy_state = 'saving' AND copy_attempted_at IS NOT NULL AND copy_completed_at IS NULL AND copy_error IS NULL AND copy_attempts >= 1)
                        OR (BINARY copy_state = 'saved' AND copy_attempted_at IS NOT NULL AND copy_completed_at IS NOT NULL AND copy_error IS NULL AND copy_attempts >= 1)
                        OR (BINARY copy_state IN ('failed', 'unknown') AND copy_attempted_at IS NOT NULL AND copy_completed_at IS NOT NULL AND copy_attempts >= 1
                            AND copy_error REGEXP '^[a-z_]{3,40}$')))
                ),
                CONSTRAINT chk_argo_ticket_deliveries_time CHECK (
                    created_at <= updated_at AND (smtp_completed_at IS NULL OR smtp_completed_at >= smtp_attempted_at)
                    AND (copy_completed_at IS NULL OR copy_completed_at >= copy_attempted_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_recipients (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                department_id BIGINT UNSIGNED NOT NULL,
                email_address VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                effective_from DATETIME(6) NOT NULL,
                effective_until DATETIME(6) NULL,
                created_by_user_id BIGINT UNSIGNED NOT NULL,
                ended_by_user_id BIGINT UNSIGNED NULL,
                open_marker TINYINT UNSIGNED AS (IF(effective_until IS NULL, 1, NULL)) PERSISTENT,
                PRIMARY KEY (id),
                UNIQUE KEY argo_recipients_open_address_unique (department_id, email_address, open_marker),
                KEY argo_recipients_department_period_index (department_id, effective_from, id),
                KEY argo_recipients_created_by_index (created_by_user_id),
                KEY argo_recipients_ended_by_index (ended_by_user_id),
                CONSTRAINT argo_recipients_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_recipients_created_by_foreign FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_recipients_ended_by_foreign FOREIGN KEY (ended_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_recipients_email CHECK (
                    CHAR_LENGTH(email_address) BETWEEN 3 AND 254
                    AND BINARY email_address = BINARY LOWER(email_address)
                    AND BINARY email_address NOT REGEXP '[[:space:][:cntrl:]]'
                    AND BINARY email_address REGEXP '^[^@[:space:][:cntrl:]]+@[^@[:space:][:cntrl:]]+$'
                ),
                CONSTRAINT chk_argo_recipients_period CHECK (effective_until IS NULL OR effective_until >= effective_from),
                CONSTRAINT chk_argo_recipients_end_actor CHECK ((effective_until IS NULL) = (ended_by_user_id IS NULL))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_mailboxes (
                user_id BIGINT UNSIGNED NOT NULL,
                email_address VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                secret_encrypted TEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                connected_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (user_id),
                CONSTRAINT argo_mailboxes_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_mailboxes_email CHECK (
                    CHAR_LENGTH(email_address) BETWEEN 3 AND 254 AND BINARY email_address = BINARY LOWER(email_address)
                    AND BINARY email_address REGEXP '^[^@[:space:][:cntrl:]]+@[^@[:space:][:cntrl:]]+$'
                ),
                CONSTRAINT chk_argo_mailboxes_secret CHECK (CHAR_LENGTH(secret_encrypted) > 0 AND updated_at >= connected_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_reminder_days (
                user_id BIGINT UNSIGNED NOT NULL,
                reminder_date DATE NOT NULL,
                ticket_count INT UNSIGNED NOT NULL,
                shown_at DATETIME(6) NOT NULL,
                PRIMARY KEY (user_id, reminder_date),
                CONSTRAINT argo_reminder_days_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_reminder_days_count CHECK (ticket_count >= 1 AND reminder_date >= '2000-01-01')
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: tickets, addresses, mailbox links and reminders are history and never dropped with the schema.
        foreach (self::TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException(self::HISTORY);
            }
        }
        foreach (self::TABLES as $table) {
            DB::statement('DROP TABLE '.$table);
        }
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
