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
        // FIN-ADMIN-FILES (D-282): a version stored while the Staging-only unscanned exception was active carries the moment it
        // was stored, set once in the inserting row. It is not a scan verdict: scan_status stays pending_scan until a real
        // scanner decides, and only DepartmentFileReadiness, with the exception still active on Staging, lets such a version be
        // used. Versions stored without it (every earlier version) keep NULL and stay behind the scan.
        DB::statement(<<<'SQL'
            ALTER TABLE department_file_versions
                ADD COLUMN unscanned_at DATETIME(6) NULL AFTER scanned_at,
                ADD CONSTRAINT chk_department_file_versions_unscanned CHECK (unscanned_at IS NULL OR unscanned_at = created_at)
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('department_file_versions')->whereNotNull('unscanned_at')->exists()) {
            throw new RuntimeException('Refusing rollback of unscanned Staging administrative file versions.');
        }
        DB::statement('ALTER TABLE department_file_versions DROP CONSTRAINT chk_department_file_versions_unscanned, DROP COLUMN unscanned_at');
    }
};
