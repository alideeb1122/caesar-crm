<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['department_file_edit_sessions', 'department_file_versions', 'department_files', 'department_file_folders'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // FIN-WORKSPACE administrative files of a department (FINANCE only for now). Every folder and file belongs to its creator
        // inside one department; the composite keys make a file live only in its creator's own folder and a subfolder only under
        // its creator's own folder in the same department. Sharing is not modelled: a later grant table can add it without
        // touching these ownership columns. Bytes stay on the private disk; rows keep metadata, hashes and scan state only.
        DB::statement(<<<'SQL'
            CREATE TABLE department_file_folders (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                department_id BIGINT UNSIGNED NOT NULL,
                owner_user_id BIGINT UNSIGNED NOT NULL,
                parent_id BIGINT UNSIGNED NULL,
                parent_key BIGINT UNSIGNED AS (COALESCE(parent_id, 0)) PERSISTENT,
                name VARCHAR(120) NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY department_file_folders_scope_unique (department_id, owner_user_id, id),
                UNIQUE KEY department_file_folders_name_unique (department_id, owner_user_id, parent_key, name),
                KEY department_file_folders_owner_index (owner_user_id),
                KEY department_file_folders_parent_index (department_id, owner_user_id, parent_id),
                CONSTRAINT department_file_folders_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT department_file_folders_owner_foreign FOREIGN KEY (owner_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT department_file_folders_parent_foreign FOREIGN KEY (department_id, owner_user_id, parent_id) REFERENCES department_file_folders (department_id, owner_user_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_department_file_folders_name CHECK (CHAR_LENGTH(TRIM(name)) > 0 AND name NOT REGEXP '[[:cntrl:]]')
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE department_files (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                department_id BIGINT UNSIGNED NOT NULL,
                owner_user_id BIGINT UNSIGNED NOT NULL,
                folder_id BIGINT UNSIGNED NOT NULL,
                title VARCHAR(190) NOT NULL,
                creator_role_key VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                current_version_id BIGINT UNSIGNED NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                KEY department_files_folder_index (department_id, owner_user_id, folder_id, updated_at, id),
                KEY department_files_department_index (department_id, updated_at, id),
                KEY department_files_owner_index (owner_user_id),
                KEY department_files_current_index (id, current_version_id),
                CONSTRAINT department_files_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT department_files_owner_foreign FOREIGN KEY (owner_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT department_files_folder_foreign FOREIGN KEY (department_id, owner_user_id, folder_id) REFERENCES department_file_folders (department_id, owner_user_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_department_files_title CHECK (CHAR_LENGTH(TRIM(title)) > 0 AND title NOT REGEXP '[[:cntrl:]]'),
                CONSTRAINT chk_department_files_role CHECK (BINARY creator_role_key IN ('employee', 'department_head'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        // One immutable row per stored version. scanned_at is set exactly when a scan verdict exists (D-210 scan before access).
        DB::statement(<<<'SQL'
            CREATE TABLE department_file_versions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                department_file_id BIGINT UNSIGNED NOT NULL,
                version_number INT UNSIGNED NOT NULL,
                created_by_user_id BIGINT UNSIGNED NOT NULL,
                source VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                edit_session_id BIGINT UNSIGNED NULL,
                storage_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                size_bytes INT UNSIGNED NOT NULL,
                sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                scan_status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                scanned_at DATETIME(6) NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY department_file_versions_number_unique (department_file_id, version_number),
                UNIQUE KEY department_file_versions_file_id_unique (department_file_id, id),
                UNIQUE KEY department_file_versions_storage_unique (storage_key),
                UNIQUE KEY department_file_versions_session_unique (edit_session_id),
                KEY department_file_versions_scan_index (scan_status, created_at, id),
                KEY department_file_versions_creator_index (created_by_user_id),
                CONSTRAINT department_file_versions_file_foreign FOREIGN KEY (department_file_id) REFERENCES department_files (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT department_file_versions_creator_foreign FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_department_file_versions_number CHECK (version_number >= 1),
                CONSTRAINT chk_department_file_versions_source CHECK (BINARY source IN ('upload', 'blank', 'onlyoffice') AND ((BINARY source = 'onlyoffice') = (edit_session_id IS NOT NULL))),
                CONSTRAINT chk_department_file_versions_key CHECK (BINARY storage_key REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_department_file_versions_sha CHECK (BINARY sha256 REGEXP '^[0-9a-f]{64}$'),
                CONSTRAINT chk_department_file_versions_size CHECK (size_bytes BETWEEN 1 AND 10485760),
                CONSTRAINT chk_department_file_versions_name CHECK (CHAR_LENGTH(TRIM(original_name)) > 0 AND original_name NOT REGEXP '[[:cntrl:]]'),
                CONSTRAINT chk_department_file_versions_mime CHECK (BINARY mime_type IN (
                    'application/pdf', 'image/jpeg', 'image/png', 'image/webp',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/vnd.openxmlformats-officedocument.presentationml.presentation'
                )),
                CONSTRAINT chk_department_file_versions_scan CHECK (BINARY scan_status IN ('pending_scan', 'available', 'rejected') AND ((BINARY scan_status = 'pending_scan') = (scanned_at IS NULL)))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        // ONLYOFFICE editor sessions (D-210, only when enabled after the live support check). One active session per file; a
        // session saves at most one version, so a repeated save callback can never create a second one.
        DB::statement(<<<'SQL'
            CREATE TABLE department_file_edit_sessions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                department_file_id BIGINT UNSIGNED NOT NULL,
                base_version_id BIGINT UNSIGNED NOT NULL,
                opened_by_user_id BIGINT UNSIGNED NOT NULL,
                document_key CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                active_marker TINYINT UNSIGNED AS (IF(state = 'active', 1, NULL)) PERSISTENT,
                opened_at DATETIME(6) NOT NULL,
                expires_at DATETIME(6) NOT NULL,
                closed_at DATETIME(6) NULL,
                safe_error_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                PRIMARY KEY (id),
                UNIQUE KEY department_file_edit_sessions_key_unique (document_key),
                UNIQUE KEY department_file_edit_sessions_active_unique (department_file_id, active_marker),
                KEY department_file_edit_sessions_base_index (department_file_id, base_version_id),
                KEY department_file_edit_sessions_opener_index (opened_by_user_id),
                CONSTRAINT department_file_edit_sessions_file_foreign FOREIGN KEY (department_file_id) REFERENCES department_files (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT department_file_edit_sessions_base_foreign FOREIGN KEY (department_file_id, base_version_id) REFERENCES department_file_versions (department_file_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT department_file_edit_sessions_opener_foreign FOREIGN KEY (opened_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_department_file_edit_sessions_key CHECK (BINARY document_key REGEXP '^[0-9a-f]{40}$'),
                CONSTRAINT chk_department_file_edit_sessions_state CHECK (BINARY state IN ('active', 'saved', 'closed', 'failed') AND ((BINARY state = 'active') = (closed_at IS NULL))),
                CONSTRAINT chk_department_file_edit_sessions_times CHECK (expires_at > opened_at AND (closed_at IS NULL OR closed_at >= opened_at))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        // Materialize the target keys before InnoDB resolves the cross-table foreign keys.
        DB::statement(<<<'SQL'
            ALTER TABLE department_file_versions
                ADD CONSTRAINT department_file_versions_session_foreign FOREIGN KEY (edit_session_id) REFERENCES department_file_edit_sessions (id) ON DELETE RESTRICT ON UPDATE RESTRICT
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE department_files
                ADD CONSTRAINT department_files_current_foreign FOREIGN KEY (id, current_version_id) REFERENCES department_file_versions (department_file_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        foreach (self::TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Refusing rollback of populated department files.');
            }
        }
        DB::statement('ALTER TABLE department_files DROP FOREIGN KEY department_files_current_foreign');
        DB::statement('ALTER TABLE department_file_versions DROP FOREIGN KEY department_file_versions_session_foreign');
        foreach (self::TABLES as $table) {
            Schema::drop($table);
        }
    }
};
