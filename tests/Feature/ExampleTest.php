<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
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
            ->assertDontSee('Laravel Framework')
            ->assertDontSee(base_path());
    }
}
