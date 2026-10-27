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
        // Internal ground transport orders (S-07-C1), a sibling of air_tickets and never a ticket type. Payment, customer,
        // currency and name bounds follow the ticket contract; routes use TEXT without an invented 190-character cap.
        // There are no fare modes, counts, PNR or refund fields.
        // Profit is derived, never stored; no arrival confirmation, finance status or reminder state lives here. Every row is
        // written by the create command, so its link to command_attempts is required from the start. Route distinctness
        // after NFKC/case normalization and the loss confirmation belong to the command; the table keeps a binary guard.
        DB::statement(<<<'SQL'
            CREATE TABLE ground_transport_orders (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                public_id VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                creator_user_id BIGINT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                payment_status VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                cash_location VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
                customer_type VARCHAR(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                agent_rep_name VARCHAR(190) NULL,
                customer_name VARCHAR(190) NULL,
                passenger_name VARCHAR(190) NOT NULL,
                supplier_id BIGINT UNSIGNED NOT NULL,
                supplier_name_snapshot VARCHAR(190) NOT NULL,
                origin_location TEXT NOT NULL,
                destination_location TEXT NOT NULL,
                trip_at_utc DATETIME(6) NOT NULL,
                reminder_offset_hours TINYINT UNSIGNED NOT NULL,
                currency CHAR(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                total_sale_amount DECIMAL(18,3) NOT NULL,
                total_cost_amount DECIMAL(18,3) NOT NULL,
                notes TEXT NULL,
                version BIGINT UNSIGNED NOT NULL,
                creation_command_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY ground_transport_orders_public_id_unique (public_id),
                UNIQUE KEY ground_transport_orders_creation_command_unique (creation_command_id),
                KEY ground_transport_orders_creator_created_index (creator_user_id, created_at, id),
                KEY ground_transport_orders_department_created_index (department_id, created_at, id),
                KEY ground_transport_orders_supplier_created_index (supplier_id, created_at),
                KEY ground_transport_orders_trip_index (trip_at_utc, id),
                CONSTRAINT ground_transport_orders_creator_foreign FOREIGN KEY (creator_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT ground_transport_orders_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT ground_transport_orders_supplier_foreign FOREIGN KEY (supplier_id) REFERENCES reservation_suppliers (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT ground_transport_orders_creation_command_foreign FOREIGN KEY (creation_command_id) REFERENCES command_attempts (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_ground_transport_orders_public_id CHECK (BINARY public_id REGEXP '^GRD-[0-9]{4}-[0-9]{6,}$'),
                CONSTRAINT chk_ground_transport_orders_payment_status CHECK (BINARY payment_status IN ('cash_payment', 'installment')),
                CONSTRAINT chk_ground_transport_orders_customer_type CHECK (BINARY customer_type IN ('cash_customer', 'agent_representative')),
                CONSTRAINT chk_ground_transport_orders_cash_location CHECK (
                    (BINARY payment_status = 'cash_payment' AND cash_location IS NOT NULL AND BINARY cash_location IN ('syria', 'erbil', 'uae'))
                    OR (BINARY payment_status = 'installment' AND cash_location IS NULL)
                ),
                CONSTRAINT chk_ground_transport_orders_agent_rep_name CHECK (
                    (BINARY customer_type = 'agent_representative' AND agent_rep_name IS NOT NULL AND CHAR_LENGTH(TRIM(agent_rep_name)) > 0)
                    OR (BINARY customer_type = 'cash_customer' AND agent_rep_name IS NULL)
                ),
                CONSTRAINT chk_ground_transport_orders_customer_name CHECK (
                    (customer_name IS NOT NULL AND CHAR_LENGTH(TRIM(customer_name)) > 0)
                    OR (customer_name IS NULL AND BINARY customer_type = 'agent_representative')
                ),
                CONSTRAINT chk_ground_transport_orders_passenger_name CHECK (CHAR_LENGTH(TRIM(passenger_name)) > 0),
                CONSTRAINT chk_ground_transport_orders_supplier_name_snapshot CHECK (CHAR_LENGTH(TRIM(supplier_name_snapshot)) > 0),
                CONSTRAINT chk_ground_transport_orders_route CHECK (
                    CHAR_LENGTH(TRIM(origin_location)) > 0 AND CHAR_LENGTH(TRIM(destination_location)) > 0
                    AND BINARY origin_location <> BINARY destination_location
                ),
                CONSTRAINT chk_ground_transport_orders_reminder_offset CHECK (reminder_offset_hours IN (12, 24)),
                CONSTRAINT chk_ground_transport_orders_currency CHECK (BINARY currency IN ('USD', 'AED', 'JOD', 'SYP', 'IQD')),
                CONSTRAINT chk_ground_transport_orders_amounts CHECK (total_sale_amount >= 0 AND total_cost_amount >= 0),
                CONSTRAINT chk_ground_transport_orders_notes CHECK (notes IS NULL OR CHAR_LENGTH(TRIM(notes)) > 0),
                CONSTRAINT chk_ground_transport_orders_version CHECK (version >= 1)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('ground_transport_orders')->exists()) {
            throw new RuntimeException('Refusing rollback of populated ground transport orders.');
        }
        Schema::drop('ground_transport_orders');
    }
};
