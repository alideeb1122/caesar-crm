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
        // A file uploaded with an entry correction or a change proposal is proposed until a head accepts that candidate;
        // only then does it become an approved file of the new version. Rejected candidates never publish their files.
        DB::statement(<<<'SQL'
            ALTER TABLE visa_attachments
                DROP CONSTRAINT chk_visa_attachments_context,
                ADD CONSTRAINT chk_visa_attachments_context CHECK (BINARY attachment_context IN ('approved', 'proposed'))
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_attachments')->where('attachment_context', '<>', 'approved')->exists()) {
            throw new RuntimeException('Refusing rollback while proposed visa attachments exist.');
        }
        DB::statement(<<<'SQL'
            ALTER TABLE visa_attachments
                DROP CONSTRAINT chk_visa_attachments_context,
                ADD CONSTRAINT chk_visa_attachments_context CHECK (BINARY attachment_context = 'approved')
            SQL);
    }
};
