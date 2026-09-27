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
        $response = $this->get('/up');

        $response
            ->assertOk()
            ->assertExactJson(['status' => 'ok'])
            ->assertDontSee('Laravel Framework')
            ->assertDontSee(base_path());
    }

    public function test_the_health_endpoint_fails_safely_when_the_database_is_unavailable(): void
    {
        config(['database.default' => 'unavailable']);
        DB::purge();

        $response = $this->get('/up');

        $response
            ->assertServiceUnavailable()
            ->assertExactJson(['status' => 'unavailable'])
            ->assertDontSee('Database connection')
            ->assertDontSee(base_path());
    }
}
