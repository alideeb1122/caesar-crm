<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    public function test_the_foundation_page_defaults_to_arabic_and_rtl(): void
    {
        $response = $this->get('/');

        $response
            ->assertOk()
            ->assertSee('lang="ar"', false)
            ->assertSee('dir="rtl"', false)
            ->assertSee('صفحة تحقق مؤقتة');
    }

    public function test_the_foundation_page_supports_english_and_ltr(): void
    {
        $response = $this->get('/?lang=en');

        $response
            ->assertOk()
            ->assertSee('lang="en"', false)
            ->assertSee('dir="ltr"', false)
            ->assertSee('temporary verification page');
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
