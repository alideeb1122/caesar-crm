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
        // The employee's optional note belongs to each submitted proposal (VISA_WORKFLOW_SPEC ب.2); it never rewrites the
        // request's initial notes. NULL means no note; a stored note has visible text and no control character except a line break.
        DB::statement(<<<'SQL'
            ALTER TABLE visa_change_proposals
                ADD COLUMN employee_note TEXT NULL AFTER attachment_ids_snapshot,
                ADD CONSTRAINT chk_visa_change_proposals_employee_note CHECK (
                    employee_note IS NULL
                    OR (employee_note REGEXP '[^[:space:]]' AND REPLACE(employee_note, CHAR(10 USING utf8mb4), '') NOT REGEXP '[[:cntrl:]]')
                )
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_change_proposals')->exists()) {
            throw new RuntimeException('Refusing rollback of employee notes on populated visa change proposals.');
        }
        DB::statement('ALTER TABLE visa_change_proposals DROP CONSTRAINT chk_visa_change_proposals_employee_note, DROP COLUMN employee_note');
    }
};
