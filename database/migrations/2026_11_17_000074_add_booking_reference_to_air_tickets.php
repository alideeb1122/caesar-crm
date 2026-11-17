<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // TKT-PDF-INTAKE: an optional booking reference, separate from the airline PNR and never derived from it. NULL is every
        // ticket saved before this column and every ticket without one; nothing is backfilled. Like the PNR it is not unique
        // and is searched within the reader's existing ticket scope.
        DB::statement(<<<'SQL'
            ALTER TABLE air_tickets
                ADD COLUMN booking_reference VARCHAR(50) NULL AFTER pnr,
                ADD KEY air_tickets_booking_reference_created_index (booking_reference, created_at, id),
                ADD CONSTRAINT chk_air_tickets_booking_reference CHECK (booking_reference IS NULL OR CHAR_LENGTH(TRIM(booking_reference)) > 0)
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // A correction may clear the current value while an earlier revision still records one.
        $current = DB::table('air_tickets')->whereNotNull('booking_reference')->exists();
        $historical = DB::table('reservation_revisions')->whereRaw(<<<'SQL'
            JSON_TYPE(JSON_EXTRACT(before_snapshot, '$.booking_reference')) = 'STRING'
            OR JSON_TYPE(JSON_EXTRACT(after_snapshot, '$.booking_reference')) = 'STRING'
            SQL)->exists();
        if ($current || $historical) {
            throw new RuntimeException('Refusing rollback of booking references on air tickets that record them.');
        }
        DB::statement(<<<'SQL'
            ALTER TABLE air_tickets
                DROP CONSTRAINT chk_air_tickets_booking_reference,
                DROP INDEX air_tickets_booking_reference_created_index,
                DROP COLUMN booking_reference
            SQL);
    }
};
