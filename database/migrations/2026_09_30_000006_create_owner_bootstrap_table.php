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
            CREATE TABLE owner_bootstrap (
                id TINYINT UNSIGNED NOT NULL,
                owner_user_id BIGINT UNSIGNED NULL,
                completed_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY owner_bootstrap_user_unique (owner_user_id),
                CONSTRAINT owner_bootstrap_user_foreign FOREIGN KEY (owner_user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT chk_owner_bootstrap_singleton CHECK (id = 1),
                CONSTRAINT chk_owner_bootstrap_completion CHECK ((owner_user_id IS NULL) = (completed_at IS NULL))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        DB::table('owner_bootstrap')->insert(['id' => 1]);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }

        DB::transaction(function (): void {
            $guard = DB::table('owner_bootstrap')->where('id', 1)->lockForUpdate()->first();
            if ($guard === null || $guard->owner_user_id !== null || $guard->completed_at !== null) {
                throw new RuntimeException('Cannot roll back a completed or missing Owner bootstrap guard.');
            }
        });
        Schema::drop('owner_bootstrap');
    }
};
