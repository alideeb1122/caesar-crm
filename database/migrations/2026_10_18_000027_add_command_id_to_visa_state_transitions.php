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
        if (DB::table('visa_state_transitions')->exists()) {
            throw new RuntimeException('Refusing to add a command reference to populated visa state transitions.');
        }
        // Every status write comes from one recorded command (D-167); replay resolves its request through this key.
        DB::statement(<<<'SQL'
            ALTER TABLE visa_state_transitions
                ADD COLUMN command_id BIGINT UNSIGNED NOT NULL,
                ADD UNIQUE KEY visa_state_transitions_command_unique (command_id),
                ADD CONSTRAINT visa_state_transitions_command_foreign FOREIGN KEY (command_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_state_transitions')->exists()) {
            throw new RuntimeException('Refusing rollback of command references on populated visa state transitions.');
        }
        DB::statement('ALTER TABLE visa_state_transitions DROP FOREIGN KEY visa_state_transitions_command_foreign, DROP COLUMN command_id');
    }
};
