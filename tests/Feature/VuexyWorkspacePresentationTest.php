<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VuexyWorkspacePresentationTest extends TestCase
{
    #[DataProvider('locales')]
    public function test_owner_sessions_render_in_vuexy_shell_with_preserved_session_controls(string $locale): void
    {
        $html = view('owner.sessions', $this->owner($locale, 'sessions') + ['sessions' => $this->sessions()])->render();
        $xpath = $this->xpath($html);
        $this->assertWorkspaceShell($xpath, $html, $locale, 'owner', 20);
        $this->assertSessionControls($xpath, $html, $locale, 'owner');
        $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]//a[@aria-current="page"][@href="'.route('owner.sessions', ['lang' => $locale]).'"]')->length);
        $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]//li[@data-owner-nav-group="company"]['.$this->cls('open').']/button[@aria-expanded="true"]')->length);
    }

    #[DataProvider('locales')]
    public function test_staff_sessions_render_only_scoped_navigation_without_owner_capabilities(string $locale): void
    {
        app()->setLocale($locale);
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.http_only', true);
        $this->get('/login?lang='.$locale)->assertOk();
        $html = view('staff.sessions', [
            'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
            'user' => (object) ['display_name_ar' => '<b>ظ…ظˆط¸ظپ</b>', 'display_name_en' => '<b>Staff</b>', 'account_code' => 'CR-TEST'],
            'department' => (object) ['name_ar' => 'ظ‚ط³ظ… ط§ظ„ط§ط®طھط¨ط§ط±', 'name_en' => 'Test department', 'status' => 'inactive'],
            'role' => 'department_head', 'sessions' => $this->sessions(), 'errors' => new ViewErrorBag,
        ])->render();
        $xpath = $this->xpath($html);
        $this->assertWorkspaceShell($xpath, $html, $locale, 'staff', 3);
        $this->assertSessionControls($xpath, $html, $locale, 'staff');
        $hrefs = array_map(fn ($link) => $link->getAttribute('href'), iterator_to_array($xpath->query($this->desktopLinks())));
        // CRM-UI-DEC15: home leads as the Owner's overview does; a group left with one permitted link shows it directly.
        $this->assertSame([route('staff.home', ['lang' => $locale]), route('staff.calendar.index', ['lang' => $locale]), route('staff.sessions', ['lang' => $locale])], $hrefs);
        $this->assertDoesNotMatchRegularExpression('~href="https?://[^/]+/owner(?:[/?"]|$)~', $html);
        $this->assertStringNotContainsString(e(route('owner.accounts')), $html);
        // OWNER-NAV: the Owner's menu groups never reach a staff page.
        $this->assertSame(0, $xpath->query('//*[@data-owner-nav-group] | //*['.$this->cls('menu-toggle').'] | //ul['.$this->cls('menu-sub').']')->length);
        foreach (['daily', 'operations', 'company'] as $group) {
            $this->assertStringNotContainsString(e(__('owner_navigation.groups.'.$group)), $html);
        }
    }

    #[DataProvider('locales')]
    public function test_unavailable_owner_module_has_no_actions_or_fictional_data(string $locale): void
    {
        $presentation = $this->owner($locale, 'visa');
        $html = view('owner.workspace', $presentation)->render();
        $xpath = $this->xpath($html);
        $this->assertWorkspaceShell($xpath, $html, $locale, 'owner', 20);
        $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]//a[@aria-current="page"][@href="'.$presentation['workspaceUrls']['visa'].'"]')->length);
        $this->assertStringContainsString(__('owner_preview.visa'), $xpath->query('//main[@id="content"]//h1')->item(0)?->textContent ?? '');
        $this->assertStringContainsString(e(__('owner_workspace.unconnected')), $html);
        $this->assertSame(0, $xpath->query('//main[@id="content"]//form | //main[@id="content"]//input | //main[@id="content"]//select')->length);
        foreach (['OWN-DEMO', 'data-count=', 'simulation', 'chart-stroke', 'VIS-0'] as $fixture) {
            $this->assertStringNotContainsString($fixture, $html);
        }
    }

    #[DataProvider('locales')]
    public function test_owner_reports_workspace_opens_the_existing_company_reports(string $locale): void
    {
        $html = view('owner.workspace', $this->owner($locale, 'reports'))->render();
        $xpath = $this->xpath($html);
        $this->assertSame(4, $xpath->query('//main[@id="content"]//*[@data-owner-reports]//a')->length);
        foreach (['owner.visa-finance-report.index', 'owner.reservation-report.index', 'owner.attendance.report', 'owner.attendance.month'] as $route) {
            $url = route($route, ['lang' => $locale]);
            $this->assertSame(1, $xpath->query('//main[@id="content"]//*[@data-owner-reports]//a[@href="'.$url.'"]')->length, $route);
        }
        $this->assertStringNotContainsString(e(__('owner_workspace.unconnected')), $html);
    }

    #[DataProvider('locales')]
    public function test_every_glyph_has_a_heavier_stroke_and_lordicon_exports_stay_original(string $locale): void
    {
        // CRM-ICONS-21: the heavier glyph sheet follows every sheet that defines a glyph, in the workspace and on the login.
        $html = view('owner.sessions', $this->owner($locale, 'sessions') + ['sessions' => $this->sessions()])->render();
        $offset = 0;
        foreach (['ui/vuexy/icons.css', 'css/vuexy-workspace.css', 'css/workspace-interactions.css', 'css/workspace-motion.css', 'css/workspace-icons.css'] as $sheet) {
            $position = strpos($html, $sheet.'?v=', $offset);
            $this->assertNotFalse($position, $sheet);
            $offset = $position + 1;
        }
        config()->set('onboarding.http_enabled', true);
        config()->set('app.debug', false);
        config()->set('session.http_only', true);
        $this->assertStringContainsString('css/workspace-icons.css?v=', $this->get('/login?lang='.$locale)->assertOk()->getContent());

        $heavy = file_get_contents(public_path('css/workspace-icons.css'));
        $this->assertStringNotContainsString("stroke-width='2'", $heavy);
        $sources = file_get_contents(public_path('ui/vuexy/icons.css')).file_get_contents(public_path('css/vuexy-workspace.css'));
        preg_match_all('~\.(tabler-[a-z0-9-]+)\s*\{\s*--svg~', $sources, $glyphs);
        $this->assertGreaterThan(40, count($glyphs[1]));
        foreach (array_merge($glyphs[1], ['tabler-checklist', 'tabler-list']) as $glyph) {
            $this->assertMatchesRegularExpression('~\.'.$glyph.'\{--svg:url\("[^"]+stroke-width=\'2\.5\'~', $heavy, $glyph);
        }

        // The original Lordicon exports are kept byte for byte; the heavier strokes are applied to a parsed copy.
        preg_match_all('~^([a-z]+\.json) \| \S+ \| ([0-9a-f]{64})\r?$~m', file_get_contents(public_path('ui/lordicon/README.md')), $exports, PREG_SET_ORDER);
        $this->assertCount(count(glob(public_path('ui/lordicon/*.json'))), $exports);
        foreach ($exports as [, $file, $hash]) {
            $this->assertSame($hash, hash_file('sha256', public_path('ui/lordicon/'.$file)), $file);
        }
        $script = file_get_contents(public_path('js/workspace-motion.js'));
        $this->assertStringContainsString('JSON.stringify(embolden(data))', $script);
        $this->assertStringContainsString("if (glyph.closest('tbody')) return;", $script);
    }

    #[DataProvider('locales')]
    public function test_motion_error_pages_render_without_account_data_and_do_not_replay_a_post(string $locale): void
    {
        $request = request();
        $request->query->set('lang', $locale);
        $request->setMethod('POST');
        foreach ([401, 403, 404, 419, 429, 500, 502, 503, 504] as $status) {
            $html = view('errors.'.$status)->render();
            $this->assertStringContainsString('lang="'.$locale.'"', $html);
            $this->assertStringContainsString('data-motion-scene="'.$status.'"', $html);
            $this->assertStringNotContainsString('motion.errors.', $html);
            $this->assertStringNotContainsString('<form', $html);
            $this->assertStringContainsString('class="motion-action" href="'.e(in_array($status, [401, 419], true) ? route('login', ['lang' => $locale]) : url('/').'?lang='.$locale).'"', $html);
        }
    }

    private function assertWorkspaceShell(DOMXPath $xpath, string $html, string $locale, string $role, int $links): void
    {
        $this->assertSame(1, $xpath->query('//body['.$this->cls('vuexy-workspace').']')->length);
        $this->assertSame($links, $xpath->query($this->desktopLinks())->length);
        $mobile = $xpath->query('//details['.$this->cls('workspace-mobile-menu').']');
        $this->assertSame(1, $mobile->length);
        $this->assertFalse($mobile->item(0)->hasAttribute('open'));
        $hrefs = fn (string $query) => array_map(fn ($link) => $link->getAttribute('href'), iterator_to_array($xpath->query($query)));
        $this->assertSame($hrefs($this->desktopLinks()), $hrefs('//details['.$this->cls('workspace-mobile-menu').']//a['.$this->cls('menu-link').']'));
        $this->assertSame(0, $xpath->query('//aside[@id="layout-menu"]//form | //details['.$this->cls('workspace-mobile-menu').']//form')->length);
        $this->assertSame(1, $xpath->query('//main[@id="content"]')->length);

        $logout = $xpath->query('//form[@action="'.route($role.'.logout', ['lang' => $locale]).'"]');
        $this->assertSame(1, $logout->length);
        $this->assertSame('post', strtolower($logout->item(0)->getAttribute('method')));
        $this->assertSame(1, $xpath->query('.//input[@name="_token"]', $logout->item(0))->length);
        $this->assertSame(1, $xpath->query('//*[@id="workspace-logout"]')->length);
        $this->assertSame(1, $xpath->query('self::*[@id="workspace-logout"] | .//*[@id="workspace-logout"]', $logout->item(0))->length);
        $this->assertSame(1, $xpath->query('//*['.$this->cls('layout-navbar').']//form[@action="'.route($role.'.logout', ['lang' => $locale]).'"]')->length);

        $this->assertSame(1, $xpath->query('//*[@id="idle-warning"][@data-status-url="'.route($role.'.session-status').'"][@data-activity-url="'.route($role.'.activity').'"][@data-login-url="'.route('login', ['lang' => $locale]).'"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="stay-active"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="session-feedback"]')->length);

        $this->assertMatchesRegularExpression('~&lt;b&gt;(ط§ط³ظ…|Name|ظ…ظˆط¸ظپ|Staff)&lt;/b&gt;~u', $html);
        $this->assertDoesNotMatchRegularExpression('~<b>(ط§ط³ظ…|Name|ظ…ظˆط¸ظپ|Staff)</b>~u', $html);
        $code = $role === 'owner' ? 'OWN-TEST' : 'CR-TEST';
        $this->assertGreaterThan(0, $xpath->query('//*['.$this->cls('layout-navbar').']//text()[contains(., "'.$code.'")][not(ancestor::*['.$this->cls('sr-only').' or '.$this->cls('visually-hidden').'])]')->length);

        $offset = 0;
        // CRM-UI-DEC15: the shared surface and motion sheet follows the workspace sheet, ahead of page and theme sheets.
        foreach (['ui/vuexy/core.css', 'ui/vuexy/icons.css', 'ui/vuexy/perfect-scrollbar.css', 'css/vuexy-workspace.css', 'css/workspace-interactions.css', 'ui/vuexy/flatpickr/flatpickr.css', 'css/caesar-pickers.css', 'css/owner-notification-menu.css'] as $sheet) {
            $position = strpos($html, $sheet.'?v=', $offset);
            $this->assertNotFalse($position, $sheet);
            $offset = $position + 1;
        }
        $scripts = array_map(fn ($script) => basename(strtok($script->getAttribute('src'), '?')), iterator_to_array($xpath->query('//script')));
        sort($scripts);
        // CRM-MOTION-21: the V5 scenes (deferred) and the shell motion (in the head, before the first render).
        $expectedScripts = ['caesar-pickers.js', 'calendar-notification-badge.js', 'flatpickr.js', 'form-feedback.js', 'motion-scenes.js', 'owner-notification-menu.js', 'owner-session.js', 'perfect-scrollbar.js', 'sound-cues.js', 'vuexy-workspace-menu.js', 'workspace-interactions.js', 'workspace-motion.js'];
        $this->assertSame($expectedScripts, $scripts);
        // Both scripts must defer so the local library runs before the translated controls.
        $this->assertSame(1, $xpath->query('//script[@defer][contains(@src,"ui/vuexy/flatpickr/flatpickr.js?v=")]/following-sibling::script[@defer][@data-picker-strings][contains(@src,"js/caesar-pickers.js?v=")]')->length);
        $picker = $xpath->query('//script[@data-picker-strings]')->item(0);
        foreach (trans('pickers', [], $locale) as $key => $label) {
            $attribute = $picker->getAttribute('data-'.$key);
            $this->assertSame($label, is_array($label) ? explode('|', $attribute) : $attribute);
        }
        // It listens for the poller's summaries, so it is deferred ahead of the poller.
        $this->assertLessThan(strpos($html, 'js/calendar-notification-badge.js?v='), strpos($html, 'js/workspace-interactions.js?v='));
        $this->assertSame(2, $xpath->query('//script[@defer][contains(@src,"js/workspace-interactions.js?v=") or contains(@src,"js/calendar-notification-badge.js?v=")]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-owner-notification-menu]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-owner-menu-panel][@hidden][@id="'.$role.'-notifications-panel"]')->length);
        $this->assertLessThan(strpos($html, 'js/vuexy-workspace-menu.js?v='), strpos($html, 'ui/vuexy/perfect-scrollbar.js?v='));
        $this->assertSame(1, $xpath->query('//script[@type="module"][contains(@src,"vuexy-workspace-menu.js?v=")]')->length);
        $this->assertSame(2, $xpath->query('//button[@aria-controls="layout-menu"][@aria-label][@aria-expanded]')->length);
        $this->assertSame(1, $xpath->query('//input[@type="search"][@aria-label][not(@aria-expanded)]')->length);
        $this->assertSame(1, $xpath->query('//html['.$this->cls('no-js').' and '.$this->cls('layout-navbar-fixed').']')->length);
        $this->assertSame(1, $xpath->query('//button['.$this->cls('layout-overlay').'][@hidden]')->length);
        $this->assertSame(2, $xpath->query('//button[@aria-controls="layout-menu"][@hidden]')->length);
        $this->assertSame(1, $xpath->query('//*['.$this->cls('workspace-search').'][@role="search"][@hidden]')->length);
        // D-257: the menu filter belongs to the sidebar, outside the top bar and the duplicated no-JS menu.
        $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]/*['.$this->cls('workspace-search').']//input[@id="workspace-menu-search"]')->length);
        $this->assertSame(0, $xpath->query('//header//*['.$this->cls('workspace-search').']')->length);
        $this->assertSame(1, $xpath->query('//details['.$this->cls('workspace-account').']/summary[not(@aria-label)]/span['.$this->cls('visually-hidden').']')->length);
        $this->assertSame(1, $xpath->query('//details['.$this->cls('workspace-account').']//form[@id="workspace-logout"]')->length);
        $this->assertSame($links, $xpath->query($this->desktopLinks().'/div')->length);
        foreach (['template-customizer.js', 'assets/js/main.js', 'apexcharts', 'data-template='] as $demo) {
            $this->assertStringNotContainsString($demo, $html);
        }
        foreach (['ui-reference/', 'reference-navigation.js', 'vuexy-workspace.js', 'css/caesar-ui.css', 'owner-preview.css'] as $legacy) {
            $this->assertStringNotContainsString($legacy, $html);
        }
    }

    private function assertSessionControls(DOMXPath $xpath, string $html, string $locale, string $role): void
    {
        $this->assertStringContainsString('&lt;i&gt;Laptop&lt;/i&gt;', $html);
        $this->assertStringContainsString(e(__('owner.current')), $html);
        $this->assertStringContainsString('203.0.113.8', $html);
        $revoke = '//main[@id="content"]//*['.$this->cls('card').']//form[@method="post"][@data-busy-form][@action="%s"][input[@name="_token"]]//button[@type="submit"]['.$this->cls('btn').']';
        $this->assertSame(1, $xpath->query(sprintf($revoke, route($role.'.sessions.revoke', ['id' => 8, 'lang' => $locale])))->length);
        $this->assertStringNotContainsString(e(route($role.'.sessions.revoke', ['id' => 7, 'lang' => $locale])), $html);
        $all = $xpath->query('//main[@id="content"]//details[not(@open)]//form[@method="post"][@data-busy-form][@action="'.route($role.'.sessions.revoke-all', ['lang' => $locale]).'"][input[@name="_token"]]');
        $this->assertSame(1, $all->length);
        $this->assertStringContainsString(e(__('owner.revoke_all_help')), $html);
        $this->assertStringContainsString('data-busy-label="'.e(__('owner_ui.revoking_all')).'"', $html);
    }

    private function owner(string $locale, string $current): array
    {
        app()->setLocale($locale);
        $this->get('/preview/owner?lang='.$locale)->assertOk();
        $urls = [];
        foreach (array_merge(...array_values(config('owner_workspace'))) as $page) {
            $urls[$page] = route('owner.page', ['page' => $page, 'lang' => $locale]);
        }
        $urls['employees'] = route('owner.accounts', ['lang' => $locale]);

        return ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'current' => $current,
            'owner' => (object) ['display_name_ar' => '<b>ط§ط³ظ…</b>', 'display_name_en' => '<b>Name</b>', 'account_code' => 'OWN-TEST'],
            'overviewUrl' => route('owner.home', ['lang' => $locale]), 'sessionsUrl' => route('owner.sessions', ['lang' => $locale]),
            'departmentsUrl' => route('owner.departments', ['lang' => $locale]),
            'languageUrl' => route('owner.home', ['lang' => $locale === 'ar' ? 'en' : 'ar']),
            'workspaceUrls' => $urls, 'errors' => new ViewErrorBag];
    }

    private function sessions(): array
    {
        $session = ['user_agent_summary' => 'Test browser', 'created_at' => '2026-10-16 08:00:00', 'last_activity_at' => '2026-10-16 09:00:00'];

        return [
            $session + ['id' => 7, 'device_name' => '<i>Laptop</i>', 'current' => true, 'ip_address' => '203.0.113.7'],
            $session + ['id' => 8, 'device_name' => 'Phone', 'current' => false, 'ip_address' => '203.0.113.8'],
        ];
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($dom);
    }

    private function desktopLinks(): string
    {
        // Every destination, including those inside the Owner's menu groups.
        return '//aside[@id="layout-menu"]//ul['.$this->cls('menu-inner').']//li['.$this->cls('menu-item').']/a['.$this->cls('menu-link').']';
    }

    private function cls(string $class): string
    {
        return 'contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")';
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
