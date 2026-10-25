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
        // One line per passenger category of a per_category ticket. The constant fare_mode column and the composite key to
        // air_tickets (id, fare_mode) keep lines off total_only tickets, and so off every refund. Line sums and counts
        // matching the ticket totals are a cross-row rule left to the future locked create command.
        DB::statement(<<<'SQL'
            CREATE TABLE ticket_fare_lines (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                air_ticket_id BIGINT UNSIGNED NOT NULL,
                fare_mode VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                passenger_category VARCHAR(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                passenger_count_snapshot BIGINT UNSIGNED NOT NULL,
                unit_sale_amount DECIMAL(18,3) NOT NULL,
                unit_cost_amount DECIMAL(18,3) NOT NULL,
                line_sale_amount DECIMAL(18,3) NOT NULL,
                line_cost_amount DECIMAL(18,3) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY ticket_fare_lines_ticket_category_unique (air_ticket_id, passenger_category),
                KEY ticket_fare_lines_ticket_mode_index (air_ticket_id, fare_mode),
                CONSTRAINT ticket_fare_lines_ticket_mode_foreign FOREIGN KEY (air_ticket_id, fare_mode) REFERENCES air_tickets (id, fare_mode) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_ticket_fare_lines_fare_mode CHECK (BINARY fare_mode = 'per_category'),
                CONSTRAINT chk_ticket_fare_lines_category CHECK (BINARY passenger_category IN ('adult', 'child', 'infant')),
                CONSTRAINT chk_ticket_fare_lines_count CHECK (passenger_count_snapshot > 0 AND passenger_count_snapshot <= 999999999999999999),
                CONSTRAINT chk_ticket_fare_lines_amounts CHECK (
                    unit_sale_amount >= 0 AND unit_cost_amount >= 0 AND line_sale_amount >= 0 AND line_cost_amount >= 0
                ),
                CONSTRAINT chk_ticket_fare_lines_line_totals CHECK (
                    line_sale_amount = passenger_count_snapshot * unit_sale_amount AND line_cost_amount = passenger_count_snapshot * unit_cost_amount
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('ticket_fare_lines')->exists()) {
            throw new RuntimeException('Refusing rollback of populated ticket fare lines.');
        }
        Schema::drop('ticket_fare_lines');
    }
};
