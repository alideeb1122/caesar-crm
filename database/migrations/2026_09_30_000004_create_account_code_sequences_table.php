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

        DB::statement(<<<'SQL'
            CREATE TABLE account_code_sequences (
                namespace VARCHAR(12) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                next_value BIGINT UNSIGNED NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (namespace),
                CONSTRAINT chk_account_code_namespace CHECK (BINARY namespace IN ('CR', 'HR', 'OWN')),
                CONSTRAINT chk_account_code_next_value CHECK (next_value > 0)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('account_code_sequences');
    }
};
