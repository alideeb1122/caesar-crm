<?php

namespace Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffFirstLoginPresentationTest extends TestCase
{
    private function local(): void
    {
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.driver', 'array');
        config()->set('session.http_only', true);
    }

    #[DataProvider('locales')]
    public function test_legacy_setup_entry_leads_to_the_single_busy_login_form_without_role_links(string $locale, string $direction): void
    {
        $this->local();
        $this->get('/staff/first-login?lang='.$locale)->assertRedirect(route('login', ['lang' => $locale]));
        $response = $this->get('/login?lang='.$locale)->assertOk()->assertSee('dir="'.$direction.'"', false)
            ->assertSee('data-busy-form', false)->assertSee('data-submit-spinner', false)->assertSee('data-busy-label=', false)
            ->assertSee('name="account_code"', false)->assertSee('autocomplete="current-password"', false)
            ->assertDontSee('name="code"', false)->assertDontSee('name="role"', false)->assertDontSee('onboarding/logout');
        $html = $response->getContent();
        preg_match_all('/<form\b[^>]*\baction="([^"]+)"/i', $html, $actions);
        $this->assertSame([e(route('login', ['lang' => $locale]))], $actions[1]);
        foreach (['staff/login', 'staff/first-login', 'onboarding/login'] as $roleEntry) {
            $this->assertStringNotContainsString($roleEntry, $html);
        }
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertSame(array_keys(require base_path('lang/ar/staff_first_login.php')), array_keys(require base_path('lang/en/staff_first_login.php')));
    }

    public static function locales(): array
    {
        return [['ar', 'rtl'], ['en', 'ltr']];
    }

    public function test_disabled_staff_guard_rejects_before_session_storage_database_or_cookie(): void
    {
        config()->set('onboarding.http_enabled', false);
        config()->set('session.driver', 'database');
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        foreach (['/staff/first-login', '/staff/first-login/step', '/staff/first-login/password', '/staff/first-login/logout', '/staff/first-login/email/request', '/staff/first-login/email/verify'] as $path) {
            $this->get($path)->assertNotFound()->assertCookieMissing(config('session.cookie'))->assertHeader('Referrer-Policy', 'no-referrer');
            $this->post($path)->assertNotFound()->assertCookieMissing(config('session.cookie'));
        }
        $this->assertSame([], $queries);
    }

    #[DataProvider('writes')]
    public function test_staff_writes_require_real_csrf_and_do_not_expose_error_details(string $path): void
    {
        $this->local();
        $this->app->instance('env', 'local');
        $response = $this->post($path)->assertStatus(419)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public static function writes(): array
    {
        return [['/staff/first-login'], ['/staff/first-login/password'], ['/staff/first-login/logout'], ['/staff/first-login/email/request'], ['/staff/first-login/email/verify'], ['/staff/first-login/activate']];
    }

    #[DataProvider('locales')]
    public function test_staff_verification_form_uses_own_route_fragment_script_and_vuexy_busy_button(string $locale, string $direction): void
    {
        $this->local();
        $token = bin2hex(random_bytes(32));
        $response = $this->get('/staff/first-login/email/verify?lang='.$locale.'&token='.$token)->assertOk()
            ->assertSee('dir="'.$direction.'"', false)->assertSee('js/onboarding-email-token.js', false)
            ->assertSee('class="vuexy-auth', false)->assertSee('ui/vuexy/core.css', false)->assertDontSee('ui-reference/', false)
            ->assertSee('data-busy-form', false)->assertSee('data-submit-spinner', false)
            ->assertSee('type="password"', false)->assertSee('action="'.e(route('staff-first-login.email.verify', ['lang' => $locale])).'"', false)
            ->assertDontSee($token)->assertDontSee('/onboarding/email/verify', false)->assertDontSee('totp/begin', false);
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_public_host_and_forwarded_ip_cannot_open_local_staff_setup(): void
    {
        $this->local();
        $this->get('https://public.example.test/staff/first-login')->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])->withHeaders(['X-Forwarded-For' => '127.0.0.1'])
            ->get('/staff/first-login')->assertNotFound();
    }
}
