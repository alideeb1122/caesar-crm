<?php

namespace Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OwnerHttpGuardTest extends TestCase
{
    private function local(): void
    {
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.driver', 'array');
        config()->set('session.http_only', true);
    }

    public function test_disabled_guard_rejects_all_identity_paths_before_database_or_cookie(): void
    {
        config()->set('onboarding.http_enabled', false);
        config()->set('session.driver', 'database');
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        foreach (['/login', '/login/sessions', '/owner', '/owner/sessions', '/owner/workspace/reservations', '/onboarding/login', '/staff/login', '/staff/first-login'] as $path) {
            $this->get($path)->assertNotFound()->assertHeader('Referrer-Policy', 'no-referrer')->assertCookieMissing(config('session.cookie'));
        }
        $this->assertSame([], $queries);
    }

    public function test_local_form_is_bilingual_cookie_encrypted_and_forwarded_headers_do_not_bypass_guard(): void
    {
        $this->local();
        $response = $this->get('/login?lang=en')->assertOk()->assertSee('dir="ltr"', false)->assertHeader('Referrer-Policy', 'no-referrer');
        $device = $response->getCookie('caesar_device');
        $this->assertTrue($device->isHttpOnly());
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/D', $device->getValue());
        $this->assertNotSame($device->getValue(), $response->getCookie('caesar_device', false)->getValue());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->get('/login')->assertOk()->assertSee('dir="rtl"', false);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])->withHeaders(['X-Forwarded-For' => '127.0.0.1', 'X-Forwarded-Host' => 'localhost'])->get('/login')->assertNotFound();
        foreach (['login', 'owner', 'onboarding'] as $languageFile) {
            $this->assertSame(array_keys(require base_path('lang/en/'.$languageFile.'.php')), array_keys(require base_path('lang/ar/'.$languageFile.'.php')));
        }
    }

    public static function postPaths(): array
    {
        // Legacy role entry POSTs are compatibility aliases of the same unified start, so they keep real CSRF too.
        return array_map(fn (string $path): array => [$path], [
            '/login', '/staff/login', '/staff/first-login', '/onboarding/login', '/login/sessions/1/revoke', '/staff/login/sessions/1/revoke',
            '/owner/logout', '/owner/activity', '/owner/sessions/1/revoke', '/owner/sessions/revoke-all', '/onboarding/activate',
            '/staff/logout', '/staff/activity', '/staff/sessions/1/revoke', '/staff/sessions/revoke-all',
        ]);
    }

    #[DataProvider('postPaths')]
    public function test_all_writes_require_actual_csrf(string $path): void
    {
        $this->local();
        $this->app->instance('env', 'local');
        $this->post($path)->assertStatus(419)->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public static function retiredTotpEndpoints(): array
    {
        // D-245 removed the Owner authenticator stage; absence of the route is the rejection, not a disabled handler.
        return [
            ['GET', '/login/verify'], ['POST', '/login/verify'], ['POST', '/login/recovery'],
            ['POST', '/onboarding/totp/begin'], ['POST', '/onboarding/totp/confirm'],
            ['POST', '/onboarding/totp/recovery-codes'], ['POST', '/onboarding/totp/acknowledge'],
        ];
    }

    #[DataProvider('retiredTotpEndpoints')]
    public function test_retired_totp_endpoints_are_absent_and_never_start_a_session(string $method, string $path): void
    {
        $this->local();
        $this->app->instance('env', 'local');
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $this->call($method, $path, ['code' => '123456', 'recovery_code' => str_repeat('a', 32)])
            ->assertNotFound()->assertHeader('Referrer-Policy', 'no-referrer')->assertCookieMissing(config('session.cookie'));
        $this->assertSame([], $queries);
    }

    public static function legacyEntries(): array
    {
        return [
            ['/staff/login', '', 'ar'], ['/staff/login', '?lang=en', 'en'], ['/staff/first-login', '?lang=en', 'en'],
            ['/onboarding/login', '?lang=ar', 'ar'], ['/onboarding/login', '?lang=fr', 'ar'],
        ];
    }

    #[DataProvider('legacyEntries')]
    public function test_legacy_role_entries_redirect_to_the_single_login_preserving_language(string $path, string $query, string $locale): void
    {
        $this->local();
        $response = $this->get($path.$query)->assertRedirect(route('login', ['lang' => $locale]))->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public static function malformedLogins(): array
    {
        return [
            'array code' => [['account_code' => ['OWN-0001'], 'password' => 'secret-value-123456']],
            'missing password' => [['account_code' => 'OWN-0001']],
            'empty password' => [['account_code' => 'OWN-0001', 'password' => '']],
            'array password' => [['account_code' => 'OWN-0001', 'password' => ['secret-value-123456']]],
            'invalid utf8 code' => [['account_code' => "OWN-\xff", 'password' => 'secret-value-123456']],
            'invalid utf8 password' => [['account_code' => 'OWN-0001', 'password' => "secret-\xc3\x28-value"]],
            'long code' => [['account_code' => str_repeat('A', 65), 'password' => 'secret-value-123456']],
            'long password' => [['account_code' => 'OWN-0001', 'password' => str_repeat('p', 1025)]],
        ];
    }

    #[DataProvider('malformedLogins')]
    public function test_malformed_login_input_is_rejected_before_database_without_flash(array $input): void
    {
        $this->local();
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        foreach (['/login', '/staff/login', '/onboarding/login', '/staff/first-login'] as $path) {
            $this->post($path, $input)->assertRedirect(route('login', ['lang' => 'ar']))->assertSessionHasErrors('input');
            $this->assertFalse(session()->has('_old_input'));
            $this->assertStringNotContainsString('secret-value-123456', json_encode(session()->all(), JSON_INVALID_UTF8_SUBSTITUTE));
        }
        $this->assertSame([], $queries);
    }

    public static function unsafeStaging(): array
    {
        return [
            ['onboarding.staging_http_enabled', false], ['app.debug', true], ['session.driver', 'cookie'],
            ['session.driver', 'array'], ['session.driver', 'database'], ['session.secure', false],
            ['session.http_only', false], ['session.domain', '.example.test'], ['session.same_site', 'none'],
            ['app.url', 'http://stage.example.test'], ['onboarding.staging_host', 'other.example.test'],
        ];
    }

    private function staging(): void
    {
        $this->app->instance('env', 'staging');
        config()->set('onboarding.staging_http_enabled', true);
        config()->set('onboarding.staging_host', 'stage.example.test');
        config()->set('app.url', 'https://stage.example.test');
        config()->set('app.debug', false);
        config()->set('session.driver', 'file');
        config()->set('session.secure', true);
        config()->set('session.http_only', true);
        config()->set('session.domain', null);
        config()->set('session.same_site', 'lax');
        $this->withServerVariables(['HTTPS' => 'on', 'REMOTE_ADDR' => '203.0.113.1']);
    }

    #[DataProvider('unsafeStaging')]
    public function test_each_unsafe_staging_setting_fails_before_storage(string $key, mixed $value): void
    {
        $this->staging();
        config()->set($key, $value);
        $this->get('https://stage.example.test/login')->assertNotFound()->assertCookieMissing(config('session.cookie'));
    }

    public function test_staging_requires_actual_https_and_never_trusts_forwarded_proto(): void
    {
        $this->staging();
        $this->withServerVariables(['HTTPS' => 'off'])->withHeaders(['X-Forwarded-Proto' => 'https'])->get('http://stage.example.test/login')->assertNotFound();
    }

    public function test_correct_staging_settings_open_real_login_with_secure_host_only_cookies(): void
    {
        $this->staging();
        $response = $this->get('https://stage.example.test/login')->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        foreach ([config('session.cookie'), 'caesar_device'] as $name) {
            $cookie = $response->getCookie($name);
            $this->assertNotNull($cookie);
            $this->assertTrue($cookie->isSecure());
            $this->assertTrue($cookie->isHttpOnly());
            $this->assertNull($cookie->getDomain());
            $this->assertSame('lax', $cookie->getSameSite());
        }
        $legacy = $this->get('https://stage.example.test/onboarding/login')->assertRedirect();
        $this->assertSame('https://stage.example.test/login?lang=ar', $legacy->headers->get('Location'));
    }
}
