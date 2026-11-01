<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ATT1a (D-135, D-136, D-172): original clock movements and the operational sessions that pair them. An event is an
     * append-only server-time record; HR corrections are later, separate adjustment rows referencing the session and the
     * original event, never a rewrite of these. A session points to its start and end events only (events never point back),
     * and each endpoint is a composite reference to the same user, historical department, work date and session type, so a
     * session cannot pair movements of another user, department, work date or type. Durations are always derived from the
     * effective times; there is no hours or totals column. One open session per user is a stored generated unique key; interval
     * overlap, work date derivation and role eligibility remain the locked command's checks.
     */
    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            CREATE TABLE attendance_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                work_date DATE NOT NULL,
                session_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                event_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                occurred_at_utc DATETIME(6) NOT NULL,
                source VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                command_attempt_id BIGINT UNSIGNED NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_events_identity_unique (id, user_id, department_id, work_date, session_type, event_type, occurred_at_utc),
                UNIQUE KEY attendance_events_command_unique (command_attempt_id),
                KEY attendance_events_user_day (user_id, work_date, occurred_at_utc, id),
                KEY attendance_events_department_day (department_id, work_date, id),
                CONSTRAINT attendance_events_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_events_department_fk FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_events_command_fk FOREIGN KEY (command_attempt_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_events_session_type CHECK (BINARY session_type IN ('regular', 'overtime')),
                CONSTRAINT chk_attendance_events_event_type CHECK (BINARY event_type IN ('clock_in', 'clock_out')),
                CONSTRAINT chk_attendance_events_source CHECK (
                    (BINARY source = 'employee' AND command_attempt_id IS NOT NULL)
                    OR (BINARY source = 'server_auto' AND command_attempt_id IS NULL AND BINARY event_type = 'clock_out')
                ),
                CONSTRAINT chk_attendance_events_time CHECK (
                    work_date >= '1000-01-01' AND occurred_at_utc >= '1000-01-01 00:00:00' AND occurred_at_utc <= created_at
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE attendance_sessions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                work_date DATE NOT NULL,
                session_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                start_event_id BIGINT UNSIGNED NOT NULL,
                start_event_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                end_event_id BIGINT UNSIGNED NULL,
                end_event_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                opened_at_utc DATETIME(6) NOT NULL,
                auto_closed_at_utc DATETIME(6) NULL,
                version BIGINT UNSIGNED NOT NULL,
                open_user_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(BINARY status = 'open', user_id, NULL)) STORED,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_sessions_open_user_unique (open_user_id),
                UNIQUE KEY attendance_sessions_start_unique (start_event_id),
                UNIQUE KEY attendance_sessions_end_unique (end_event_id),
                KEY attendance_sessions_user_day (user_id, work_date, status, id),
                KEY attendance_sessions_department_day (department_id, work_date, session_type, status, id),
                CONSTRAINT attendance_sessions_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_sessions_department_fk FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_sessions_start_fk FOREIGN KEY (start_event_id, user_id, department_id, work_date, session_type, start_event_type, opened_at_utc)
                    REFERENCES attendance_events (id, user_id, department_id, work_date, session_type, event_type, occurred_at_utc) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_sessions_end_fk FOREIGN KEY (end_event_id, user_id, department_id, work_date, session_type, end_event_type)
                    REFERENCES attendance_events (id, user_id, department_id, work_date, session_type, event_type) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_sessions_session_type CHECK (BINARY session_type IN ('regular', 'overtime')),
                CONSTRAINT chk_attendance_sessions_endpoints CHECK (
                    BINARY start_event_type = 'clock_in' AND (end_event_id IS NULL) = (end_event_type IS NULL)
                    AND (end_event_type IS NULL OR BINARY end_event_type = 'clock_out') AND (end_event_id IS NULL OR end_event_id <> start_event_id)
                ),
                CONSTRAINT chk_attendance_sessions_status CHECK (
                    (BINARY status = 'open' AND end_event_id IS NULL AND auto_closed_at_utc IS NULL)
                    OR (BINARY status = 'completed' AND end_event_id IS NOT NULL AND auto_closed_at_utc IS NULL)
                    OR (BINARY status = 'pending_review' AND end_event_id IS NOT NULL AND auto_closed_at_utc IS NOT NULL)
                    OR (BINARY status = 'voided' AND end_event_id IS NOT NULL)
                ),
                CONSTRAINT chk_attendance_sessions_auto_close CHECK (
                    auto_closed_at_utc IS NULL OR (auto_closed_at_utc >= opened_at_utc + INTERVAL 24 HOUR AND auto_closed_at_utc <= updated_at)
                ),
                CONSTRAINT chk_attendance_sessions_version CHECK (version >= 1),
                CONSTRAINT chk_attendance_sessions_time CHECK (
                    work_date >= '1000-01-01' AND opened_at_utc >= '1000-01-01 00:00:00' AND opened_at_utc <= created_at AND updated_at >= created_at
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: attendance history is never dropped with the schema.
        if (DB::table('attendance_sessions')->exists() || DB::table('attendance_events')->exists()) {
            throw new RuntimeException('Refusing rollback of populated attendance tables.');
        }
        Schema::drop('attendance_sessions');
        Schema::drop('attendance_events');
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
