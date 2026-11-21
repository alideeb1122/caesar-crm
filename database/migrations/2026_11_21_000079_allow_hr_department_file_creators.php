<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->replaceCreatorRoleConstraint("'employee', 'department_head', 'hr'");
    }

    public function down(): void
    {
        if (DB::table('department_files')->where('creator_role_key', 'hr')->exists()) {
            throw new RuntimeException('Refusing rollback of the department file creator constraint while HR files exist.');
        }

        $this->replaceCreatorRoleConstraint("'employee', 'department_head'");
    }

    private function replaceCreatorRoleConstraint(string $roles): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }

        DB::statement("ALTER TABLE department_files DROP CONSTRAINT chk_department_files_role,
            ADD CONSTRAINT chk_department_files_role CHECK (BINARY creator_role_key IN ($roles))");
    }
};
