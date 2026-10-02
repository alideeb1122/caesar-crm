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
            CREATE TABLE audit_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                event_type VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                actor_user_id BIGINT UNSIGNED NULL,
                actor_role_id BIGINT UNSIGNED NULL,
                actor_department_id BIGINT UNSIGNED NULL,
                subject_type VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL,
                subject_id BIGINT UNSIGNED NULL,
                department_id BIGINT UNSIGNED NULL,
                request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                reason VARCHAR(1000) NULL,
                before_json JSON NULL,
                after_json JSON NULL,
                result VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                error_reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                ip_address VARCHAR(45) CHARACTER SET ascii COLLATE ascii_bin NULL,
                user_agent_summary VARCHAR(255) NULL,
                occurred_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                KEY audit_events_department_index (department_id, occurred_at, id),
                KEY audit_events_subject_index (subject_type, subject_id, occurred_at, id),
                KEY audit_events_actor_index (actor_user_id, occurred_at, id),
                KEY audit_events_occurred_index (occurred_at, id),
                KEY audit_events_actor_role_index (actor_role_id),
                KEY audit_events_actor_department_index (actor_department_id),
                CONSTRAINT audit_actor_foreign FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT audit_actor_role_foreign FOREIGN KEY (actor_role_id) REFERENCES roles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT audit_actor_department_foreign FOREIGN KEY (actor_department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT audit_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_audit_event_type CHECK (event_type REGEXP '^[a-z][a-z0-9_]*([.][a-z][a-z0-9_]*)*$' AND LOCATE(CHAR(10), event_type) = 0),
                CONSTRAINT chk_audit_subject_type CHECK (subject_type IS NULL OR (subject_type REGEXP '^[a-z][a-z0-9_]*([.][a-z][a-z0-9_]*)*$' AND LOCATE(CHAR(10), subject_type) = 0)),
                CONSTRAINT chk_audit_subject_pair CHECK ((subject_type IS NULL) = (subject_id IS NULL) AND (subject_id IS NULL OR subject_id > 0)),
                CONSTRAINT chk_audit_actor_role_pair CHECK ((actor_user_id IS NULL) = (actor_role_id IS NULL)),
                CONSTRAINT chk_audit_actor_department CHECK (actor_department_id IS NULL OR actor_user_id IS NOT NULL),
                CONSTRAINT chk_audit_result CHECK (result IN ('success', 'failure')),
                CONSTRAINT chk_audit_before_json CHECK (before_json IS NULL OR (JSON_VALID(before_json) AND JSON_TYPE(before_json) = 'OBJECT')),
                CONSTRAINT chk_audit_after_json CHECK (after_json IS NULL OR (JSON_VALID(after_json) AND JSON_TYPE(after_json) = 'OBJECT')),
                CONSTRAINT chk_audit_request CHECK (request_id IS NULL OR CHAR_LENGTH(TRIM(request_id)) > 0),
                CONSTRAINT chk_audit_reason CHECK (reason IS NULL OR CHAR_LENGTH(TRIM(reason)) > 0),
                CONSTRAINT chk_audit_error CHECK (error_reference IS NULL OR CHAR_LENGTH(TRIM(error_reference)) > 0),
                CONSTRAINT chk_audit_ip CHECK (ip_address IS NULL OR CHAR_LENGTH(TRIM(ip_address)) > 0),
                CONSTRAINT chk_audit_agent CHECK (user_agent_summary IS NULL OR CHAR_LENGTH(TRIM(user_agent_summary)) > 0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('audit_events')->exists()) {
            throw new RuntimeException('Refusing rollback of populated audit events.');
        }
        Schema::drop('audit_events');
    }
};
