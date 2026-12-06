<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReferencePresentationTest extends TestCase
{
    #[DataProvider('locales')]
    public function test_runtime_reuses_approved_shell_and_dashboard_without_fictional_data(string $locale): void
    {
        app()->setLocale($locale);
        $this->get('/preview/owner?lang='.$locale)->assertOk();
        $urls = [];
        foreach (array_merge(...array_values(config('owner_workspace'))) as $page) {
            $urls[$page] = route('owner.page', ['page' => $page, 'lang' => $locale]);
        }
        $urls['employees'] = route('owner.accounts', ['lang' => $locale]);
        $html = view('owner.home', [
            'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'current' => 'overview',
            'owner' => (object) ['display_name_ar' => '<b>اسم</b>', 'display_name_en' => '<b>Name</b>', 'account_code' => 'OWN-TEST'],
            'overviewUrl' => route('owner.home', ['lang' => $locale]),
            'sessionsUrl' => route('owner.sessions', ['lang' => $locale]),
            'departmentsUrl' => route('owner.departments', ['lang' => $locale]),
            'languageUrl' => route('owner.home', ['lang' => $locale === 'ar' ? 'en' : 'ar']),
            'workspaceUrls' => $urls, 'errors' => new ViewErrorBag,
            // OwnerController always reads the overview panels; none saved, none sent and no new complaints here.
            'panels' => ['finance' => ['date' => null, 'today' => '2026-12-06'], 'summary' => null, 'complaints' => 0],
        ])->render();
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new DOMXPath($dom);
        $class = fn (string $name) => 'contains(concat(" ", normalize-space(@class), " "), " '.$name.' ")';
        $this->assertSame(1, $xpath->query('//body['.$class('vuexy-workspace').']')->length);
        // Every destination, including those inside the Owner's menu groups (this shell has no finance read URLs).
        $this->assertSame(19, $xpath->query('//aside[@id="layout-menu"]//ul['.$class('menu-inner').']//li['.$class('menu-item').']/a['.$class('menu-link').']')->length);
        $this->assertSame(1, $xpath->query('//main[@id="content"]')->length);
        $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"][@role="navigation"][@aria-label]')->length);
        $this->assertSame(1, $xpath->query('//header//a[@href="'.route('owner.notifications.index', ['lang' => $locale]).'"][@aria-label]')->length);
        $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]//a[@href="'.route('owner.calendar.index', ['lang' => $locale]).'"]')->length);
        $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]//a[@href="'.route('owner.attendance.index', ['lang' => $locale]).'"]')->length);
        $this->assertSame(1, $xpath->query('//form[@method="post"][@action="'.route('owner.logout', ['lang' => $locale]).'"]/input[@name="_token"]')->length);
        $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]//a[@aria-current="page"][@href="'.route('owner.home', ['lang' => $locale]).'"]')->length);
        $this->assertGreaterThan(0, $xpath->query('//main[@id="content"]//*['.$class('card').']')->length);
        // OWNER-NAV: the module destinations the retired home shortcut list repeated are reached from their menu group.
        foreach (['visa' => 'operations', 'reservations' => 'operations', 'transport' => 'operations', 'hr' => 'company'] as $module => $group) {
            $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]//li[@data-owner-nav-group="'.$group.'"]//a[@href="'.$urls[$module].'"]')->length, $module);
        }
        $this->assertSame(0, $xpath->query('//aside[@id="layout-menu"]//li[@data-owner-nav-group]['.$class('open').']')->length, 'The overview starts with every group closed.');
        $this->assertSame(0, $xpath->query('//*[@data-owner-tab] | //*[@role="tablist"] | //*[@role="tab"] | //*['.$class('agreed-metric').'] | //*['.$class('owner-seg').']')->length);
        $this->assertStringContainsString($locale === 'ar' ? '&lt;b&gt;اسم&lt;/b&gt;' : '&lt;b&gt;Name&lt;/b&gt;', $html);
        $this->assertStringContainsString('OWN-TEST', $html);
        $this->assertStringContainsString('data-status-url="'.e(route('owner.session-status')).'"', $html);
        $this->assertStringContainsString('data-activity-url="'.e(route('owner.activity')).'"', $html);
        $this->assertSame(0, $xpath->query('//path[contains(@class,"chart-stroke")]')->length);
        $this->assertSame(0, $xpath->query('//span[@class="notification-dot"]')->length);
        $this->assertSame(0, $xpath->query('//details/@open')->length);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)/', $html);
        foreach (['owner-data.js', 'app.js', 'previewDialog', 'OWN-DEMO', 'data-count=', 'simulation', 'نور', 'بيانات وهمية', 'VIS-0', 'css/caesar-ui.css', 'css/owner-preview.css', 'ui-reference/', 'reference-navigation.js'] as $fixture) {
            $this->assertStringNotContainsString($fixture, $html);
        }
        $this->assertSeeStylesInSourceOrder($html);
    }

    #[DataProvider('locales')]
    public function test_auth_pages_use_local_vuexy_layout_instead_of_reference_shell(string $locale): void
    {
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.http_only', true);
        // Auth pages keep their own Vuexy auth layout; Owner/staff workspaces use the separate workspace layout above.
        $this->get('/staff/login?lang='.$locale)->assertRedirect(route('login', ['lang' => $locale]));
        foreach (['/login', '/onboarding/email/verify', '/staff/first-login/email/verify'] as $path) {
            $response = $this->get($path.'?lang='.$locale)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
            $html = $response->getContent();
            $this->assertStringContainsString('class="vuexy-auth', $html);
            $this->assertStringContainsString('name="_token"', $html);
            $this->assertStringContainsString('data-submit-spinner', $html);
            foreach (['reference-auth', 'ui-reference/', 'OWN-DEMO', 'demo-button', 'css/onboarding.css', 'css/caesar-ui.css', 'otpauth://'] as $legacy) {
                $this->assertStringNotContainsString($legacy, $html, $path);
            }
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertSeeVuexyAuthStylesInSourceOrder($html);
        }
    }

    public function test_reference_assets_keep_reviewed_fingerprints_and_translations_match(): void
    {
        $files = json_decode(file_get_contents(base_path('tests/Fixtures/ui-reference-hashes.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($files as $file => $hash) {
            $this->assertSame($hash, hash_file('sha256', public_path('ui-reference/'.$file)), $file);
        }
        $this->assertSame(array_keys(require base_path('lang/ar/ui_reference.php')), array_keys(require base_path('lang/en/ui_reference.php')));
        $this->assertFileDoesNotExist(public_path('ui-reference/owner-data.js'));
        $this->assertFileDoesNotExist(public_path('ui-reference/app.js'));
    }

    #[DataProvider('locales')]
    public function test_staff_presentation_keeps_own_session_controls_and_no_owner_navigation(string $locale): void
    {
        app()->setLocale($locale);
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.http_only', true);
        $this->get('/login?lang='.$locale)->assertOk();
        $html = view('staff.home', [
            'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
            'user' => (object) ['display_name_ar' => 'موظف الاختبار', 'display_name_en' => 'Test staff', 'account_code' => 'CR-TEST'],
            'department' => (object) ['name_ar' => 'قسم الاختبار', 'name_en' => 'Test department', 'status' => 'inactive'],
            'role' => 'department_head', 'errors' => new ViewErrorBag,
        ])->render();
        $this->assertSeeStylesInSourceOrder($html);
        $this->assertStringContainsString(__('staff.waiting_title'), $html);
        foreach (['staff.logout', 'staff.session-status', 'staff.activity'] as $route) {
            $this->assertStringContainsString(e(route($route)), $html);
        }
        $this->assertStringContainsString('method="post"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertDoesNotMatchRegularExpression('~href="https?://[^/]+/owner(?:[/?"]|$)~', $html);
        $this->assertStringNotContainsString('onboarding.css', $html);
        $this->assertStringNotContainsString('ui-reference/', $html);
        $this->assertStringContainsString('CR-TEST', $html);
    }

    private function assertSeeStylesInSourceOrder(string $html): void
    {
        $offset = 0;
        foreach (['ui/vuexy/core.css', 'ui/vuexy/icons.css', 'css/vuexy-workspace.css'] as $sheet) {
            $position = strpos($html, $sheet.'?v=', $offset);
            $this->assertNotFalse($position, $sheet);
            $offset = $position + 1;
        }
    }

    private function assertSeeVuexyAuthStylesInSourceOrder(string $html): void
    {
        $offset = 0;
        foreach (['ui/vuexy/core.css', 'ui/vuexy/page-auth.css', 'ui/vuexy/icons.css', 'css/vuexy-auth.css'] as $sheet) {
            $position = strpos($html, $sheet.'?v=', $offset);
            $this->assertNotFalse($position, $sheet);
            $offset = $position + 1;
        }
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
