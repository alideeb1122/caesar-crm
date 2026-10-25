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
        // Singleton global TKT counter (D-130): the year is part of the number, but the counter never resets per year.
        DB::statement(<<<'SQL'
            CREATE TABLE ticket_sequences (
                id TINYINT UNSIGNED NOT NULL,
                next_value BIGINT UNSIGNED NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT chk_ticket_sequences_singleton CHECK (id = 1),
                CONSTRAINT chk_ticket_sequences_next_value CHECK (next_value > 0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }
        if (DB::table('ticket_sequences')->exists()) {
            throw new RuntimeException('Refusing rollback of an initialized ticket sequence.');
        }
        Schema::drop('ticket_sequences');
    }
};
