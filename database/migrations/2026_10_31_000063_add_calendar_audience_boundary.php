<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * D-266: audience_department_id is the current head-limited publication boundary, separate from the immutable creation
     * department. A head publishes inside its department; only a later Owner retarget may clear the boundary to allow a
     * broader audience, including company. The boundary is either NULL or the creation department, never with company.
     */
    public function up(): void
    {
        $this->requireMariaDb();
        DB::statement(<<<'SQL'
            ALTER TABLE calendar_events
                ADD COLUMN audience_department_id BIGINT UNSIGNED NULL AFTER owner_department_id,
                ADD KEY calendar_events_audience_department (audience_department_id, id),
                ADD CONSTRAINT calendar_events_audience_department_fk FOREIGN KEY (audience_department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT
            SQL);
        DB::statement("UPDATE calendar_events SET audience_department_id = owner_department_id WHERE BINARY creator_role = 'department_head'");
        DB::statement('ALTER TABLE calendar_events DROP CONSTRAINT chk_calendar_events_creator');
        DB::statement(<<<'SQL'
            ALTER TABLE calendar_events
                ADD CONSTRAINT chk_calendar_events_creator CHECK (
                    (BINARY creator_role = 'department_head' AND owner_department_id IS NOT NULL)
                    OR (BINARY creator_role IN ('owner', 'hr') AND owner_department_id IS NULL)
                ),
                ADD CONSTRAINT chk_calendar_events_publication CHECK (version > 1 OR audience_department_id <=> owner_department_id),
                ADD CONSTRAINT chk_calendar_events_boundary CHECK (
                    audience_department_id IS NULL OR (audience_department_id <=> owner_department_id AND BINARY audience <> 'company')
                )
            SQL);
    }

    public function down(): void
    {
        $this->requireMariaDb();
        // An expanded head-origin event cannot satisfy the original creator CHECK; refuse instead of rewriting history.
        if (DB::table('calendar_events')->exists()) {
            throw new RuntimeException('Refusing rollback of populated calendar audience boundary.');
        }
        DB::statement('ALTER TABLE calendar_events DROP CONSTRAINT chk_calendar_events_boundary, DROP CONSTRAINT chk_calendar_events_publication, DROP CONSTRAINT chk_calendar_events_creator, DROP FOREIGN KEY calendar_events_audience_department_fk');
        DB::statement(<<<'SQL'
            ALTER TABLE calendar_events
                DROP INDEX calendar_events_audience_department,
                DROP COLUMN audience_department_id,
                ADD CONSTRAINT chk_calendar_events_creator CHECK (
                    (BINARY creator_role = 'department_head' AND owner_department_id IS NOT NULL AND BINARY audience <> 'company')
                    OR (BINARY creator_role IN ('owner', 'hr') AND owner_department_id IS NULL)
                )
            SQL);
    }

    private function requireMariaDb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
    }
};
