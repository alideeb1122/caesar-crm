<?php

namespace Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Recovery routes sit behind the identity HTTP guard: refused before session or database when not enabled. */
class PasswordRecoveryGuardTest extends TestCase
{
    private function local(): void
    {
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.driver', 'array');
        config()->set('session.http_only', true);
        $this->app->instance('env', 'local');
    }

    public function test_route_contract(): void
    {
        $this->assertSame('/password/forgot', route('password.forgot', [], false));
        $this->assertSame('/password/forgot', route('password.request', [], false));
        $this->assertSame('/password/reset', route('password.reset', [], false));
        $this->assertSame('/password/reset', route('password.update', [], false));
        $this->assertSame('/password/done', route('password.done', [], false));
        $this->assertSame('/owner/recovery-codes', route('owner.recovery-codes', [], false));
        $this->assertSame('/owner/recovery-codes', route('owner.recovery-codes.issue', [], false));
        $this->assertSame('/owner/recovery-codes/confirm', route('owner.recovery-codes.confirm', [], false));
    }

    public function test_disabled_guard_refuses_before_session_or_database(): void
    {
        config()->set('onboarding.http_enabled', false);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        foreach (['/password/forgot', '/password/reset', '/password/done', '/owner/recovery-codes', '/owner/recovery-codes/confirm'] as $path) {
            $this->get($path)->assertNotFound()->assertHeader('Referrer-Policy', 'no-referrer')->assertCookieMissing(config('session.cookie'));
            $this->post($path)->assertNotFound()->assertCookieMissing(config('session.cookie'));
        }
        $this->assertSame([], $queries);
    }

    public function test_non_local_address_or_host_is_refused(): void
    {
        $this->local();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])->withHeaders(['X-Forwarded-For' => '127.0.0.1'])
            ->get('/password/forgot')->assertNotFound()->assertCookieMissing(config('session.cookie'));
        $this->get('http://crm.example.test/password/reset')->assertNotFound()->assertCookieMissing(config('session.cookie'));
    }

    public static function pages(): array
    {
        return [['/password/forgot', 'ar', 'rtl'], ['/password/reset?lang=en', 'en', 'ltr'], ['/password/done?lang=en', 'en', 'ltr'], ['/password/done', 'ar', 'rtl']];
    }

    #[DataProvider('pages')]
    public function test_public_pages_render_privately_in_both_directions(string $path, string $locale, string $direction): void
    {
        $this->local();
        $response = $this->get($path)->assertOk()->assertSee('dir="'.$direction.'"', false)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertViewHas('locale', $locale)->assertViewHas('direction', $direction);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_reset_page_never_reflects_a_query_token(): void
    {
        $this->local();
        $this->get('/password/reset?token=query-secret-marker')->assertOk()->assertViewHas('resetToken', '')->assertDontSee('query-secret-marker');
    }

    #[DataProvider('writes')]
    public function test_writes_require_actual_csrf_with_private_error_responses(string $path): void
    {
        $this->local();
        $response = $this->post($path, ['token' => 'secret-marker', 'password' => 'secret-marker'])->assertStatus(419)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertDontSee('secret-marker');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public static function writes(): array
    {
        return [['/password/forgot'], ['/password/reset'], ['/owner/recovery-codes'], ['/owner/recovery-codes/confirm']];
    }

    public function test_get_never_changes_state(): void
    {
        $this->local();
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        foreach (['/password/forgot', '/password/reset', '/password/done'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->assertSame([], $queries);
    }
}
