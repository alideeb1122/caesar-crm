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
        // A required column has no honest backfill value, so existing rows block the change instead of being guessed.
        if (DB::table('visa_requests')->exists()) {
            throw new RuntimeException('Refusing to add preparation status to populated visa requests.');
        }
        // D-163: creation writes preparing; only a future completed-scan path may write ready.
        DB::statement(<<<'SQL'
            ALTER TABLE visa_requests
                ADD COLUMN preparation_status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                ADD CONSTRAINT chk_visa_requests_preparation_status CHECK (BINARY preparation_status IN ('preparing', 'ready'))
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_requests')->exists()) {
            throw new RuntimeException('Refusing rollback of preparation status on populated visa requests.');
        }
        DB::statement('ALTER TABLE visa_requests DROP CONSTRAINT chk_visa_requests_preparation_status, DROP COLUMN preparation_status');
    }
};
