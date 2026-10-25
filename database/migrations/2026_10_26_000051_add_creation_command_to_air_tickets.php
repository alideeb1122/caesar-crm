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
        // The durable create result: every ticket saved by the create command links its one completed command, so a replay
        // follows a real FK. Nullable only for rows that predate the command; the command always writes it.
        DB::statement(<<<'SQL'
            ALTER TABLE air_tickets
                ADD COLUMN creation_command_id BIGINT UNSIGNED NULL AFTER version,
                ADD UNIQUE KEY air_tickets_creation_command_unique (creation_command_id),
                ADD CONSTRAINT air_tickets_creation_command_foreign FOREIGN KEY (creation_command_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('air_tickets')->whereNotNull('creation_command_id')->exists()) {
            throw new RuntimeException('Refusing rollback of air ticket creation command links.');
        }
        DB::statement('ALTER TABLE air_tickets DROP FOREIGN KEY air_tickets_creation_command_foreign');
        DB::statement('ALTER TABLE air_tickets DROP INDEX air_tickets_creation_command_unique, DROP COLUMN creation_command_id');
    }
};
