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
        // MariaDB revalidates the existing name CHECKs during ALTER. Binary LF comparison keeps their exact rule while
        // avoiding CHAR(10)'s stored connection collation conflicting with the filename column's collation.
        DB::statement(<<<'SQL'
            ALTER TABLE visa_attachments
                DROP CONSTRAINT chk_visa_attachments_context,
                DROP CONSTRAINT chk_visa_attachments_original_name,
                DROP CONSTRAINT chk_visa_attachments_safe_name,
                ADD CONSTRAINT chk_visa_attachments_context CHECK (BINARY attachment_context IN ('approved', 'proposed')),
                ADD CONSTRAINT chk_visa_attachments_original_name CHECK (CHAR_LENGTH(TRIM(original_name)) > 0 AND LOCATE(0x0A, BINARY original_name) = 0),
                ADD CONSTRAINT chk_visa_attachments_safe_name CHECK (CHAR_LENGTH(TRIM(safe_name)) > 0 AND LOCATE(0x0A, BINARY safe_name) = 0)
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
