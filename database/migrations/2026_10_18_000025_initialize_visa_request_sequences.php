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

        DB::statement('INSERT INTO visa_request_sequences (id, next_value, updated_at) VALUES (1, 1, UTC_TIMESTAMP(6))');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }

        DB::transaction(function (): void {
            $rows = DB::table('visa_request_sequences')->orderBy('id')->lockForUpdate()->get(['id', 'next_value']);

            if ($rows->count() !== 1 || (string) $rows->first()->next_value !== '1') {
                throw new RuntimeException('Cannot roll back visa request sequence initialization after any number was reserved.');
            }

            DB::table('visa_request_sequences')->where('id', 1)->delete();
        });
    }
};
