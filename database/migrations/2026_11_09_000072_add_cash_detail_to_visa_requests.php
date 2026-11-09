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
        // S14-B: how a cash payment was received. Both NULL is the only shape for on account, installment and every row saved
        // before this column existed (shown as not recorded); nothing is backfilled. A recorded method needs its location's exact branch.
        // MariaDB accepts a CHECK that evaluates to NULL, so every nullable column is guarded by IS NULL / IS NOT NULL before it
        // is compared; each branch is then strictly TRUE or FALSE. A channel always needs a method, and a method its location.
        DB::statement(<<<'SQL'
            ALTER TABLE visa_requests
                ADD COLUMN cash_method VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER cash_location,
                ADD COLUMN cash_channel VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER cash_method,
                ADD CONSTRAINT chk_visa_requests_cash_detail CHECK (
                    (cash_method IS NULL AND cash_channel IS NULL)
                    OR (BINARY payment_status = 'cash_customer' AND cash_location IS NOT NULL AND cash_method IS NOT NULL AND (
                        (cash_channel IS NULL AND BINARY cash_method = 'cash' AND BINARY cash_location IN ('syria', 'erbil', 'uae'))
                        OR (cash_channel IS NULL AND BINARY cash_method = 'bank' AND BINARY cash_location = 'uae')
                        OR (cash_channel IS NOT NULL AND BINARY cash_method = 'transfer' AND (
                            (BINARY cash_location = 'syria' AND BINARY cash_channel IN ('sham_cash', 'hawala'))
                            OR (BINARY cash_location = 'erbil' AND BINARY cash_channel IN ('fib', 'super_qi', 'hawala'))
                        ))
                    ))
                )
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // A recorded method or channel has nowhere to go; frozen version snapshots and finance notices keep their own copies.
        if (DB::table('visa_requests')->whereNotNull('cash_method')->orWhereNotNull('cash_channel')->exists()) {
            throw new RuntimeException('Refusing rollback of cash detail on visa requests that record a cash method or channel.');
        }
        DB::statement(<<<'SQL'
            ALTER TABLE visa_requests
                DROP CONSTRAINT chk_visa_requests_cash_detail,
                DROP COLUMN cash_channel,
                DROP COLUMN cash_method
            SQL);
    }
};
