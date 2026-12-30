<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Kinds of migration 93, then the RES-B2-30 Owner storage alerts. */
    private const KINDS_BEFORE = <<<'SQL'
        (BINARY kind = 'finance_delivery_failed' AND BINARY source_module IN ('visa', 'reservations'))
        OR (BINARY kind = 'ground_trip_reminder' AND BINARY source_module = 'reservations')
        OR (BINARY kind IN ('calendar_event', 'calendar_scope_removed') AND BINARY source_module = 'calendar')
        OR (BINARY kind IN ('attendance_adjusted', 'attendance_auto_closed', 'attendance_missing_checkin') AND BINARY source_module = 'attendance')
        OR (BINARY kind IN ('attendance_export_ready', 'attendance_export_failed') AND BINARY source_module = 'attendance')
        OR (BINARY kind IN ('announcement_published', 'announcement_withdrawn') AND BINARY source_module = 'announcements')
        OR (BINARY kind IN ('argo_report_submitted', 'argo_report_updated') AND BINARY source_module = 'argo')
        SQL;

    private const STORAGE_KINDS = "'reservation_storage_incident', 'reservation_storage_warning', 'reservation_storage_recovered'";

    private const NULL_DEPARTMENT_BEFORE = "'calendar_event', 'calendar_scope_removed', 'announcement_published', 'announcement_withdrawn'";

    public function up(): void
    {
        $this->checkDriver();
        // RES-B2-30, additive only and resumable step by step (MariaDB commits each ALTER). Every existing row is 'local' through the
        // default, so no row or file is rewritten or moved. offload_pending_at marks a local copy kept while B2 is enabled that
        // waits for the background offload; purged_at marks bytes removed by the monthly cleanup. The row, notices and mail stay.
        if (! $this->columnsInstalled()) {
            DB::statement(<<<'SQL'
                ALTER TABLE reservation_attachments
                    ADD COLUMN storage_backend VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'local' AFTER storage_key,
                    ADD COLUMN offload_pending_at DATETIME(6) NULL AFTER storage_backend,
                    ADD COLUMN purged_at DATETIME(6) NULL AFTER removed_by_user_id,
                    ADD KEY reservation_attachments_cleanup_index (purged_at, created_at, id),
                    ADD KEY reservation_attachments_offload_index (offload_pending_at, id),
                    ADD CONSTRAINT chk_reservation_attachments_storage_backend CHECK (BINARY storage_backend IN ('local', 'b2')),
                    ADD CONSTRAINT chk_reservation_attachments_offload CHECK (offload_pending_at IS NULL OR (BINARY storage_backend = 'local' AND purged_at IS NULL)),
                    ADD CONSTRAINT chk_reservation_attachments_purged CHECK (purged_at IS NULL OR purged_at >= created_at)
                SQL);
        }
        // One state row (created on first use): circuit, measured capacity level and the Owner alert flags that dedupe transitions.
        if (! Schema::hasTable('reservation_storage_state')) {
            DB::statement(<<<'SQL'
                CREATE TABLE reservation_storage_state (
                    id TINYINT UNSIGNED NOT NULL,
                    capacity_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    usage_bytes BIGINT UNSIGNED NULL,
                    measured_at DATETIME(6) NULL,
                    circuit_open_until DATETIME(6) NULL,
                    incident_open TINYINT(1) NOT NULL DEFAULT 0,
                    warned TINYINT(1) NOT NULL DEFAULT 0,
                    updated_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (id),
                    CONSTRAINT chk_reservation_storage_state_singleton CHECK (id = 1),
                    CONSTRAINT chk_reservation_storage_state_level CHECK (capacity_level <= 3),
                    CONSTRAINT chk_reservation_storage_state_flags CHECK (incident_open IN (0, 1) AND warned IN (0, 1))
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
        }
        if (! $this->kindsInstalled()) {
            $kinds = self::KINDS_BEFORE.' OR (BINARY kind IN ('.self::STORAGE_KINDS.") AND BINARY source_module = 'reservations')";
            DB::statement('ALTER TABLE notification_events
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK ('.$kinds.'),
                DROP CONSTRAINT chk_notification_events_department,
                ADD CONSTRAINT chk_notification_events_department CHECK ((BINARY kind IN ('.self::NULL_DEPARTMENT_BEFORE.', '.self::STORAGE_KINDS.')) = (department_id IS NULL))');
        }
    }

    public function down(): void
    {
        $this->checkDriver();
        // Checked before any DDL: storage data or a storage alert keeps this schema; nothing is deleted.
        if (($this->columnsInstalled() && DB::table('reservation_attachments')->where(fn ($data) => $data->where('storage_backend', '<>', 'local')
            ->orWhereNotNull('purged_at')->orWhereNotNull('offload_pending_at'))->exists())
            || DB::table('notification_events')->whereIn('kind', ['reservation_storage_incident', 'reservation_storage_warning', 'reservation_storage_recovered'])->exists()) {
            throw new RuntimeException('Reservation attachment storage data exists. Rollback refused.');
        }
        if ($this->kindsInstalled()) {
            DB::statement('ALTER TABLE notification_events
                DROP CONSTRAINT chk_notification_events_department,
                ADD CONSTRAINT chk_notification_events_department CHECK ((BINARY kind IN ('.self::NULL_DEPARTMENT_BEFORE.')) = (department_id IS NULL)),
                DROP CONSTRAINT chk_notification_events_kind_source,
                ADD CONSTRAINT chk_notification_events_kind_source CHECK ('.self::KINDS_BEFORE.')');
        }
        Schema::dropIfExists('reservation_storage_state');
        if ($this->columnsInstalled()) {
            DB::statement(<<<'SQL'
                ALTER TABLE reservation_attachments
                    DROP CONSTRAINT chk_reservation_attachments_purged,
                    DROP CONSTRAINT chk_reservation_attachments_offload,
                    DROP CONSTRAINT chk_reservation_attachments_storage_backend,
                    DROP KEY reservation_attachments_offload_index,
                    DROP KEY reservation_attachments_cleanup_index,
                    DROP COLUMN purged_at,
                    DROP COLUMN offload_pending_at,
                    DROP COLUMN storage_backend
                SQL);
        }
    }

    private function checkDriver(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }

    private function columnsInstalled(): bool
    {
        $columns = DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'reservation_attachments' AND COLUMN_NAME IN ('storage_backend', 'offload_pending_at', 'purged_at')");

        return match ((int) $columns->n) {
            0 => false,
            3 => true,
            default => throw new RuntimeException('Unexpected reservation attachment storage schema.'),
        };
    }

    /**
     * Both checks name the storage kinds only after this migration. An earlier migration rolled back and reapplied by a schema test
     * rewrites them without these kinds; up() then simply applies this change again.
     */
    private function kindsInstalled(): bool
    {
        $checks = DB::select("SELECT CHECK_CLAUSE AS clause FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
            AND TABLE_NAME = 'notification_events' AND CONSTRAINT_NAME IN ('chk_notification_events_kind_source', 'chk_notification_events_department')");

        return count(array_filter($checks, fn (object $check): bool => str_contains((string) $check->clause, 'reservation_storage_incident'))) === 2;
    }
};
