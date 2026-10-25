<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        // Ordinary (issued/change/split) and independent refund tickets (D-072..D-076); a refund has no parent and PNR is not
        // unique. Text lengths follow the reservations source, money uses the CRM DECIMAL(18,3) and counts the TicketFares
        // bound. Profit is derived, never stored. Supplier activity, fare-line agreement with the totals and counts, and the
        // loss confirmation are enforced by the future locked create command, not by this table.
        DB::statement(<<<'SQL'
            CREATE TABLE air_tickets (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                public_id VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                creator_user_id BIGINT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                operation_type VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                payment_status VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                cash_location VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
                customer_type VARCHAR(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                agent_rep_name VARCHAR(190) NULL,
                customer_name VARCHAR(190) NULL,
                passenger_name VARCHAR(190) NOT NULL,
                supplier_id BIGINT UNSIGNED NOT NULL,
                supplier_name_snapshot VARCHAR(190) NOT NULL,
                pnr VARCHAR(50) NOT NULL,
                flight_at_utc DATETIME(6) NOT NULL,
                currency CHAR(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                adult_count BIGINT UNSIGNED NOT NULL,
                child_count BIGINT UNSIGNED NOT NULL,
                infant_count BIGINT UNSIGNED NOT NULL,
                fare_mode VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                total_sale_amount DECIMAL(18,3) NOT NULL,
                total_cost_amount DECIMAL(18,3) NOT NULL,
                refund_to_customer DECIMAL(18,3) NOT NULL,
                refund_from_supplier DECIMAL(18,3) NOT NULL,
                notes TEXT NULL,
                version BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY air_tickets_public_id_unique (public_id),
                UNIQUE KEY air_tickets_id_fare_mode_unique (id, fare_mode),
                KEY air_tickets_creator_created_index (creator_user_id, created_at, id),
                KEY air_tickets_department_created_index (department_id, created_at, id),
                KEY air_tickets_department_operation_created_index (department_id, operation_type, created_at, id),
                KEY air_tickets_pnr_created_index (pnr, created_at, id),
                KEY air_tickets_supplier_created_index (supplier_id, created_at),
                KEY air_tickets_flight_index (flight_at_utc, id),
                CONSTRAINT air_tickets_creator_foreign FOREIGN KEY (creator_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT air_tickets_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT air_tickets_supplier_foreign FOREIGN KEY (supplier_id) REFERENCES reservation_suppliers (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_air_tickets_public_id CHECK (BINARY public_id REGEXP '^TKT-[^[:space:]]+$'),
                CONSTRAINT chk_air_tickets_operation_type CHECK (BINARY operation_type IN ('issued', 'change', 'full_refund', 'partial_refund', 'split')),
                CONSTRAINT chk_air_tickets_payment_status CHECK (BINARY payment_status IN ('cash_payment', 'installment')),
                CONSTRAINT chk_air_tickets_customer_type CHECK (BINARY customer_type IN ('cash_customer', 'agent_representative')),
                CONSTRAINT chk_air_tickets_cash_location CHECK (
                    (BINARY payment_status = 'cash_payment' AND cash_location IS NOT NULL AND BINARY cash_location IN ('syria', 'erbil', 'uae'))
                    OR (BINARY payment_status = 'installment' AND cash_location IS NULL)
                ),
                CONSTRAINT chk_air_tickets_agent_rep_name CHECK (
                    (BINARY customer_type = 'agent_representative' AND agent_rep_name IS NOT NULL AND CHAR_LENGTH(TRIM(agent_rep_name)) > 0)
                    OR (BINARY customer_type = 'cash_customer' AND agent_rep_name IS NULL)
                ),
                CONSTRAINT chk_air_tickets_customer_name CHECK (
                    (customer_name IS NOT NULL AND CHAR_LENGTH(TRIM(customer_name)) > 0)
                    OR (customer_name IS NULL AND BINARY customer_type = 'agent_representative')
                ),
                CONSTRAINT chk_air_tickets_passenger_name CHECK (CHAR_LENGTH(TRIM(passenger_name)) > 0),
                CONSTRAINT chk_air_tickets_supplier_name_snapshot CHECK (CHAR_LENGTH(TRIM(supplier_name_snapshot)) > 0),
                CONSTRAINT chk_air_tickets_pnr CHECK (CHAR_LENGTH(TRIM(pnr)) > 0),
                CONSTRAINT chk_air_tickets_currency CHECK (BINARY currency IN ('USD', 'AED', 'JOD', 'SYP', 'IQD')),
                CONSTRAINT chk_air_tickets_counts CHECK (
                    adult_count <= 999999999999999999 AND child_count <= 999999999999999999 AND infant_count <= 999999999999999999
                    AND (adult_count > 0 OR child_count > 0 OR infant_count > 0)
                ),
                CONSTRAINT chk_air_tickets_fare_mode CHECK (BINARY fare_mode IN ('total_only', 'per_category')),
                CONSTRAINT chk_air_tickets_amounts CHECK (
                    total_sale_amount >= 0 AND total_cost_amount >= 0 AND refund_to_customer >= 0 AND refund_from_supplier >= 0
                ),
                CONSTRAINT chk_air_tickets_operation_amounts CHECK (
                    (BINARY operation_type IN ('issued', 'change', 'split') AND refund_to_customer = 0 AND refund_from_supplier = 0)
                    OR (BINARY operation_type IN ('full_refund', 'partial_refund') AND total_sale_amount = 0 AND total_cost_amount = 0 AND BINARY fare_mode = 'total_only')
                ),
                CONSTRAINT chk_air_tickets_notes CHECK (notes IS NULL OR CHAR_LENGTH(TRIM(notes)) > 0),
                CONSTRAINT chk_air_tickets_version CHECK (version >= 1)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('air_tickets')->exists()) {
            throw new RuntimeException('Refusing rollback of populated air tickets.');
        }
        Schema::drop('air_tickets');
    }
};
