<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    public function test_domain_entry_opens_login_in_arabic_by_default(): void
    {
        $response = $this->get('/');

        $response->assertRedirect(route('login', ['lang' => 'ar']))
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_domain_entry_preserves_english_login_language(): void
    {
        $response = $this->get('/?lang=en');

        $response->assertRedirect(route('login', ['lang' => 'en']));
    }

    public function test_the_health_endpoint_is_available_without_sensitive_details(): void
    {
        config(['session.driver' => 'database']);

        $response = $this->get('/up');

        $response
            ->assertOk()
            ->assertExactJson(['status' => 'ok'])
            ->assertHeaderMissing('Set-Cookie');
    }

    public function test_the_health_endpoint_fails_safely_when_the_database_is_unavailable(): void
    {
        $missingDatabase = database_path('missing-health-check.sqlite');

        $this->assertFileDoesNotExist($missingDatabase);

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $missingDatabase,
            'session.driver' => 'database',
        ]);
        DB::purge('sqlite');

        $response = $this->get('/up');

        $response
            ->assertServiceUnavailable()
            ->assertExactJson(['status' => 'unavailable'])
            ->assertHeaderMissing('Set-Cookie');
    }
}
