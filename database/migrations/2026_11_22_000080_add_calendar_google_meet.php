<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CAL-GOOGLE-MEET: the explicit meeting label, the single dedicated organizer connection (row id 1, encrypted refresh token
     * only, never an access token) and one Google event per CRM meeting. The Google event ID is chosen by the CRM before the
     * first call and doubles as the conference requestId, so a retried insert can never create a second event or link.
     */
    public function up(): void
    {
        $this->requireMariaDb();
        $this->replaceLabelConstraint("'business', 'administrative', 'occasion', 'other', 'meeting'");
        DB::statement(<<<'SQL'
            CREATE TABLE google_meet_connections (
                id TINYINT UNSIGNED NOT NULL,
                google_subject VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                organizer_email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
                refresh_token_encrypted TEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                scopes VARCHAR(1000) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                connected_by_user_id BIGINT UNSIGNED NOT NULL,
                connected_at DATETIME(6) NOT NULL,
                reauth_required_at DATETIME(6) NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT google_meet_connections_owner_fk FOREIGN KEY (connected_by_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_google_meet_connections_single CHECK (id = 1),
                CONSTRAINT chk_google_meet_connections_values CHECK (
                    CHAR_LENGTH(google_subject) > 0 AND CHAR_LENGTH(organizer_email) > 0 AND CHAR_LENGTH(refresh_token_encrypted) > 0
                    AND updated_at >= connected_at
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE google_meet_events (
                calendar_event_id BIGINT UNSIGNED NOT NULL,
                google_event_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                desired_version BIGINT UNSIGNED NOT NULL,
                synced_version BIGINT UNSIGNED NULL,
                state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                meet_url VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                conference_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                remote_created_at DATETIME(6) NULL,
                attempts INT UNSIGNED NOT NULL,
                last_error VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
                next_attempt_at DATETIME(6) NOT NULL,
                claim_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
                claimed_until DATETIME(6) NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (calendar_event_id),
                UNIQUE KEY google_meet_events_google_unique (google_event_id),
                KEY google_meet_events_due (state, next_attempt_at, calendar_event_id),
                CONSTRAINT google_meet_events_event_fk FOREIGN KEY (calendar_event_id) REFERENCES calendar_events (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_google_meet_events_state CHECK (BINARY state IN ('pending', 'synced', 'failed')),
                CONSTRAINT chk_google_meet_events_id CHECK (google_event_id REGEXP '^[a-v0-9]{5,64}$'),
                CONSTRAINT chk_google_meet_events_url CHECK (meet_url IS NULL OR meet_url REGEXP '^https://meet[.]google[.]com/[a-z]{3}-[a-z]{4}-[a-z]{3}$'),
                CONSTRAINT chk_google_meet_events_versions CHECK (desired_version >= 1 AND (synced_version IS NULL OR synced_version <= desired_version)),
                CONSTRAINT chk_google_meet_events_claim CHECK ((claim_token IS NULL) = (claimed_until IS NULL)),
                CONSTRAINT chk_google_meet_events_synced CHECK (BINARY state <> 'synced' OR synced_version = desired_version)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // A meeting or a link record is history; refuse before any DDL instead of relabelling or dropping it.
        if (DB::table('google_meet_events')->exists() || DB::table('google_meet_connections')->exists()
            || DB::table('calendar_events')->where('label', 'meeting')->exists()) {
            throw new RuntimeException('Refusing rollback of populated Google Meet calendar data.');
        }
        Schema::drop('google_meet_events');
        Schema::drop('google_meet_connections');
        $this->replaceLabelConstraint("'business', 'administrative', 'occasion', 'other'");
    }

    private function replaceLabelConstraint(string $labels): void
    {
        DB::statement("ALTER TABLE calendar_events DROP CONSTRAINT chk_calendar_events_label,
            ADD CONSTRAINT chk_calendar_events_label CHECK (BINARY label IN ($labels))");
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
