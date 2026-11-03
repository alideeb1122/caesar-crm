<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ATT5 dated eligibility history. Running this migration enables nothing: it seeds the single activation row as not
     * activated, and every lifecycle capture stays inert until the explicit operator command activates it. Activation records
     * the state at its own instant only; it is never evidence of any earlier time. Rows are append-only facts with their real
     * source audit event; a day the history does not cover stays unknown. Department status has its own small history, so a
     * department change never fans out per user.
     */
    private const HISTORY = 'Refusing rollback of attendance eligibility history after activation or capture.';

    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE attendance_eligibility_activation (
                id TINYINT UNSIGNED NOT NULL,
                activated_at DATETIME(6) NULL,
                audit_event_id BIGINT UNSIGNED NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_eligibility_activation_audit_unique (audit_event_id),
                CONSTRAINT attendance_eligibility_activation_audit_foreign FOREIGN KEY (audit_event_id) REFERENCES audit_events (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_eligibility_activation_single CHECK (id = 1),
                CONSTRAINT chk_attendance_eligibility_activation_pair CHECK ((activated_at IS NULL) = (audit_event_id IS NULL))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE attendance_user_eligibility_changes (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                role_id BIGINT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NULL,
                status VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                source VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                source_audit_event_id BIGINT UNSIGNED NOT NULL,
                effective_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_user_eligibility_source_unique (user_id, source_audit_event_id),
                KEY attendance_user_eligibility_timeline_index (user_id, effective_at, id),
                KEY attendance_user_eligibility_role_index (role_id),
                KEY attendance_user_eligibility_department_index (department_id),
                KEY attendance_user_eligibility_audit_index (source_audit_event_id),
                CONSTRAINT attendance_user_eligibility_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_user_eligibility_role_foreign FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_user_eligibility_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_user_eligibility_audit_foreign FOREIGN KEY (source_audit_event_id) REFERENCES audit_events (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_user_eligibility_status CHECK (BINARY status IN ('pending_first_login', 'active', 'suspended', 'terminated')),
                CONSTRAINT chk_attendance_user_eligibility_source CHECK (
                    source = 'activation_snapshot'
                    OR (source = 'account_created' AND BINARY status = 'pending_first_login')
                    OR (source = 'account_activated' AND BINARY status = 'active'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE attendance_department_status_changes (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                department_id BIGINT UNSIGNED NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                source VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                source_audit_event_id BIGINT UNSIGNED NOT NULL,
                effective_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_department_status_source_unique (department_id, source_audit_event_id),
                KEY attendance_department_status_timeline_index (department_id, effective_at, id),
                KEY attendance_department_status_audit_index (source_audit_event_id),
                CONSTRAINT attendance_department_status_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_department_status_audit_foreign FOREIGN KEY (source_audit_event_id) REFERENCES audit_events (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_department_status_status CHECK (status IN ('active', 'inactive')),
                CONSTRAINT chk_attendance_department_status_source CHECK (
                    source = 'activation_snapshot'
                    OR (source = 'department_created' AND status = 'inactive')
                    OR (source = 'department_activated' AND status = 'active'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::table('attendance_eligibility_activation')->insert(['id' => 1, 'activated_at' => null, 'audit_event_id' => null]);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: an activated history or any captured row is never wiped silently.
        if (DB::table('attendance_eligibility_activation')->whereNotNull('activated_at')->exists()
            || DB::table('attendance_user_eligibility_changes')->exists()
            || DB::table('attendance_department_status_changes')->exists()) {
            throw new RuntimeException(self::HISTORY);
        }
        DB::statement('DROP TABLE attendance_department_status_changes');
        DB::statement('DROP TABLE attendance_user_eligibility_changes');
        DB::statement('DROP TABLE attendance_eligibility_activation');
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
