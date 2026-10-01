<?php

namespace Tests\Feature;

use Tests\TestCase;

class LoginPreviewTest extends TestCase
{
    public function test_arabic_login_preview_is_local_and_cannot_submit(): void
    {
        $this->get('/preview/login')
            ->assertOk()
            ->assertSee('lang="ar" dir="rtl"', false)
            ->assertSee('معاينة محلية للشكل فقط')
            ->assertSee('رمز الموظف')
            ->assertSee('type="button" disabled', false)
            ->assertDontSee('<form', false);

        $this->post('/preview/login', [
            'account_code' => 'CR-0001',
            'password' => 'not-a-real-password',
        ])->assertStatus(405);

        $this->assertGuest();
    }

    public function test_english_login_preview_uses_ltr_without_a_form(): void
    {
        $this->get('/preview/login?lang=en')
            ->assertOk()
            ->assertSee('lang="en" dir="ltr"', false)
            ->assertSee('Local visual preview only.')
            ->assertSee('Employee code')
            ->assertDontSee('<form', false);
    }

    public function test_public_hostname_cannot_open_preview_behind_a_loopback_proxy(): void
    {
        $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
        ])->get('http://staging.crm.caesar-road.com/preview/login')->assertNotFound();
    }

    public function test_public_client_cannot_open_preview_with_a_local_host_header(): void
    {
        $this->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.10',
        ])->get('http://localhost/preview/login')->assertNotFound();
    }
}
