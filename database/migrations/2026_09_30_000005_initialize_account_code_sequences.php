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

        DB::statement(<<<'SQL'
            INSERT INTO account_code_sequences (namespace, next_value, updated_at)
            VALUES ('CR', 1, UTC_TIMESTAMP(6)), ('HR', 1, UTC_TIMESTAMP(6)), ('OWN', 1, UTC_TIMESTAMP(6))
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }

        DB::transaction(function (): void {
            $rows = DB::table('account_code_sequences')->orderBy('namespace')->lockForUpdate()->get(['namespace', 'next_value']);

            if ($rows->count() !== 3 || $rows->contains(fn (object $row): bool => (string) $row->next_value !== '1')) {
                throw new RuntimeException('Cannot roll back account code initialization after any code was reserved or a namespace changed.');
            }

            DB::table('account_code_sequences')->whereIn('namespace', ['CR', 'HR', 'OWN'])->delete();
        });
    }
};
