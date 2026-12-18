<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ARGO-SPACE-2: the Argo client and agency directory and the daily plan, following the original Argo screens. Additive
     * only: no column on an existing table, no seed and no legacy import. Scope is the Argo branch and team of
     * migration 000091; access is read from argo_grants on every request, never stored here.
     *
     * - argo_clients: the original 22 profile fields plus the separate agency code and manual activity status. Option
     *   fields keep the original text values so custom values survive a later import; external_id stays text (zeros).
     * - argo_client_notes: the dated "client status updates", separate from the profile notes field.
     * - argo_client_followups: follow-ups tied to one client with owner text, assignee, due date and results.
     * - argo_client_metrics: the original manually recorded monthly performance, one row per client and month.
     * - argo_client_events: the relationship history shown on the profile.
     * - argo_daily_tasks: the original daily plan rows, made once per day, assignee, department, branch and template item.
     */
    private const HISTORY = 'Refusing rollback of the Argo client directory or daily plan with recorded rows.';

    private const TABLES = ['argo_daily_tasks', 'argo_client_events', 'argo_client_metrics', 'argo_client_followups', 'argo_client_notes', 'argo_clients'];

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE argo_clients (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                name VARCHAR(200) NOT NULL,
                external_id VARCHAR(100) NULL,
                agency_code VARCHAR(100) NULL,
                type VARCHAR(150) NOT NULL,
                stage VARCHAR(150) NOT NULL,
                country VARCHAR(150) NULL,
                city VARCHAR(150) NULL,
                branch_id BIGINT UNSIGNED NULL,
                team_id BIGINT UNSIGNED NULL,
                owner_name VARCHAR(150) NULL,
                assigned_user_id BIGINT UNSIGNED NULL,
                source VARCHAR(150) NULL,
                parent_id BIGINT UNSIGNED NULL,
                contact VARCHAR(150) NULL,
                phone VARCHAR(60) NULL,
                email VARCHAR(254) NULL,
                priority VARCHAR(150) NULL,
                registered_on DATE NULL,
                contracted_on DATE NULL,
                first_issue_on DATE NULL,
                last_issue_on DATE NULL,
                followup_on DATE NULL,
                reason TEXT NULL,
                notes TEXT NULL,
                activity_status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                last_note_at DATETIME(6) NULL,
                created_by_user_id BIGINT UNSIGNED NOT NULL,
                updated_by_user_id BIGINT UNSIGNED NOT NULL,
                version INT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY argo_clients_external_unique (external_id),
                UNIQUE KEY argo_clients_agency_code_unique (agency_code),
                KEY argo_clients_place_index (branch_id, team_id),
                KEY argo_clients_assigned_index (assigned_user_id),
                KEY argo_clients_parent_index (parent_id),
                CONSTRAINT argo_clients_branch_foreign FOREIGN KEY (branch_id) REFERENCES argo_branches (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_clients_team_foreign FOREIGN KEY (team_id) REFERENCES argo_teams (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_clients_assigned_foreign FOREIGN KEY (assigned_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_clients_parent_foreign FOREIGN KEY (parent_id) REFERENCES argo_clients (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_clients_created_by_foreign FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_clients_updated_by_foreign FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_clients_values CHECK (
                    CHAR_LENGTH(TRIM(name)) > 0 AND CHAR_LENGTH(TRIM(type)) > 0 AND CHAR_LENGTH(TRIM(stage)) > 0
                    AND (external_id IS NULL OR CHAR_LENGTH(TRIM(external_id)) > 0) AND (agency_code IS NULL OR CHAR_LENGTH(TRIM(agency_code)) > 0)
                    AND (reason IS NULL OR CHAR_LENGTH(reason) <= 4000) AND (notes IS NULL OR CHAR_LENGTH(notes) <= 4000)
                ),
                CONSTRAINT chk_argo_clients_place CHECK (team_id IS NULL OR branch_id IS NOT NULL),
                CONSTRAINT chk_argo_clients_issues CHECK (first_issue_on IS NULL OR last_issue_on IS NULL OR first_issue_on <= last_issue_on),
                CONSTRAINT chk_argo_clients_status CHECK ((activity_status IS NULL OR activity_status IN ('active', 'inactive')) AND version >= 1)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_client_notes (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                client_id BIGINT UNSIGNED NOT NULL,
                body TEXT NOT NULL,
                author_user_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                KEY argo_client_notes_client_index (client_id, id),
                CONSTRAINT argo_client_notes_client_foreign FOREIGN KEY (client_id) REFERENCES argo_clients (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_client_notes_author_foreign FOREIGN KEY (author_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_client_notes_body CHECK (CHAR_LENGTH(TRIM(body)) > 0 AND CHAR_LENGTH(body) <= 4000)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_client_followups (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                client_id BIGINT UNSIGNED NOT NULL,
                title VARCHAR(250) NOT NULL,
                owner_name VARCHAR(150) NULL,
                assigned_user_id BIGINT UNSIGNED NULL,
                due_on DATE NOT NULL,
                priority VARCHAR(150) NULL,
                notes TEXT NULL,
                results TEXT NULL,
                done_at DATETIME(6) NULL,
                created_by_user_id BIGINT UNSIGNED NOT NULL,
                updated_by_user_id BIGINT UNSIGNED NOT NULL,
                version INT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                KEY argo_client_followups_client_index (client_id, done_at, due_on),
                KEY argo_client_followups_due_index (done_at, due_on),
                CONSTRAINT argo_client_followups_client_foreign FOREIGN KEY (client_id) REFERENCES argo_clients (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_client_followups_assigned_foreign FOREIGN KEY (assigned_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_client_followups_created_by_foreign FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_client_followups_updated_by_foreign FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_client_followups_values CHECK (
                    CHAR_LENGTH(TRIM(title)) > 0 AND (notes IS NULL OR CHAR_LENGTH(notes) <= 4000) AND (results IS NULL OR CHAR_LENGTH(results) <= 4000) AND version >= 1
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_client_metrics (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                client_id BIGINT UNSIGNED NOT NULL,
                month CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                tickets INT UNSIGNED NOT NULL,
                gmv DECIMAL(14,2) NOT NULL,
                revenue DECIMAL(14,2) NOT NULL,
                cost DECIMAL(14,2) NOT NULL,
                active_days TINYINT UNSIGNED NOT NULL,
                updated_by_user_id BIGINT UNSIGNED NOT NULL,
                version INT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY argo_client_metrics_month_unique (client_id, month),
                KEY argo_client_metrics_month_index (month),
                CONSTRAINT argo_client_metrics_client_foreign FOREIGN KEY (client_id) REFERENCES argo_clients (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_client_metrics_updated_by_foreign FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_client_metrics_values CHECK (month REGEXP '^[0-9]{4}-(0[1-9]|1[0-2])$' AND active_days <= 31 AND version >= 1)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_client_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                client_id BIGINT UNSIGNED NOT NULL,
                actor_user_id BIGINT UNSIGNED NOT NULL,
                action VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                detail VARCHAR(250) NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                KEY argo_client_events_client_index (client_id, id),
                CONSTRAINT argo_client_events_client_foreign FOREIGN KEY (client_id) REFERENCES argo_clients (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_client_events_actor_foreign FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_client_events_action CHECK (action IN ('created', 'updated', 'stage', 'assigned', 'activity', 'note', 'followup', 'followup_done', 'followup_open', 'metric'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_daily_tasks (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                work_date DATE NOT NULL,
                department VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                branch_id BIGINT UNSIGNED NOT NULL,
                assignee_user_id BIGINT UNSIGNED NOT NULL,
                template_key VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                title VARCHAR(250) NOT NULL,
                due_at DATETIME NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                notes TEXT NULL,
                created_by_user_id BIGINT UNSIGNED NOT NULL,
                updated_by_user_id BIGINT UNSIGNED NOT NULL,
                version INT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY argo_daily_tasks_plan_unique (work_date, assignee_user_id, department, branch_id, template_key),
                KEY argo_daily_tasks_day_index (work_date, department, branch_id),
                CONSTRAINT argo_daily_tasks_branch_foreign FOREIGN KEY (branch_id) REFERENCES argo_branches (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_daily_tasks_assignee_foreign FOREIGN KEY (assignee_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_daily_tasks_created_by_foreign FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_daily_tasks_updated_by_foreign FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_daily_tasks_values CHECK (
                    department IN ('sales', 'operations', 'reservations') AND status IN ('open', 'resolved', 'blocked') AND CHAR_LENGTH(TRIM(title)) > 0
                    AND (notes IS NULL OR CHAR_LENGTH(notes) <= 4000) AND (status <> 'blocked' OR CHAR_LENGTH(TRIM(IFNULL(notes, ''))) > 0) AND version >= 1
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: client records, their history and the daily plan are never dropped with the schema.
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
