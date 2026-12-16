<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection('mariadb')->statement('ALTER TABLE google_meet_events ADD external_guests_encrypted TEXT NULL');
    }

    public function down(): void
    {
        $db = DB::connection('mariadb');
        if ($db->table('google_meet_events')->whereNotNull('external_guests_encrypted')->exists()) {
            throw new RuntimeException('Guest history exists. Refusing to drop the invitation list.');
        }
        $db->statement('ALTER TABLE google_meet_events DROP COLUMN external_guests_encrypted');
    }
};
