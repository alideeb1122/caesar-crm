<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * ATT2-HRa (D-135, D-271, D-273 to D-277): HR corrections as append-only adjustments, never rewrites of the original
     * movements. The graph stays acyclic: events <- anchors <- adjustments <- session pointers. An anchor is the stable
     * identity of one session that HR touched (its original clock in, or the HR creation); adjustments never reference
     * sessions. A session points to the adjustment that supplied each effective value it uses (start, end, approval, void,
     * frozen auto close basis), through an identity key (pointer, anchor) and a separate value key, so a nullable value can
     * never escape its owner. Operational status and version stay on the session: employee clock outs and auto closes keep
     * advancing them without an HR row. Effective times are stored generated columns over these sourced values; no hours.
     */
    private const POPULATED = 'Refusing attendance HR adjustments migration: existing sessions do not satisfy the extended contract.';

    private const HISTORY = 'Refusing rollback of attendance HR adjustment history.';

    /** The new session foreign keys and the explicit indexes behind them, dropped again on rollback. */
    private const SESSION_KEYS = [
        'attendance_sessions_anchor_fk' => 'attendance_sessions_anchor_scope_index',
        'attendance_sessions_anchor_start_fk' => 'attendance_sessions_anchor_start_index',
        'attendance_sessions_origin_fk' => 'attendance_sessions_origin_index',
        'attendance_sessions_origin_value_fk' => null,
        'attendance_sessions_start_adjustment_fk' => 'attendance_sessions_start_adjustment_index',
        'attendance_sessions_start_value_fk' => null,
        'attendance_sessions_end_adjustment_fk' => 'attendance_sessions_end_adjustment_index',
        'attendance_sessions_end_value_fk' => null,
        'attendance_sessions_approval_fk' => 'attendance_sessions_approval_index',
        'attendance_sessions_approval_kind_fk' => null,
        'attendance_sessions_void_fk' => 'attendance_sessions_void_index',
        'attendance_sessions_void_kind_fk' => null,
        'attendance_sessions_basis_fk' => 'attendance_sessions_basis_index',
        'attendance_sessions_basis_value_fk' => null,
        'attendance_sessions_original_end_fk' => 'attendance_sessions_original_end_index',
    ];

    public function up(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL: every existing row must already satisfy the extended checks, so no history is guessed.
        $incoherent = DB::table('attendance_sessions')->leftJoin('attendance_events as ended', 'ended.id', '=', 'attendance_sessions.end_event_id')
            ->where(fn ($rows) => $rows->where('attendance_sessions.status', 'voided')
                ->orWhereRaw('ended.occurred_at_utc <= attendance_sessions.opened_at_utc')
                ->orWhereRaw('ended.occurred_at_utc > attendance_sessions.opened_at_utc + INTERVAL 24 HOUR')
                ->orWhere(fn ($auto) => $auto->whereNotNull('attendance_sessions.auto_closed_at_utc')->where(fn ($exact) => $exact
                    ->whereRaw('attendance_sessions.auto_closed_at_utc <> attendance_sessions.opened_at_utc + INTERVAL 24 HOUR')
                    ->orWhereRaw('ended.occurred_at_utc <> attendance_sessions.auto_closed_at_utc'))))
            ->exists();
        if ($incoherent) {
            throw new RuntimeException(self::POPULATED);
        }

        DB::statement(<<<'SQL'
            CREATE TABLE attendance_hr_locks (
                name VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                PRIMARY KEY (name),
                CONSTRAINT chk_attendance_hr_locks_name CHECK (BINARY name = 'corrections')
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::table('attendance_hr_locks')->insert(['name' => 'corrections']);

        DB::statement(<<<'SQL'
            CREATE TABLE attendance_session_anchors (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                work_date DATE NOT NULL,
                session_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                origin VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                original_start_event_id BIGINT UNSIGNED NULL,
                original_start_event_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                original_opened_at_utc DATETIME(6) NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_anchors_session_unique (id, user_id, department_id, work_date, session_type, origin),
                UNIQUE KEY attendance_anchors_scope_unique (id, user_id, department_id, session_type, origin),
                UNIQUE KEY attendance_anchors_start_unique (original_start_event_id),
                UNIQUE KEY attendance_anchors_start_identity_unique (id, original_start_event_id),
                KEY attendance_anchors_user_index (user_id, id),
                KEY attendance_anchors_department_index (department_id, id),
                KEY attendance_anchors_start_event_index (original_start_event_id, user_id, department_id, work_date, session_type, original_start_event_type, original_opened_at_utc),
                CONSTRAINT attendance_anchors_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_anchors_department_fk FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_anchors_start_fk FOREIGN KEY (original_start_event_id, user_id, department_id, work_date, session_type, original_start_event_type, original_opened_at_utc)
                    REFERENCES attendance_events (id, user_id, department_id, work_date, session_type, event_type, occurred_at_utc) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_anchors_session_type CHECK (BINARY session_type IN ('regular', 'overtime')),
                CONSTRAINT chk_attendance_anchors_origin CHECK (
                    (BINARY origin = 'employee' AND original_start_event_id IS NOT NULL AND original_start_event_type IS NOT NULL AND BINARY original_start_event_type = 'clock_in' AND original_opened_at_utc IS NOT NULL)
                    OR (BINARY origin = 'hr' AND original_start_event_id IS NULL AND original_start_event_type IS NULL AND original_opened_at_utc IS NULL)
                ),
                CONSTRAINT chk_attendance_anchors_time CHECK (
                    work_date >= '1000-01-01' AND (original_opened_at_utc IS NULL OR original_opened_at_utc <= created_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE attendance_adjustments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                anchor_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                session_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                anchor_origin VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                sequence INT UNSIGNED NOT NULL,
                previous_sequence INT UNSIGNED NULL,
                kind VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                set_start_at_utc DATETIME(6) NULL,
                set_work_date DATE NULL,
                set_end_at_utc DATETIME(6) NULL,
                eligible_attestation TINYINT UNSIGNED NULL,
                reason VARCHAR(1000) NOT NULL,
                before_status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                before_version BIGINT UNSIGNED NULL,
                before_work_date DATE NULL,
                before_start_at_utc DATETIME(6) NULL,
                before_end_at_utc DATETIME(6) NULL,
                after_status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                after_version BIGINT UNSIGNED NOT NULL,
                after_work_date DATE NOT NULL,
                after_start_at_utc DATETIME(6) NOT NULL,
                after_end_at_utc DATETIME(6) NULL,
                actor_user_id BIGINT UNSIGNED NOT NULL,
                actor_role_id BIGINT UNSIGNED NOT NULL,
                actor_department_id BIGINT UNSIGNED NOT NULL,
                command_attempt_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY attendance_adjustments_sequence_unique (anchor_id, sequence),
                UNIQUE KEY attendance_adjustments_command_unique (command_attempt_id),
                UNIQUE KEY attendance_adjustments_anchor_unique (id, anchor_id),
                UNIQUE KEY attendance_adjustments_start_unique (id, anchor_id, set_start_at_utc, set_work_date),
                UNIQUE KEY attendance_adjustments_origin_unique (id, anchor_id, kind, set_start_at_utc, set_work_date),
                UNIQUE KEY attendance_adjustments_end_unique (id, anchor_id, set_end_at_utc),
                UNIQUE KEY attendance_adjustments_kind_unique (id, anchor_id, kind),
                UNIQUE KEY attendance_adjustments_basis_unique (id, anchor_id, set_start_at_utc),
                KEY attendance_adjustments_anchor_scope_index (anchor_id, user_id, department_id, session_type, anchor_origin),
                KEY attendance_adjustments_previous_index (anchor_id, previous_sequence),
                KEY attendance_adjustments_actor_index (actor_user_id, created_at, id),
                KEY attendance_adjustments_actor_role_index (actor_role_id),
                KEY attendance_adjustments_actor_department_index (actor_department_id),
                CONSTRAINT attendance_adjustments_anchor_fk FOREIGN KEY (anchor_id, user_id, department_id, session_type, anchor_origin)
                    REFERENCES attendance_session_anchors (id, user_id, department_id, session_type, origin) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_adjustments_previous_fk FOREIGN KEY (anchor_id, previous_sequence)
                    REFERENCES attendance_adjustments (anchor_id, sequence) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_adjustments_actor_fk FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_adjustments_actor_role_fk FOREIGN KEY (actor_role_id) REFERENCES roles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_adjustments_actor_department_fk FOREIGN KEY (actor_department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT attendance_adjustments_command_fk FOREIGN KEY (command_attempt_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_attendance_adjustments_identity CHECK (
                    BINARY session_type IN ('regular', 'overtime') AND BINARY anchor_origin IN ('employee', 'hr')
                    AND BINARY kind IN ('correct_time', 'add_session', 'add_exit', 'approve_auto_close', 'void')
                    AND sequence >= 1 AND ((sequence = 1 AND previous_sequence IS NULL)
                        OR (sequence > 1 AND previous_sequence IS NOT NULL AND previous_sequence = sequence - 1))
                    AND (BINARY kind = 'add_session') = (BINARY anchor_origin = 'hr' AND sequence = 1)
                ),
                CONSTRAINT chk_attendance_adjustments_values CHECK (
                    (BINARY kind = 'correct_time' AND (set_start_at_utc IS NULL) = (set_work_date IS NULL)
                        AND (set_start_at_utc IS NOT NULL OR set_end_at_utc IS NOT NULL))
                    OR (BINARY kind = 'add_session' AND set_start_at_utc IS NOT NULL AND set_work_date IS NOT NULL)
                    OR (BINARY kind IN ('add_exit', 'approve_auto_close') AND set_start_at_utc IS NULL AND set_work_date IS NULL AND set_end_at_utc IS NOT NULL)
                    OR (BINARY kind = 'void' AND set_start_at_utc IS NULL AND set_work_date IS NULL AND set_end_at_utc IS NULL)
                ),
                CONSTRAINT chk_attendance_adjustments_attestation CHECK (
                    (BINARY kind = 'add_session') = (eligible_attestation IS NOT NULL) AND (eligible_attestation IS NULL OR eligible_attestation = 1)
                ),
                CONSTRAINT chk_attendance_adjustments_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
                CONSTRAINT chk_attendance_adjustments_before CHECK (
                    (BINARY kind = 'add_session' AND before_status IS NULL AND before_version IS NULL AND before_work_date IS NULL
                        AND before_start_at_utc IS NULL AND before_end_at_utc IS NULL AND after_version = 1)
                    OR (BINARY kind <> 'add_session' AND before_status IS NOT NULL AND before_version IS NOT NULL AND before_version >= 1 AND before_work_date IS NOT NULL
                        AND before_start_at_utc IS NOT NULL AND after_version = before_version + 1)
                ),
                CONSTRAINT chk_attendance_adjustments_transition CHECK (
                    (BINARY kind = 'correct_time' AND BINARY before_status IN ('open', 'completed', 'pending_review') AND BINARY after_status = BINARY before_status
                        AND (set_end_at_utc IS NULL OR BINARY before_status <> 'open'))
                    OR (BINARY kind = 'add_session' AND BINARY after_status IN ('open', 'completed'))
                    OR (BINARY kind = 'add_exit' AND BINARY before_status = 'open' AND BINARY after_status = 'completed')
                    OR (BINARY kind = 'approve_auto_close' AND BINARY before_status = 'pending_review' AND BINARY after_status = 'completed')
                    OR (BINARY kind = 'void' AND BINARY before_status IN ('open', 'completed', 'pending_review') AND BINARY after_status = 'voided')
                ),
                CONSTRAINT chk_attendance_adjustments_snapshot CHECK (
                    ((BINARY after_status = 'open' AND after_end_at_utc IS NULL) OR (BINARY after_status IN ('completed', 'pending_review') AND after_end_at_utc IS NOT NULL)
                        OR BINARY after_status = 'voided')
                    AND (before_status IS NULL OR (BINARY before_status = 'open' AND before_end_at_utc IS NULL)
                        OR (BINARY before_status IN ('completed', 'pending_review') AND before_end_at_utc IS NOT NULL))
                    AND (set_start_at_utc IS NULL OR (after_start_at_utc = set_start_at_utc AND after_work_date = set_work_date))
                    AND (set_start_at_utc IS NOT NULL OR (after_start_at_utc = before_start_at_utc AND after_work_date = before_work_date))
                    AND (set_end_at_utc IS NULL OR after_end_at_utc = set_end_at_utc)
                    AND (set_end_at_utc IS NOT NULL OR before_status IS NULL OR after_end_at_utc <=> before_end_at_utc)
                ),
                CONSTRAINT chk_attendance_adjustments_interval CHECK (
                    after_end_at_utc IS NULL OR (after_end_at_utc > after_start_at_utc AND after_end_at_utc <= after_start_at_utc + INTERVAL 24 HOUR)
                ),
                CONSTRAINT chk_attendance_adjustments_time CHECK (
                    created_at >= '1000-01-01 00:00:00' AND after_work_date >= '1000-01-01' AND after_start_at_utc <= created_at
                    AND (set_end_at_utc IS NULL OR set_end_at_utc <= created_at)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        // The original start key is re-created unchanged around the nullability change; an HR-created session has no clock in.
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
                DROP FOREIGN KEY attendance_sessions_start_fk,
                DROP CONSTRAINT chk_attendance_sessions_endpoints,
                DROP CONSTRAINT chk_attendance_sessions_status,
                DROP CONSTRAINT chk_attendance_sessions_auto_close
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
                MODIFY start_event_id BIGINT UNSIGNED NULL,
                ADD COLUMN original_end_at_utc DATETIME(6) NULL AFTER end_event_type,
                ADD COLUMN anchor_id BIGINT UNSIGNED NULL AFTER open_user_id,
                ADD COLUMN anchor_origin VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER anchor_id,
                ADD COLUMN origin_adjustment_id BIGINT UNSIGNED NULL AFTER anchor_origin,
                ADD COLUMN origin_kind VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER origin_adjustment_id,
                ADD COLUMN start_adjustment_id BIGINT UNSIGNED NULL AFTER origin_kind,
                ADD COLUMN adj_start_at_utc DATETIME(6) NULL AFTER start_adjustment_id,
                ADD COLUMN adj_work_date DATE NULL AFTER adj_start_at_utc,
                ADD COLUMN end_adjustment_id BIGINT UNSIGNED NULL AFTER adj_work_date,
                ADD COLUMN adj_end_at_utc DATETIME(6) NULL AFTER end_adjustment_id,
                ADD COLUMN approval_adjustment_id BIGINT UNSIGNED NULL AFTER adj_end_at_utc,
                ADD COLUMN approval_kind VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER approval_adjustment_id,
                ADD COLUMN void_adjustment_id BIGINT UNSIGNED NULL AFTER approval_kind,
                ADD COLUMN void_kind VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER void_adjustment_id,
                ADD COLUMN auto_close_basis_adjustment_id BIGINT UNSIGNED NULL AFTER void_kind,
                ADD COLUMN auto_close_basis_at_utc DATETIME(6) NULL AFTER auto_close_basis_adjustment_id
            SQL);
        // The snapshot of each existing original exit comes from its verified movement; the new key below proves it.
        DB::statement('UPDATE attendance_sessions JOIN attendance_events AS ended ON ended.id = attendance_sessions.end_event_id SET attendance_sessions.original_end_at_utc = ended.occurred_at_utc');
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
                ADD COLUMN effective_work_date DATE GENERATED ALWAYS AS (COALESCE(adj_work_date, work_date)) STORED AFTER auto_close_basis_at_utc,
                ADD COLUMN effective_start_at_utc DATETIME(6) GENERATED ALWAYS AS (COALESCE(adj_start_at_utc, opened_at_utc)) STORED AFTER effective_work_date,
                ADD COLUMN effective_end_at_utc DATETIME(6) GENERATED ALWAYS AS (COALESCE(adj_end_at_utc, original_end_at_utc)) STORED AFTER effective_start_at_utc
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
                ADD UNIQUE KEY attendance_sessions_anchor_unique (anchor_id),
                ADD KEY attendance_sessions_anchor_scope_index (anchor_id, user_id, department_id, work_date, session_type, anchor_origin),
                ADD KEY attendance_sessions_anchor_start_index (anchor_id, start_event_id),
                ADD KEY attendance_sessions_origin_index (origin_adjustment_id, anchor_id, origin_kind, opened_at_utc, work_date),
                ADD KEY attendance_sessions_start_adjustment_index (start_adjustment_id, anchor_id, adj_start_at_utc, adj_work_date),
                ADD KEY attendance_sessions_end_adjustment_index (end_adjustment_id, anchor_id, adj_end_at_utc),
                ADD KEY attendance_sessions_approval_index (approval_adjustment_id, anchor_id, approval_kind),
                ADD KEY attendance_sessions_void_index (void_adjustment_id, anchor_id, void_kind),
                ADD KEY attendance_sessions_basis_index (auto_close_basis_adjustment_id, anchor_id, auto_close_basis_at_utc),
                ADD KEY attendance_sessions_original_end_index (end_event_id, user_id, department_id, work_date, session_type, end_event_type, original_end_at_utc),
                ADD KEY attendance_sessions_user_effective_day (user_id, effective_work_date, status, id),
                ADD KEY attendance_sessions_department_effective_day (department_id, effective_work_date, session_type, status, id)
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
                ADD CONSTRAINT attendance_sessions_start_fk FOREIGN KEY (start_event_id, user_id, department_id, work_date, session_type, start_event_type, opened_at_utc)
                    REFERENCES attendance_events (id, user_id, department_id, work_date, session_type, event_type, occurred_at_utc) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_original_end_fk FOREIGN KEY (end_event_id, user_id, department_id, work_date, session_type, end_event_type, original_end_at_utc)
                    REFERENCES attendance_events (id, user_id, department_id, work_date, session_type, event_type, occurred_at_utc) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_anchor_fk FOREIGN KEY (anchor_id, user_id, department_id, work_date, session_type, anchor_origin)
                    REFERENCES attendance_session_anchors (id, user_id, department_id, work_date, session_type, origin) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_anchor_start_fk FOREIGN KEY (anchor_id, start_event_id)
                    REFERENCES attendance_session_anchors (id, original_start_event_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_origin_fk FOREIGN KEY (origin_adjustment_id, anchor_id)
                    REFERENCES attendance_adjustments (id, anchor_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_origin_value_fk FOREIGN KEY (origin_adjustment_id, anchor_id, origin_kind, opened_at_utc, work_date)
                    REFERENCES attendance_adjustments (id, anchor_id, kind, set_start_at_utc, set_work_date) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_start_adjustment_fk FOREIGN KEY (start_adjustment_id, anchor_id)
                    REFERENCES attendance_adjustments (id, anchor_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_start_value_fk FOREIGN KEY (start_adjustment_id, anchor_id, adj_start_at_utc, adj_work_date)
                    REFERENCES attendance_adjustments (id, anchor_id, set_start_at_utc, set_work_date) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_end_adjustment_fk FOREIGN KEY (end_adjustment_id, anchor_id)
                    REFERENCES attendance_adjustments (id, anchor_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_end_value_fk FOREIGN KEY (end_adjustment_id, anchor_id, adj_end_at_utc)
                    REFERENCES attendance_adjustments (id, anchor_id, set_end_at_utc) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_approval_fk FOREIGN KEY (approval_adjustment_id, anchor_id)
                    REFERENCES attendance_adjustments (id, anchor_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_approval_kind_fk FOREIGN KEY (approval_adjustment_id, anchor_id, approval_kind)
                    REFERENCES attendance_adjustments (id, anchor_id, kind) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_void_fk FOREIGN KEY (void_adjustment_id, anchor_id)
                    REFERENCES attendance_adjustments (id, anchor_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_void_kind_fk FOREIGN KEY (void_adjustment_id, anchor_id, void_kind)
                    REFERENCES attendance_adjustments (id, anchor_id, kind) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_basis_fk FOREIGN KEY (auto_close_basis_adjustment_id, anchor_id)
                    REFERENCES attendance_adjustments (id, anchor_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_basis_value_fk FOREIGN KEY (auto_close_basis_adjustment_id, anchor_id, auto_close_basis_at_utc)
                    REFERENCES attendance_adjustments (id, anchor_id, set_start_at_utc) ON DELETE RESTRICT ON UPDATE RESTRICT
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
                ADD CONSTRAINT chk_attendance_sessions_endpoints CHECK (
                    BINARY start_event_type = 'clock_in' AND (end_event_id IS NULL) = (end_event_type IS NULL) AND (end_event_id IS NULL) = (original_end_at_utc IS NULL)
                    AND (end_event_type IS NULL OR BINARY end_event_type = 'clock_out') AND (end_event_id IS NULL OR end_event_id <> start_event_id)
                ),
                ADD CONSTRAINT chk_attendance_sessions_sources CHECK (
                    (anchor_id IS NULL) = (anchor_origin IS NULL) AND (anchor_origin IS NULL OR BINARY anchor_origin IN ('employee', 'hr'))
                    AND (start_event_id IS NULL) = (origin_adjustment_id IS NOT NULL)
                    AND (origin_adjustment_id IS NOT NULL) = (anchor_origin IS NOT NULL AND BINARY anchor_origin = 'hr')
                    AND (origin_adjustment_id IS NULL) = (origin_kind IS NULL) AND (origin_kind IS NULL OR BINARY origin_kind = 'add_session')
                    AND (start_adjustment_id IS NULL) = (adj_start_at_utc IS NULL) AND (start_adjustment_id IS NULL) = (adj_work_date IS NULL)
                    AND (end_adjustment_id IS NULL) = (adj_end_at_utc IS NULL)
                    AND (approval_adjustment_id IS NULL) = (approval_kind IS NULL) AND (approval_kind IS NULL OR BINARY approval_kind = 'approve_auto_close')
                    AND (void_adjustment_id IS NULL) = (void_kind IS NULL) AND (void_kind IS NULL OR BINARY void_kind = 'void')
                    AND (auto_close_basis_adjustment_id IS NULL) = (auto_close_basis_at_utc IS NULL)
                    AND (anchor_id IS NOT NULL OR COALESCE(start_adjustment_id, end_adjustment_id, approval_adjustment_id, void_adjustment_id, auto_close_basis_adjustment_id) IS NULL)
                ),
                ADD CONSTRAINT chk_attendance_sessions_status CHECK (
                    (BINARY status = 'open' AND end_event_id IS NULL AND end_adjustment_id IS NULL AND auto_closed_at_utc IS NULL
                        AND approval_adjustment_id IS NULL AND void_adjustment_id IS NULL)
                    OR (BINARY status = 'completed' AND (end_event_id IS NOT NULL OR end_adjustment_id IS NOT NULL) AND void_adjustment_id IS NULL
                        AND (auto_closed_at_utc IS NULL) = (approval_adjustment_id IS NULL) AND (approval_adjustment_id IS NULL OR end_adjustment_id IS NOT NULL))
                    OR (BINARY status = 'pending_review' AND end_event_id IS NOT NULL AND auto_closed_at_utc IS NOT NULL
                        AND approval_adjustment_id IS NULL AND void_adjustment_id IS NULL)
                    OR (BINARY status = 'voided' AND void_adjustment_id IS NOT NULL)
                ),
                ADD CONSTRAINT chk_attendance_sessions_auto_close CHECK (
                    (auto_closed_at_utc IS NULL AND auto_close_basis_adjustment_id IS NULL)
                    OR (auto_closed_at_utc = COALESCE(auto_close_basis_at_utc, opened_at_utc) + INTERVAL 24 HOUR AND auto_closed_at_utc <= updated_at
                        AND original_end_at_utc = auto_closed_at_utc)
                ),
                ADD CONSTRAINT chk_attendance_sessions_interval CHECK (
                    COALESCE(adj_end_at_utc, original_end_at_utc) IS NULL OR (
                        COALESCE(adj_end_at_utc, original_end_at_utc) > COALESCE(adj_start_at_utc, opened_at_utc)
                        AND COALESCE(adj_end_at_utc, original_end_at_utc) <= COALESCE(adj_start_at_utc, opened_at_utc) + INTERVAL 24 HOUR)
                )
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // Checked before any DDL. Every HR-only state needs an anchor, so untouched 65 sessions are the only rows that may stay.
        if (DB::table('attendance_session_anchors')->exists() || DB::table('attendance_adjustments')->exists()) {
            throw new RuntimeException(self::HISTORY);
        }
        // MariaDB may reuse the new longer exit index for 65's end FK and remove its old implicit index.
        // Rebuild both original endpoint FKs below, so dropping 66's indexes also restores the exact 65 keys.
        DB::statement('ALTER TABLE attendance_sessions '.implode(', ', array_map(fn (string $key): string => 'DROP FOREIGN KEY '.$key,
            ['attendance_sessions_start_fk', 'attendance_sessions_end_fk', ...array_keys(self::SESSION_KEYS)])));
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
                DROP CONSTRAINT chk_attendance_sessions_endpoints,
                DROP CONSTRAINT chk_attendance_sessions_sources,
                DROP CONSTRAINT chk_attendance_sessions_status,
                DROP CONSTRAINT chk_attendance_sessions_auto_close,
                DROP CONSTRAINT chk_attendance_sessions_interval
            SQL);
        $indexes = [...array_filter(self::SESSION_KEYS), 'attendance_sessions_anchor_unique', 'attendance_sessions_user_effective_day', 'attendance_sessions_department_effective_day'];
        DB::statement('ALTER TABLE attendance_sessions '.implode(', ', array_map(fn (string $index): string => 'DROP INDEX '.$index, $indexes)));
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
                DROP COLUMN effective_end_at_utc,
                DROP COLUMN effective_start_at_utc,
                DROP COLUMN effective_work_date,
                DROP COLUMN auto_close_basis_at_utc,
                DROP COLUMN auto_close_basis_adjustment_id,
                DROP COLUMN void_kind,
                DROP COLUMN void_adjustment_id,
                DROP COLUMN approval_kind,
                DROP COLUMN approval_adjustment_id,
                DROP COLUMN adj_end_at_utc,
                DROP COLUMN end_adjustment_id,
                DROP COLUMN adj_work_date,
                DROP COLUMN adj_start_at_utc,
                DROP COLUMN start_adjustment_id,
                DROP COLUMN origin_kind,
                DROP COLUMN origin_adjustment_id,
                DROP COLUMN anchor_origin,
                DROP COLUMN anchor_id,
                DROP COLUMN original_end_at_utc,
                MODIFY start_event_id BIGINT UNSIGNED NOT NULL
            SQL);
        // The accepted 65 definitions, restored exactly.
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
                ADD CONSTRAINT attendance_sessions_start_fk FOREIGN KEY (start_event_id, user_id, department_id, work_date, session_type, start_event_type, opened_at_utc)
                    REFERENCES attendance_events (id, user_id, department_id, work_date, session_type, event_type, occurred_at_utc) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT attendance_sessions_end_fk FOREIGN KEY (end_event_id, user_id, department_id, work_date, session_type, end_event_type)
                    REFERENCES attendance_events (id, user_id, department_id, work_date, session_type, event_type) ON DELETE RESTRICT ON UPDATE RESTRICT,
                ADD CONSTRAINT chk_attendance_sessions_endpoints CHECK (
                    BINARY start_event_type = 'clock_in' AND (end_event_id IS NULL) = (end_event_type IS NULL)
                    AND (end_event_type IS NULL OR BINARY end_event_type = 'clock_out') AND (end_event_id IS NULL OR end_event_id <> start_event_id)
                ),
                ADD CONSTRAINT chk_attendance_sessions_status CHECK (
                    (BINARY status = 'open' AND end_event_id IS NULL AND auto_closed_at_utc IS NULL)
                    OR (BINARY status = 'completed' AND end_event_id IS NOT NULL AND auto_closed_at_utc IS NULL)
                    OR (BINARY status = 'pending_review' AND end_event_id IS NOT NULL AND auto_closed_at_utc IS NOT NULL)
                    OR (BINARY status = 'voided' AND end_event_id IS NOT NULL)
                ),
                ADD CONSTRAINT chk_attendance_sessions_auto_close CHECK (
                    auto_closed_at_utc IS NULL OR (auto_closed_at_utc >= opened_at_utc + INTERVAL 24 HOUR AND auto_closed_at_utc <= updated_at)
                )
            SQL);
        DB::statement('DROP TABLE attendance_adjustments');
        DB::statement('DROP TABLE attendance_session_anchors');
        DB::statement('DROP TABLE attendance_hr_locks');
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
