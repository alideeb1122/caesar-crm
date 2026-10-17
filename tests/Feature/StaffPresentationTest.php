<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffPresentationTest extends TestCase
{
    #[DataProvider('locales')]
    public function test_staff_login_uses_real_csrf_form_and_no_authenticator_with_private_response(string $locale): void
    {
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.http_only', true);
        $this->get('/staff/login?lang='.$locale)->assertRedirect(route('login', ['lang' => $locale]));
        $response = $this->get('/login?lang='.$locale)->assertOk()->assertSee(trans('vuexy.welcome', [], $locale));
        $response->assertSee('name="_token"', false)->assertSee('autocomplete="current-password"', false)
            ->assertSee('data-busy-form', false)->assertDontSee('name="code"', false)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_staff_guard_runs_before_database_when_identity_gate_is_disabled_and_writes_need_csrf(): void
    {
        config()->set('onboarding.http_enabled', false);
        config()->set('session.driver', 'database');
        foreach (['/staff', '/staff/login', '/staff/sessions', '/staff/session-status'] as $path) {
            $this->get($path)->assertNotFound()->assertCookieMissing(config('session.cookie'));
        }
        config()->set('onboarding.http_enabled', true);
        config()->set('session.driver', 'array');
        config()->set('session.http_only', true);
        config()->set('app.debug', false);
        $this->app->instance('env', 'local');
        foreach (['/staff/login', '/staff/logout', '/staff/activity', '/staff/sessions/1/revoke', '/staff/sessions/revoke-all', '/staff/first-login/activate'] as $path) {
            $this->post($path)->assertStatus(419)->assertHeader('Referrer-Policy', 'no-referrer');
        }
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
