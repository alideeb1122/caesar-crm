<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ARGO-SPACE-1: who may enter the Argo workspace and with which Argo permissions. Standalone: it adds no column to
     * existing tables and changes no Caesar role, department or ticket. The Owner manages everything here; staff only read.
     *
     * - argo_branches / argo_teams: the Argo places a grant is scoped to. A team belongs to one branch.
     * - argo_roles: Owner-defined roles (from a template or a copy); permissions is a JSON list of catalog keys
     *   (App\ArgoWorkspace\ArgoPermissions). The catalog never contains an Owner power.
     * - argo_grants: one staff account's role in one scope (company, a branch, or a branch's team), with individual allow
     *   and deny lists. active_key keeps one active grant per account, role and scope.
     * - argo_access_changes: every Owner change with its actor, before/after state and reason; an undo is a change that
     *   points to the change it reversed.
     *
     * version columns guard concurrent edits: a write names the version it was based on.
     */
    private const HISTORY = 'Refusing rollback of the Argo workspace with roles, grants, places or access history.';

    private const TABLES = ['argo_access_changes', 'argo_grants', 'argo_roles', 'argo_teams', 'argo_branches'];

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE argo_branches (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                name_ar VARCHAR(120) NOT NULL,
                name_en VARCHAR(120) NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                version INT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY argo_branches_name_ar_unique (name_ar),
                UNIQUE KEY argo_branches_name_en_unique (name_en),
                CONSTRAINT chk_argo_branches_names CHECK (CHAR_LENGTH(TRIM(name_ar)) > 0 AND CHAR_LENGTH(TRIM(name_en)) > 0),
                CONSTRAINT chk_argo_branches_status CHECK (status IN ('active', 'archived') AND version >= 1)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_teams (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                branch_id BIGINT UNSIGNED NOT NULL,
                name_ar VARCHAR(120) NOT NULL,
                name_en VARCHAR(120) NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                version INT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY argo_teams_name_ar_unique (branch_id, name_ar),
                UNIQUE KEY argo_teams_name_en_unique (branch_id, name_en),
                CONSTRAINT argo_teams_branch_foreign FOREIGN KEY (branch_id) REFERENCES argo_branches (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_teams_names CHECK (CHAR_LENGTH(TRIM(name_ar)) > 0 AND CHAR_LENGTH(TRIM(name_en)) > 0),
                CONSTRAINT chk_argo_teams_status CHECK (status IN ('active', 'archived') AND version >= 1)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_roles (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                template_key VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
                name_ar VARCHAR(120) NOT NULL,
                name_en VARCHAR(120) NOT NULL,
                scope VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                permissions TEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                version INT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                KEY argo_roles_status_index (status, id),
                CONSTRAINT chk_argo_roles_names CHECK (CHAR_LENGTH(TRIM(name_ar)) > 0 AND CHAR_LENGTH(TRIM(name_en)) > 0),
                CONSTRAINT chk_argo_roles_scope CHECK (scope IN ('company', 'branch', 'team')),
                CONSTRAINT chk_argo_roles_permissions CHECK (JSON_VALID(permissions) AND JSON_TYPE(permissions) = 'ARRAY' AND permissions NOT LIKE '%"access"%'),
                CONSTRAINT chk_argo_roles_status CHECK (status IN ('active', 'archived') AND version >= 1)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_grants (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                role_id BIGINT UNSIGNED NOT NULL,
                branch_id BIGINT UNSIGNED NULL,
                team_id BIGINT UNSIGNED NULL,
                allow_permissions TEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                deny_permissions TEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                version INT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                revoked_at DATETIME(6) NULL,
                active_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin
                    AS (IF(status = 'active', CONCAT(user_id, ':', role_id, ':', IFNULL(branch_id, 0), ':', IFNULL(team_id, 0)), NULL)) PERSISTENT,
                PRIMARY KEY (id),
                UNIQUE KEY argo_grants_active_unique (active_key),
                KEY argo_grants_user_index (user_id, status, id),
                KEY argo_grants_role_index (role_id, status),
                KEY argo_grants_branch_index (branch_id, status),
                KEY argo_grants_team_index (team_id, status),
                CONSTRAINT argo_grants_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_grants_role_foreign FOREIGN KEY (role_id) REFERENCES argo_roles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_grants_branch_foreign FOREIGN KEY (branch_id) REFERENCES argo_branches (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_grants_team_foreign FOREIGN KEY (team_id) REFERENCES argo_teams (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_grants_scope CHECK (team_id IS NULL OR branch_id IS NOT NULL),
                CONSTRAINT chk_argo_grants_lists CHECK (
                    JSON_VALID(allow_permissions) AND JSON_TYPE(allow_permissions) = 'ARRAY' AND allow_permissions NOT LIKE '%"access"%'
                    AND JSON_VALID(deny_permissions) AND JSON_TYPE(deny_permissions) = 'ARRAY'
                ),
                CONSTRAINT chk_argo_grants_status CHECK (
                    version >= 1 AND ((status = 'active' AND revoked_at IS NULL) OR (status = 'revoked' AND revoked_at IS NOT NULL))
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE argo_access_changes (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                actor_user_id BIGINT UNSIGNED NOT NULL,
                subject_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                subject_id BIGINT UNSIGNED NOT NULL,
                action VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                before_state TEXT NULL,
                after_state TEXT NOT NULL,
                reason VARCHAR(500) NULL,
                undoes_change_id BIGINT UNSIGNED NULL,
                undone_by_change_id BIGINT UNSIGNED NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY argo_access_changes_undoes_unique (undoes_change_id),
                KEY argo_access_changes_subject_index (subject_type, subject_id, id),
                KEY argo_access_changes_actor_index (actor_user_id),
                KEY argo_access_changes_undone_by_index (undone_by_change_id),
                CONSTRAINT argo_access_changes_actor_foreign FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_access_changes_undoes_foreign FOREIGN KEY (undoes_change_id) REFERENCES argo_access_changes (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT argo_access_changes_undone_by_foreign FOREIGN KEY (undone_by_change_id) REFERENCES argo_access_changes (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_argo_access_changes_subject CHECK (subject_type IN ('branch', 'team', 'role', 'grant')),
                CONSTRAINT chk_argo_access_changes_action CHECK (action IN ('created', 'updated', 'archived', 'restored', 'revoked', 'undone')),
                CONSTRAINT chk_argo_access_changes_states CHECK (
                    JSON_VALID(after_state) AND (before_state IS NULL OR JSON_VALID(before_state))
                    AND (reason IS NULL OR CHAR_LENGTH(TRIM(reason)) > 0)
                    AND ((action = 'undone') = (undoes_change_id IS NOT NULL))
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: access history and the grants it explains are never dropped with the schema.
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
