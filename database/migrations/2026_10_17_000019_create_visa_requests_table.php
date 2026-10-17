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
        // MariaDB accepts a CHECK that evaluates to NULL, so every nullable operand is guarded by IS NULL tests.
        // BINARY comparisons reject padded or differently cased enum values that PAD SPACE collations would accept.
        // Catalog membership, active state and historical name matching remain create-service invariants.
        // Currency storage lets padding reach the CHECK instead of VARCHAR(3) silently trimming it.
        DB::statement(<<<'SQL'
            CREATE TABLE visa_requests (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                public_id VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                creator_user_id BIGINT UNSIGNED NOT NULL,
                department_id BIGINT UNSIGNED NOT NULL,
                request_mode VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                country_id BIGINT UNSIGNED NULL,
                visa_type_id BIGINT UNSIGNED NULL,
                service_id BIGINT UNSIGNED NULL,
                supplier_id BIGINT UNSIGNED NULL,
                custom_supplier_name VARCHAR(120) NULL,
                country_name_ar_snapshot VARCHAR(120) NULL,
                country_name_en_snapshot VARCHAR(120) NULL,
                visa_type_name_ar_snapshot VARCHAR(120) NULL,
                visa_type_name_en_snapshot VARCHAR(120) NULL,
                service_name_ar_snapshot VARCHAR(120) NULL,
                service_name_en_snapshot VARCHAR(120) NULL,
                supplier_name_ar_snapshot VARCHAR(120) NULL,
                supplier_name_en_snapshot VARCHAR(120) NULL,
                requires_transport_route_snapshot TINYINT(1) NOT NULL,
                transport_from VARCHAR(120) NULL,
                transport_to VARCHAR(120) NULL,
                payment_status VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                customer_type VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                customer_name VARCHAR(200) NOT NULL,
                phone VARCHAR(40) NULL,
                submission_date DATE NOT NULL,
                status VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                currency_code VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                sale_amount DECIMAL(18,3) NOT NULL,
                cost_amount DECIMAL(18,3) NOT NULL,
                initial_notes TEXT NOT NULL,
                current_version INT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY visa_requests_public_id_unique (public_id),
                KEY visa_requests_creator_created_id_index (creator_user_id, created_at, id),
                KEY visa_requests_department_status_created_id_index (department_id, status, created_at, id),
                KEY visa_requests_country_id_index (country_id),
                KEY visa_requests_visa_type_id_index (visa_type_id),
                KEY visa_requests_service_id_index (service_id),
                KEY visa_requests_supplier_id_index (supplier_id),
                CONSTRAINT visa_requests_creator_foreign FOREIGN KEY (creator_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_requests_department_foreign FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_requests_country_foreign FOREIGN KEY (country_id) REFERENCES visa_countries (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_requests_visa_type_foreign FOREIGN KEY (visa_type_id) REFERENCES visa_types (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_requests_service_foreign FOREIGN KEY (service_id) REFERENCES visa_services (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT visa_requests_supplier_foreign FOREIGN KEY (supplier_id) REFERENCES visa_suppliers (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_visa_requests_public_id CHECK (BINARY public_id REGEXP '^VIS-[0-9]{6,20}$' AND LOCATE(CHAR(10), public_id) = 0),
                CONSTRAINT chk_visa_requests_mode CHECK (
                    (BINARY request_mode = 'visa' AND country_id IS NOT NULL AND visa_type_id IS NOT NULL AND service_id IS NULL)
                    OR (BINARY request_mode = 'service' AND country_id IS NOT NULL AND service_id IS NOT NULL AND visa_type_id IS NULL)
                    OR (BINARY request_mode = 'other' AND visa_type_id IS NULL AND service_id IS NULL)
                ),
                CONSTRAINT chk_visa_requests_supplier_choice CHECK (supplier_id IS NULL OR custom_supplier_name IS NULL),
                CONSTRAINT chk_visa_requests_custom_supplier CHECK (custom_supplier_name IS NULL OR CHAR_LENGTH(TRIM(custom_supplier_name)) > 0),
                CONSTRAINT chk_visa_requests_country_snapshot CHECK (
                    (country_id IS NULL AND country_name_ar_snapshot IS NULL AND country_name_en_snapshot IS NULL)
                    OR (country_id IS NOT NULL AND country_name_ar_snapshot IS NOT NULL AND CHAR_LENGTH(TRIM(country_name_ar_snapshot)) > 0
                        AND (country_name_en_snapshot IS NULL OR CHAR_LENGTH(TRIM(country_name_en_snapshot)) > 0))
                ),
                CONSTRAINT chk_visa_requests_visa_type_snapshot CHECK (
                    (visa_type_id IS NULL AND visa_type_name_ar_snapshot IS NULL AND visa_type_name_en_snapshot IS NULL)
                    OR (visa_type_id IS NOT NULL AND visa_type_name_ar_snapshot IS NOT NULL AND CHAR_LENGTH(TRIM(visa_type_name_ar_snapshot)) > 0
                        AND (visa_type_name_en_snapshot IS NULL OR CHAR_LENGTH(TRIM(visa_type_name_en_snapshot)) > 0))
                ),
                CONSTRAINT chk_visa_requests_service_snapshot CHECK (
                    (service_id IS NULL AND service_name_ar_snapshot IS NULL AND service_name_en_snapshot IS NULL)
                    OR (service_id IS NOT NULL AND service_name_ar_snapshot IS NOT NULL AND CHAR_LENGTH(TRIM(service_name_ar_snapshot)) > 0
                        AND (service_name_en_snapshot IS NULL OR CHAR_LENGTH(TRIM(service_name_en_snapshot)) > 0))
                ),
                CONSTRAINT chk_visa_requests_supplier_snapshot CHECK (
                    (supplier_id IS NULL AND supplier_name_ar_snapshot IS NULL AND supplier_name_en_snapshot IS NULL)
                    OR (supplier_id IS NOT NULL AND supplier_name_ar_snapshot IS NOT NULL AND CHAR_LENGTH(TRIM(supplier_name_ar_snapshot)) > 0
                        AND (supplier_name_en_snapshot IS NULL OR CHAR_LENGTH(TRIM(supplier_name_en_snapshot)) > 0))
                ),
                CONSTRAINT chk_visa_requests_route CHECK (
                    (requires_transport_route_snapshot = 0 AND transport_from IS NULL AND transport_to IS NULL)
                    OR (requires_transport_route_snapshot = 1 AND BINARY request_mode = 'service'
                        AND transport_from IS NOT NULL AND transport_to IS NOT NULL
                        AND CHAR_LENGTH(TRIM(transport_from)) > 0 AND CHAR_LENGTH(TRIM(transport_to)) > 0
                        AND transport_from <> transport_to)
                ),
                CONSTRAINT chk_visa_requests_payment_status CHECK (BINARY payment_status IN ('cash_customer', 'installment')),
                CONSTRAINT chk_visa_requests_customer_type CHECK (BINARY customer_type IN ('agent_representative', 'regular_customer')),
                CONSTRAINT chk_visa_requests_customer_name CHECK (CHAR_LENGTH(TRIM(customer_name)) > 0),
                CONSTRAINT chk_visa_requests_phone CHECK (phone IS NULL OR CHAR_LENGTH(TRIM(phone)) > 0),
                CONSTRAINT chk_visa_requests_status CHECK (BINARY status IN ('submitted', 'under_review', 'issued', 'rejected', 'rejected_non_refundable', 'cancelled')),
                CONSTRAINT chk_visa_requests_currency CHECK (BINARY currency_code IN ('USD', 'AED', 'JOD', 'SYP', 'IQD')),
                CONSTRAINT chk_visa_requests_amounts CHECK (sale_amount >= 0 AND cost_amount >= 0),
                CONSTRAINT chk_visa_requests_initial_notes CHECK (CHAR_LENGTH(TRIM(initial_notes)) > 0),
                CONSTRAINT chk_visa_requests_current_version CHECK (current_version >= 1)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('visa_requests')->exists()) {
            throw new RuntimeException('Refusing rollback of populated visa requests.');
        }
        Schema::drop('visa_requests');
    }
};
