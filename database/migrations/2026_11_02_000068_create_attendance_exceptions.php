<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE attendance_calendar_exceptions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                exception_type VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                scope VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                start_work_date DATE NOT NULL,
                end_work_date DATE NOT NULL,
                reason VARCHAR(1000) NOT NULL,
                created_by_user_id BIGINT UNSIGNED NOT NULL,
                creation_command_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                cancelled_by_user_id BIGINT UNSIGNED NULL,
                cancellation_command_id BIGINT UNSIGNED NULL,
                cancelled_at DATETIME(6) NULL,
                cancel_reason VARCHAR(1000) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_exceptions_id_scope_unique (id, scope),
                UNIQUE KEY attendance_exceptions_creation_unique (creation_command_id),
                UNIQUE KEY attendance_exceptions_cancellation_unique (cancellation_command_id),
                KEY attendance_exceptions_dates_index (cancelled_at, start_work_date, end_work_date, id),
                CONSTRAINT attendance_exceptions_creator_fk FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_exceptions_creation_fk FOREIGN KEY (creation_command_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_exceptions_canceller_fk FOREIGN KEY (cancelled_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_exceptions_cancellation_fk FOREIGN KEY (cancellation_command_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_exceptions_type CHECK (BINARY exception_type IN ('official_holiday', 'emergency')),
                CONSTRAINT chk_attendance_exceptions_scope CHECK (BINARY scope IN ('company', 'departments', 'users')),
                CONSTRAINT chk_attendance_exceptions_dates CHECK (start_work_date >= '1000-01-01' AND end_work_date >= start_work_date AND end_work_date < '9999-12-31'),
                CONSTRAINT chk_attendance_exceptions_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
                CONSTRAINT chk_attendance_exceptions_cancel CHECK (
                    (cancelled_by_user_id IS NULL AND cancellation_command_id IS NULL AND cancelled_at IS NULL AND cancel_reason IS NULL)
                    OR (cancelled_by_user_id IS NOT NULL AND cancellation_command_id IS NOT NULL AND cancelled_at IS NOT NULL
                        AND cancel_reason IS NOT NULL AND CHAR_LENGTH(TRIM(cancel_reason)) > 0 AND cancelled_at >= created_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        foreach (['departments' => 'department', 'users' => 'user'] as $scope => $subject) {
            DB::statement(<<<SQL
                CREATE TABLE attendance_exception_{$scope} (
                    exception_id BIGINT UNSIGNED NOT NULL,
                    scope VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    {$subject}_id BIGINT UNSIGNED NOT NULL,
                    PRIMARY KEY (exception_id, {$subject}_id),
                    KEY attendance_exception_{$scope}_subject_index ({$subject}_id, exception_id),
                    CONSTRAINT attendance_exception_{$scope}_parent_fk FOREIGN KEY (exception_id, scope)
                        REFERENCES attendance_calendar_exceptions (id, scope) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT attendance_exception_{$scope}_subject_fk FOREIGN KEY ({$subject}_id)
                        REFERENCES {$scope} (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT chk_attendance_exception_{$scope}_scope CHECK (BINARY scope = '{$scope}')
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
        }
    }

    public function down(): void
    {
        $this->requireMariaDb();
        $tables = ['attendance_exception_users', 'attendance_exception_departments', 'attendance_calendar_exceptions'];
        foreach ($tables as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Refusing rollback of attendance exception history.');
            }
        }
        foreach ($tables as $table) {
            Schema::drop($table);
        }
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
