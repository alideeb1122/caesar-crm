<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('mariadb')->table('google_meet_events', function (Blueprint $table): void {
            $table->boolean('direct_join')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::connection('mariadb')->table('google_meet_events')->where('direct_join', true)->exists()) {
            throw new RuntimeException('Cannot drop the access setting while direct-join meetings exist.');
        }

        Schema::connection('mariadb')->table('google_meet_events', function (Blueprint $table): void {
            $table->dropColumn('direct_join');
        });
    }
};
