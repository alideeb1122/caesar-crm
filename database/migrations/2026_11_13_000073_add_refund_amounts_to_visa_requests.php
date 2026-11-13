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
        // S15-VISA-FIN: the amounts of a refundable rejection, entered beside the original sale and cost, which stay as recorded.
        // Both NULL is every request that is not rejected and every rejection approved before these columns existed (shown as
        // not recorded); nothing is backfilled. Recorded amounts come as a pair, non-negative, and only on a refundable rejection.
        DB::statement(<<<'SQL'
            ALTER TABLE visa_requests
                ADD COLUMN refund_to_customer DECIMAL(18,3) NULL AFTER cost_amount,
                ADD COLUMN refund_from_supplier DECIMAL(18,3) NULL AFTER refund_to_customer,
                ADD CONSTRAINT chk_visa_requests_refund CHECK (
                    (refund_to_customer IS NULL AND refund_from_supplier IS NULL)
                    OR (refund_to_customer IS NOT NULL AND refund_from_supplier IS NOT NULL
                        AND refund_to_customer >= 0 AND refund_from_supplier >= 0 AND BINARY status = 'rejected')
                )
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // A later status may clear the current pair while an older approved version still records it.
        $current = DB::table('visa_requests')->whereNotNull('refund_to_customer')->orWhereNotNull('refund_from_supplier')->exists();
        $historical = DB::table('visa_request_versions')->whereRaw(<<<'SQL'
            JSON_TYPE(JSON_EXTRACT(approved_snapshot, '$.refund_to_customer')) = 'STRING'
            OR JSON_TYPE(JSON_EXTRACT(approved_snapshot, '$.refund_from_supplier')) = 'STRING'
            SQL)->exists();
        if ($current || $historical) {
            throw new RuntimeException('Refusing rollback of refund amounts on visa requests that record them.');
        }
        DB::statement(<<<'SQL'
            ALTER TABLE visa_requests
                DROP CONSTRAINT chk_visa_requests_refund,
                DROP COLUMN refund_from_supplier,
                DROP COLUMN refund_to_customer
            SQL);
    }
};
