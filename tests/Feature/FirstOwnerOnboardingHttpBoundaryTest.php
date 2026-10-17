<?php

namespace Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FirstOwnerOnboardingHttpBoundaryTest extends TestCase
{
    private function enable(): void
    {
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.driver', 'array');
        config()->set('session.http_only', true);
    }

    public function test_disabled_gate_rejects_before_database_sessions_and_sets_safe_error_headers(): void
    {
        config()->set('onboarding.http_enabled', false);
        config()->set('session.driver', 'database');
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->get('/onboarding/login')->assertNotFound()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertCookieMissing(config('session.cookie'));
        $this->assertSame([], $queries);
    }

    public function test_local_gate_does_not_trust_forwarded_address_or_hostname(): void
    {
        $this->enable();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeaders(['X-Forwarded-For' => '127.0.0.1', 'X-Forwarded-Host' => 'localhost'])
            ->get('/onboarding/login')->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-Host' => 'localhost'])
            ->get('http://public.example.test/onboarding/login')->assertNotFound();
    }

    #[DataProvider('unsafeSettings')]
    public function test_unsafe_debug_cookie_or_readable_cookie_settings_fail_closed(string $key, mixed $value): void
    {
        $this->enable();
        config()->set($key, $value);
        $this->get('/onboarding/login')->assertNotFound();
    }

    public static function unsafeSettings(): array
    {
        return [['app.debug', true], ['session.driver', 'cookie'], ['session.http_only', false]];
    }

    public function test_setup_pages_are_bilingual_local_no_store_and_load_no_remote_resource(): void
    {
        $this->enable();
        foreach (['ar' => 'rtl', 'en' => 'ltr'] as $language => $direction) {
            $this->get('/onboarding/login?lang='.$language)->assertRedirect(route('login', ['lang' => $language]));
            $response = $this->get('/onboarding/email/verify?lang='.$language)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
            $response->assertSee('dir="'.$direction.'"', false)->assertSee('name="_token"', false)
                ->assertDontSee('otpauth://', false)->assertDontSee('totp', false);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            // D-245: no authenticator secret or QR exists, so only decorative same-origin images are allowed.
            preg_match_all('/<(?:img|script|link)\b[^>]*\b(?:src|href)="([^"]+)"/i', $response->getContent(), $urls);
            foreach ($urls[1] as $url) {
                $this->assertContains(parse_url($url, PHP_URL_HOST), ['localhost', null], $url);
            }
        }
        $arabic = require base_path('lang/ar/onboarding.php');
        $english = require base_path('lang/en/onboarding.php');
        $this->assertSame(array_keys($english), array_keys($arabic));
    }

    #[DataProvider('postPaths')]
    public function test_every_write_requires_real_csrf_even_in_test_environment(string $path): void
    {
        $this->enable();
        // Laravel skips CSRF in testing by default: local env deliberately enables the real middleware.
        $this->app->instance('env', 'local');
        $this->post($path, [])->assertStatus(419)->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public static function postPaths(): array
    {
        return array_map(fn (string $path): array => ['/onboarding/'.$path],
            ['login', 'logout', 'password', 'email/request', 'email/verify', 'activate']);
    }

    public function test_malformed_input_is_rejected_without_database_access_or_secret_flash(): void
    {
        $this->enable();
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $raw = 'not-a-real-password-'.bin2hex(random_bytes(12));
        // The legacy POST is an alias of the unified start, so errors return to the single login form.
        $this->post('/onboarding/login', ['account_code' => ['array'], 'password' => $raw])
            ->assertRedirect(route('login', ['lang' => 'ar']))->assertSessionHasErrors('input');
        $this->assertFalse(session()->has('_old_input'));
        $this->assertStringNotContainsString($raw, json_encode(session()->all()));
        $this->assertSame([], $queries);
    }

    public function test_debug_disabled_boundary_does_not_render_submitted_credentials(): void
    {
        $this->enable();
        config()->set('app.debug', true);
        $raw = 'debug-secret-'.bin2hex(random_bytes(16));
        $this->post('/onboarding/login', ['password' => $raw])->assertNotFound()->assertDontSee($raw);
    }

    public function test_routes_are_not_registered_in_production_even_with_flag_enabled(): void
    {
        $this->enable();
        $this->app->instance('env', 'production');
        Route::setRoutes(new RouteCollection);
        require base_path('routes/web.php');
        $this->assertFalse(Route::has('onboarding.login'));
        $this->assertFalse(Route::has('login'));
        $this->get('/onboarding/login')->assertNotFound();
        $this->get('/login')->assertNotFound();
    }

    public function test_business_post_paths_are_not_get_actions(): void
    {
        $this->enable();
        foreach (['logout', 'password', 'email/request', 'activate'] as $path) {
            $this->get('/onboarding/'.$path)->assertStatus(405);
        }
        // D-245: the authenticator enrollment paths no longer exist at all.
        foreach (['totp/begin', 'totp/confirm', 'totp/recovery-codes', 'totp/acknowledge'] as $path) {
            $this->get('/onboarding/'.$path)->assertNotFound();
        }
        $this->get('/onboarding/email/verify')->assertOk();
    }

    public function test_email_receiver_uses_only_local_fragment_handling(): void
    {
        $this->enable();
        $this->get('/onboarding/email/verify')->assertOk()
            ->assertSee(e(asset('js/onboarding-email-token.js')), false)
            ->assertSee('autocomplete="off"', false);
        $script = file_get_contents(public_path('js/onboarding-email-token.js'));
        $this->assertStringContainsString('history.replaceState', $script);
        $this->assertStringContainsString("addEventListener('hashchange', receiveVerificationToken)", $script);
        foreach (['fetch(', 'XMLHttpRequest', 'sendBeacon', 'localStorage', 'sessionStorage'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $script);
        }
    }
}
