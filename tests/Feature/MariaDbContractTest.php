<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MariaDbContractTest extends TestCase
{
    public function test_isolated_ci_connection_uses_the_required_mariadb_version_and_session_settings(): void
    {
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('MariaDB contract runs only with the isolated CI service.');
        }

        $database = getenv('CRM_MARIADB_DATABASE');

        $this->assertSame('crm_ci_test', $database, 'Refusing to probe a non-CI database.');

        config()->set('database.connections.mariadb', array_merge(
            config('database.connections.mariadb'),
            [
                'url' => null,
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => $database,
                'username' => getenv('CRM_MARIADB_USERNAME'),
                'password' => getenv('CRM_MARIADB_PASSWORD'),
                'unix_socket' => '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
        ));
        DB::purge('mariadb');

        $server = DB::connection('mariadb')->selectOne(
            'SELECT VERSION() AS version, DATABASE() AS database_name, '
            .'@@default_storage_engine AS storage_engine, '
            .'@@character_set_connection AS character_set_name, '
            .'@@collation_connection AS collation_name',
        );

        $this->assertStringStartsWith('10.11.18-', $server->version);
        $this->assertStringContainsString('MariaDB', $server->version);
        $this->assertSame($database, $server->database_name);
        $this->assertSame('InnoDB', $server->storage_engine);
        $this->assertSame('utf8mb4', $server->character_set_name);
        $this->assertSame('utf8mb4_unicode_ci', $server->collation_name);
    }
}
