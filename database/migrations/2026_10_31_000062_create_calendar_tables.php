<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->requireMariaDb();
        // Work appointments have no attendance reference: a meeting must never grant a day-off exemption.
        DB::statement(<<<'SQL'
            CREATE TABLE calendar_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                creator_user_id BIGINT UNSIGNED NOT NULL,
                creator_role VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                owner_department_id BIGINT UNSIGNED NULL,
                title VARCHAR(190) NOT NULL,
                location VARCHAR(190) NULL,
                description TEXT NULL,
                url VARCHAR(2048) NULL,
                label VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                audience VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                all_day TINYINT UNSIGNED NOT NULL,
                start_date DATE NULL,
                end_date DATE NULL,
                starts_at_utc DATETIME(6) NULL,
                ends_at_utc DATETIME(6) NULL,
                status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                version BIGINT UNSIGNED NOT NULL,
                creation_command_id BIGINT UNSIGNED NOT NULL,
                cancelled_by_user_id BIGINT UNSIGNED NULL,
                cancelled_at DATETIME(6) NULL,
                cancel_reason VARCHAR(1000) NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY calendar_events_creation_command_unique (creation_command_id),
                KEY calendar_events_timed_range (status, starts_at_utc, ends_at_utc, id),
                KEY calendar_events_date_range (status, start_date, end_date, id),
                KEY calendar_events_creator (creator_user_id, id),
                KEY calendar_events_department (owner_department_id, id),
                CONSTRAINT calendar_events_creator_fk FOREIGN KEY (creator_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT calendar_events_department_fk FOREIGN KEY (owner_department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT calendar_events_command_fk FOREIGN KEY (creation_command_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT calendar_events_canceller_fk FOREIGN KEY (cancelled_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_calendar_events_title CHECK (CHAR_LENGTH(TRIM(title)) > 0),
                CONSTRAINT chk_calendar_events_label CHECK (BINARY label IN ('business', 'administrative', 'occasion', 'other')),
                CONSTRAINT chk_calendar_events_audience CHECK (BINARY audience IN ('company', 'departments', 'users')),
                CONSTRAINT chk_calendar_events_creator CHECK (
                    (BINARY creator_role = 'department_head' AND owner_department_id IS NOT NULL AND BINARY audience <> 'company')
                    OR (BINARY creator_role IN ('owner', 'hr') AND owner_department_id IS NULL)
                ),
                CONSTRAINT chk_calendar_events_version CHECK (version >= 1),
                CONSTRAINT chk_calendar_events_timing CHECK (
                    (all_day = 1 AND start_date IS NOT NULL AND end_date IS NOT NULL AND start_date >= '1000-01-01'
                        AND end_date >= start_date AND starts_at_utc IS NULL AND ends_at_utc IS NULL)
                    OR (all_day = 0 AND start_date IS NULL AND end_date IS NULL AND starts_at_utc IS NOT NULL
                        AND ends_at_utc IS NOT NULL AND starts_at_utc >= '1000-01-01 00:00:00' AND ends_at_utc > starts_at_utc)
                ),
                CONSTRAINT chk_calendar_events_lifecycle CHECK (
                    updated_at >= created_at AND (
                        (BINARY status = 'active' AND cancelled_by_user_id IS NULL AND cancelled_at IS NULL AND cancel_reason IS NULL)
                        OR (BINARY status = 'cancelled' AND version >= 2 AND cancelled_by_user_id IS NOT NULL AND cancelled_at IS NOT NULL
                            AND cancelled_at >= created_at AND cancelled_at = updated_at AND cancel_reason IS NOT NULL AND CHAR_LENGTH(TRIM(cancel_reason)) > 0)
                    )
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE calendar_event_departments (
                event_id BIGINT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (event_id, department_id),
                KEY calendar_event_departments_scope (department_id, event_id),
                CONSTRAINT calendar_event_departments_event_fk FOREIGN KEY (event_id) REFERENCES calendar_events (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT calendar_event_departments_department_fk FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE calendar_event_users (
                event_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (event_id, user_id),
                KEY calendar_event_users_scope (user_id, event_id),
                CONSTRAINT calendar_event_users_event_fk FOREIGN KEY (event_id) REFERENCES calendar_events (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT calendar_event_users_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE calendar_event_revisions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id BIGINT UNSIGNED NOT NULL,
                version BIGINT UNSIGNED NOT NULL,
                action VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                actor_user_id BIGINT UNSIGNED NOT NULL,
                command_attempt_id BIGINT UNSIGNED NOT NULL,
                snapshot_json JSON NOT NULL,
                reason VARCHAR(1000) NULL,
                occurred_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY calendar_event_revisions_version_unique (event_id, version),
                UNIQUE KEY calendar_event_revisions_command_unique (command_attempt_id),
                CONSTRAINT calendar_event_revisions_event_fk FOREIGN KEY (event_id) REFERENCES calendar_events (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT calendar_event_revisions_actor_fk FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT calendar_event_revisions_command_fk FOREIGN KEY (command_attempt_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_calendar_event_revisions_action CHECK (
                    (version = 1 AND BINARY action = 'created' AND reason IS NULL)
                    OR (version > 1 AND BINARY action IN ('updated', 'cancelled') AND reason IS NOT NULL AND CHAR_LENGTH(TRIM(reason)) > 0)
                ),
                CONSTRAINT chk_calendar_event_revisions_snapshot CHECK (JSON_VALID(snapshot_json) AND JSON_TYPE(snapshot_json) = 'OBJECT')
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        $tables = ['calendar_event_revisions', 'calendar_event_users', 'calendar_event_departments', 'calendar_events'];
        foreach ($tables as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Refusing rollback of populated calendar tables.');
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
