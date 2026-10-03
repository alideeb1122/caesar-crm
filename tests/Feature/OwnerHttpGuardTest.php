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
        foreach (['/login', '/login/verify', '/owner', '/owner/sessions', '/owner/workspace/reservations', '/onboarding/login'] as $path) {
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
        return array_map(fn (string $path): array => [$path], ['/login', '/login/verify', '/login/recovery', '/login/sessions/1/revoke', '/owner/logout', '/owner/activity', '/owner/sessions/1/revoke', '/owner/sessions/revoke-all', '/onboarding/activate']);
    }

    #[DataProvider('postPaths')]
    public function test_all_writes_require_actual_csrf(string $path): void
    {
        $this->local();
        $this->app->instance('env', 'local');
        $this->post($path)->assertStatus(419)->assertHeader('Referrer-Policy', 'no-referrer');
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
        $this->get('https://stage.example.test/onboarding/login')->assertOk()->assertSee('إعداد الحساب على النسخة التجريبية');
    }
}
