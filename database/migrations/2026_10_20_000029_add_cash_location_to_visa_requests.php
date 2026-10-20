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
        // D-251: on_account and agency are added beside the historical installment and agent_representative values,
        // which stay readable and are never converted. Historical rows keep a NULL location: nothing is guessed.
        DB::statement(<<<'SQL'
            ALTER TABLE visa_requests
                ADD COLUMN cash_location VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER payment_status,
                DROP CONSTRAINT chk_visa_requests_payment_status,
                DROP CONSTRAINT chk_visa_requests_customer_type,
                ADD CONSTRAINT chk_visa_requests_payment_status CHECK (BINARY payment_status IN ('cash_customer', 'installment', 'on_account')),
                ADD CONSTRAINT chk_visa_requests_customer_type CHECK (BINARY customer_type IN ('agent_representative', 'regular_customer', 'agency')),
                ADD CONSTRAINT chk_visa_requests_cash_location CHECK (
                    cash_location IS NULL
                    OR (BINARY payment_status = 'cash_customer' AND BINARY cash_location IN ('syria', 'erbil', 'uae'))
                )
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // The original constraints cannot hold the new values, and a recorded location has nowhere to go.
        if (DB::table('visa_requests')->whereNotNull('cash_location')->orWhere('payment_status', 'on_account')->orWhere('customer_type', 'agency')->exists()) {
            throw new RuntimeException('Refusing rollback of cash location on visa requests that use cash location, on_account or agency.');
        }
        DB::statement(<<<'SQL'
            ALTER TABLE visa_requests
                DROP CONSTRAINT chk_visa_requests_cash_location,
                DROP CONSTRAINT chk_visa_requests_payment_status,
                DROP CONSTRAINT chk_visa_requests_customer_type,
                ADD CONSTRAINT chk_visa_requests_payment_status CHECK (BINARY payment_status IN ('cash_customer', 'installment')),
                ADD CONSTRAINT chk_visa_requests_customer_type CHECK (BINARY customer_type IN ('agent_representative', 'regular_customer')),
                DROP COLUMN cash_location
            SQL);
    }
};
