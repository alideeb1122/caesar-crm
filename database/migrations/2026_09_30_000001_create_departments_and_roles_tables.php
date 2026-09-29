<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            throw new RuntimeException('Caesar CRM domain migrations require the MariaDB connection.');
        }

        Schema::create('departments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->string('code', 40)->collation('utf8mb4_bin')->unique();
            $table->string('name_ar', 120);
            $table->string('name_en', 120);
            $table->string('status', 20)->collation('utf8mb4_bin');
            $table->unsignedSmallInteger('display_order');
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->index(['status', 'display_order', 'id']);
        });

        DB::statement('ALTER TABLE departments ADD CONSTRAINT chk_departments_code_upper CHECK (BINARY code = BINARY UPPER(code) AND CHAR_LENGTH(TRIM(code)) > 0)');
        DB::statement("ALTER TABLE departments ADD CONSTRAINT chk_departments_status CHECK (status IN ('active', 'inactive'))");
        DB::statement('ALTER TABLE departments ADD CONSTRAINT chk_departments_name_ar CHECK (CHAR_LENGTH(TRIM(name_ar)) > 0)');
        DB::statement('ALTER TABLE departments ADD CONSTRAINT chk_departments_name_en CHECK (CHAR_LENGTH(TRIM(name_en)) > 0)');

        Schema::create('roles', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->string('key', 40)->collation('utf8mb4_bin')->unique();
            $table->string('name_ar', 100);
            $table->string('name_en', 100);
            $table->boolean('is_system');
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
        });

        DB::statement("ALTER TABLE roles ADD CONSTRAINT chk_roles_key CHECK (`key` IN ('employee', 'department_head', 'hr', 'owner'))");
        DB::statement('ALTER TABLE roles ADD CONSTRAINT chk_roles_name_ar CHECK (CHAR_LENGTH(TRIM(name_ar)) > 0)');
        DB::statement('ALTER TABLE roles ADD CONSTRAINT chk_roles_name_en CHECK (CHAR_LENGTH(TRIM(name_en)) > 0)');
        DB::statement('ALTER TABLE roles ADD CONSTRAINT chk_roles_is_system CHECK (is_system IN (0, 1))');
    }

    public function down(): void
    {
        Schema::dropIfExists('roles');
        Schema::dropIfExists('departments');
    }
};
