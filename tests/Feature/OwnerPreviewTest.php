<?php

namespace Tests\Feature;

use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OwnerPreviewTest extends TestCase
{
    public function test_arabic_overview_follows_owner_order_without_live_actions(): void
    {
        $this->get('/preview/owner')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('lang="ar" dir="rtl"', false)
            ->assertSee('معاينة للشكل فقط')
            ->assertSeeInOrder(['الملخص التنفيذي', 'أهلًا، حساب المالك', 'أداء الأقسام', 'وصول سريع', 'تفاصيل المتابعة', 'حركة الشركة', 'التنبيهات الحرجة', 'أحدث الحركة المهمة', 'التقارير الجاهزة'])
            ->assertSee('دون جمع عملات مختلفة')
            ->assertSee('لا يعني أن الحركة صفر')
            ->assertSee('page=reservations', false)
            ->assertDontSee('<form', false)
            ->assertSee('js/owner-navigation.js', false)
            ->assertDontSee('تسجيل دوامي')
            ->assertDontSee('بدء محادثة');
        $this->assertGuest();
    }

    #[DataProvider('locales')]
    public function test_locale_and_state_rendering_are_allowlisted(string $locale, string $expectedLocale, string $direction): void
    {
        $this->get('/preview/owner?lang='.$locale.'&state=unknown')->assertOk()
            ->assertSee('lang="'.$expectedLocale.'" dir="'.$direction.'"', false)
            ->assertSee('class="state empty"', false);
    }

    public static function locales(): array
    {
        return [['ar', 'ar', 'rtl'], ['en', 'en', 'ltr'], ['unknown', 'ar', 'rtl']];
    }

    #[DataProvider('displayStates')]
    public function test_each_state_is_explicit_and_has_no_sample_business_numbers(string $locale, string $state, string $marker): void
    {
        $response = $this->get('/preview/owner?lang='.$locale.'&state='.$state)->assertOk()->assertSee($marker, false);
        preg_match('/<main\b[^>]*>(.*?)<\/main>/s', $response->getContent(), $main);
        $this->assertCount(2, $main);
        $this->assertDoesNotMatchRegularExpression('/[0-9٠-٩]/u', strip_tags($main[1]));
        $this->assertGuest();
    }

    public static function displayStates(): array
    {
        $cases = [];
        foreach (['ar', 'en'] as $locale) {
            foreach (['empty' => 'class="state empty"', 'loading' => 'aria-busy="true"', 'failure' => 'class="state failure"', 'denied' => 'id="denied-title"'] as $state => $marker) {
                $cases[$locale.'-'.$state] = [$locale, $state, $marker];
            }
        }

        return $cases;
    }

    public function test_denied_example_never_renders_department_or_record_panels(): void
    {
        $this->get('/preview/owner?state=denied')->assertOk()
            ->assertSee('مثال بصري لمنع الصلاحية')
            ->assertDontSee('id="departments-title"', false)
            ->assertDontSee('id="activity-title"', false);
    }

    public function test_language_links_preserve_example_state(): void
    {
        $this->get('/preview/owner?state=failure&page=reservations')
            ->assertSee('/preview/owner?lang=en&amp;state=failure&amp;page=reservations', false);
    }

    #[DataProvider('menuLocales')]
    public function test_mobile_menu_is_closed_and_progressively_enhanced(string $locale, string $label): void
    {
        $html = $this->get('/preview/owner?lang='.$locale)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<details class="mobile-navigation">\s*<summary>.*?'.preg_quote($label, '/').'/s', $html);
        $this->assertDoesNotMatchRegularExpression('/<details[^>]*\bopen\b/', $html);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)/', $html);
        $this->assertSame(1, substr_count($html, '<script '));
        $this->assertStringContainsString('<script src="'.e(asset('js/owner-navigation.js').'?v='.substr(hash_file('sha256', public_path('js/owner-navigation.js')), 0, 12)).'" defer></script>', $html);
        $this->assertStringContainsString(e(asset('css/owner-preview.css').'?v='.substr(hash_file('sha256', public_path('css/owner-preview.css')), 0, 12)), $html);
        $this->assertStringContainsString('class="desktop-navigation"', $html);
    }

    public static function menuLocales(): array
    {
        return [['ar', 'القائمة'], ['en', 'Menu']];
    }

    #[DataProvider('blockedClients')]
    public function test_preview_rejects_public_clients_and_hosts(string $ip, string $host): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->get('http://'.$host.'/preview/owner')->assertNotFound();
    }

    public static function blockedClients(): array
    {
        return [['203.0.113.10', 'localhost'], ['127.0.0.1', 'staging.crm.caesar-road.com']];
    }

    #[DataProvider('writeMethods')]
    public function test_preview_has_no_write_endpoint(string $method): void
    {
        $this->call($method, '/preview/owner')->assertStatus(405);
        $this->assertGuest();
    }

    public static function writeMethods(): array
    {
        return [['POST'], ['PUT'], ['PATCH'], ['DELETE']];
    }

    public function test_preview_has_no_database_queries_session_or_csrf_cookie_even_with_database_sessions(): void
    {
        config()->set('session.driver', 'database');
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->get('/preview/owner?page=conversations')->assertOk()
            ->assertCookieMissing(config('session.cookie'))
            ->assertCookieMissing('XSRF-TOKEN');
        $this->assertSame([], $queries);
        $this->assertGuest();
    }

    #[DataProvider('nonLocalEnvironments')]
    public function test_preview_route_is_not_registered_in_deployed_environments(string $environment): void
    {
        $this->app->instance('env', $environment);
        Route::setRoutes(new RouteCollection);
        require base_path('routes/web.php');

        $this->assertFalse(Route::has('preview.owner'));
        $this->assertFalse(Route::has('preview.login'));
        $this->get('/preview/owner')->assertNotFound();
    }

    public static function nonLocalEnvironments(): array
    {
        return [['staging'], ['production']];
    }

    public function test_preview_navigation_stays_local_and_translations_have_matching_keys(): void
    {
        $arabic = require base_path('lang/ar/owner_preview.php');
        $english = require base_path('lang/en/owner_preview.php');
        $this->assertSame(array_keys($arabic), array_keys($english));
        $this->assertSame(array_keys(require base_path('lang/ar/owner_workspace.php')), array_keys(require base_path('lang/en/owner_workspace.php')));
        $html = $this->get('/preview/owner')->assertOk()->getContent();
        foreach (array_merge(...array_values(config('owner_workspace'))) as $page) {
            $this->assertStringContainsString(e(route('preview.owner', ['lang' => 'ar', 'state' => 'empty', 'page' => $page])), $html);
        }
        $this->assertDoesNotMatchRegularExpression('/href="[^\"]*(?<!preview)\/owner(?:\/|\?|\")/', $html);
        $this->assertStringNotContainsString('/login/sessions', $html);
    }

    #[DataProvider('workspaceStates')]
    public function test_workspace_examples_render_without_business_data_or_live_actions(string $page, string $locale, string $state): void
    {
        $html = $this->get('/preview/owner?page='.$page.'&lang='.$locale.'&state='.$state)->assertOk()->getContent();
        preg_match('/<h1\b[^>]*>(.*?)<\/h1>/s', $html, $heading);
        $this->assertCount(2, $heading);
        $this->assertSame(trans('owner_preview.'.$page), html_entity_decode(trim(strip_tags($heading[1])), ENT_QUOTES, 'UTF-8'));
        preg_match('/<main\b[^>]*>(.*?)<\/main>/s', $html, $main);
        $this->assertCount(2, $main);
        $this->assertDoesNotMatchRegularExpression('/[0-9٠-٩]/u', strip_tags($main[1]));
        $this->assertStringNotContainsString('<form', $html);
        $this->assertGuest();
    }

    public static function workspaceStates(): array
    {
        $cases = [];
        foreach (['visa', 'reservations', 'transport', 'hr', 'reports', 'employees', 'announcements', 'assignments', 'files', 'audit', 'conversations', 'notifications', 'settings'] as $page) {
            foreach (['ar', 'en'] as $locale) {
                foreach (['empty', 'loading', 'failure', 'denied'] as $state) {
                    $cases[$page.'-'.$locale.'-'.$state] = [$page, $locale, $state];
                }
            }
        }

        return $cases;
    }

    public function test_unknown_sensitive_and_non_scalar_preview_pages_are_rejected(): void
    {
        foreach (['page=unknown', 'page=sessions', 'page%5B%5D=visa'] as $query) {
            $this->get('/preview/owner?'.$query)->assertNotFound();
        }
    }
}
