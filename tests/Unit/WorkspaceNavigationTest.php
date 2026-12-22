<?php

namespace Tests\Unit;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * CRM-UI-DEC15 without a database: the team sidebar (staff, heads, HR, Finance) is drawn in compact groups after the Owner's
 * menu. Each role keeps exactly the destinations its presentation flags already allowed, in desktop and no-JS menus alike;
 * the group of the current page opens with that page marked; a single permitted link is shown directly; live counts stay
 * on their links; and nothing of the Owner's menu reaches a team page. Access itself is re-checked by each module.
 */
class WorkspaceNavigationTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function render(string $locale, string $role, string $code, string $route = 'staff.sessions', array $extra = []): DOMXPath
    {
        app()->setLocale($locale);
        $request = Request::create(route($route, ['lang' => $locale]));
        $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
        $this->app->instance('request', $request);
        $html = view('staff.sessions', [
            'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'errors' => new ViewErrorBag, 'sessions' => [],
            'user' => (object) ['display_name_ar' => 'موظف', 'display_name_en' => 'Staff', 'account_code' => 'CR-TEST'],
            'department' => (object) ['code' => $code, 'status' => 'active', 'name_ar' => 'قسم', 'name_en' => 'Department'], 'role' => $role,
        ] + $extra)->render();
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($document);
    }

    private function cls(string $class): string
    {
        return 'contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")';
    }

    /** @return list<string> */
    private function hrefs(DOMXPath $xpath, string $query, ?DOMElement $context = null): array
    {
        return array_map(fn (DOMElement $link): string => $link->getAttribute('href'), iterator_to_array($xpath->query($query, $context)));
    }

    private function url(string $locale, string $name, array $query = []): string
    {
        return route($name, $query + ['lang' => $locale]);
    }

    #[DataProvider('locales')]
    public function test_a_reservations_head_gets_the_same_destinations_in_ordered_groups_without_owner_items(string $locale): void
    {
        $xpath = $this->render($locale, 'department_head', 'RESERVATIONS', 'staff.home');
        $menu = '//aside[@id="layout-menu"]//ul['.$this->cls('menu-inner').']';
        $direct = $this->hrefs($xpath, $menu.'/li/a['.$this->cls('menu-link').']');
        $this->assertSame([$this->url($locale, 'staff.daily-report.index'), $this->url($locale, 'staff.home')], $direct, 'The daily report stays first, then home.');

        $groups = [];
        foreach (iterator_to_array($xpath->query($menu.'/li[@data-workspace-nav-group]')) as $group) {
            $groups[$group->getAttribute('data-workspace-nav-group')] = $this->hrefs($xpath, './ul['.$this->cls('menu-sub').']/li/a', $group);
        }
        $url = fn (string $name, array $query = []): string => $this->url($locale, $name, $query);
        $this->assertSame([
            'reservations' => [$url('staff.reservation-tickets.index'), $url('staff.reservation-tickets.corrections'), $url('staff.reservation-ground.index'),
                $url('staff.reservation-report.index'), $url('staff.finance-recipients.index'), $url('staff.finance-delivery.index'), $url('staff.reservation-suppliers.index')],
            'argo' => [$url('staff.argo.index'), $url('staff.argo.reports.index'), $url('staff.argo.settings')],
            'workday' => [$url('staff.calendar.index'), $url('staff.attendance.index'), $url('staff.announcements.index')],
            'services' => [$url('staff.complaints.index'), $url('staff.department-files.index'), $url('staff.sessions')],
        ], $groups);
        $this->assertSame(1, $xpath->query($menu.'/li[@data-workspace-nav-group="argo"][@data-argo-nav]')->length, 'The Argo group keeps its marker.');

        // The desktop sidebar and the no-JS narrow menu list the same destinations once each, all of them team routes.
        $desktop = $this->hrefs($xpath, $menu.'//a['.$this->cls('menu-link').']');
        $this->assertCount(18, $desktop);
        $this->assertSame($desktop, $this->hrefs($xpath, '//details['.$this->cls('workspace-mobile-menu').']//ul['.$this->cls('menu-inner').']//a['.$this->cls('menu-link').']'));
        $this->assertSame($desktop, array_values(array_unique($desktop)));
        foreach ($desktop as $href) {
            $this->assertStringStartsWith(url('/staff'), $href);
        }
        $this->assertSame(0, $xpath->query('//*[@data-owner-nav-group]')->length);
        foreach (__('owner_navigation.groups') as $label) {
            $this->assertSame(0, $xpath->query('//*[@id="layout-menu"]//*[normalize-space(text())="'.$label.'"]')->length, $label);
        }
    }

    #[DataProvider('locales')]
    public function test_group_toggles_are_keyboard_buttons_with_bundled_icons_and_a_hint_only_where_counts_live(string $locale): void
    {
        $xpath = $this->render($locale, 'department_head', 'RESERVATIONS', 'staff.home');
        $toggles = $xpath->query('//aside[@id="layout-menu"]//li[@data-workspace-nav-group]/button');
        $this->assertSame(4, $toggles->length);
        $bundled = file_get_contents(public_path('ui/vuexy/icons.css'));
        foreach (iterator_to_array($toggles) as $toggle) {
            $this->assertSame('button', $toggle->getAttribute('type'));
            $this->assertTrue(str_contains(' '.$toggle->getAttribute('class').' ', ' menu-toggle '));
            $this->assertSame('false', $toggle->getAttribute('aria-expanded'), 'Home opens no group.');
            $this->assertNotSame('', trim($xpath->query('./div', $toggle)->item(0)?->textContent ?? ''));
            $this->assertSame(1, $xpath->query('following-sibling::*[1][self::ul]['.$this->cls('menu-sub').']', $toggle)->length);
        }
        foreach (iterator_to_array($xpath->query('//aside[@id="layout-menu"]//*['.$this->cls('menu-icon').']')) as $icon) {
            $this->assertSame('true', $icon->getAttribute('aria-hidden'));
            $this->assertSame(1, preg_match('/ tabler-([a-z0-9-]+)$/', $icon->getAttribute('class'), $glyph));
            $this->assertStringContainsString('.tabler-'.$glyph[1].' {', $bundled, $glyph[1]);
        }
        // Live counts stay on their own links; only groups holding one carry the closed-group hint.
        $hinted = array_map(fn (DOMElement $group): string => $group->getAttribute('data-workspace-nav-group'),
            iterator_to_array($xpath->query('//aside[@id="layout-menu"]//li[@data-workspace-nav-group][button/*[@data-nav-group-hint]]')));
        $this->assertSame(['reservations', 'argo', 'workday', 'services'], $hinted);
        // CRM-V5-22: every count starts hidden and is filled only by the signed-in user's own summary.
        $this->assertSame(['ground_reminders', 'finance', 'argo_reports', 'calendar', 'attendance', 'announcements', 'complaints'],
            array_map(fn (DOMElement $badge): string => $badge->getAttribute('data-nav-attention'), iterator_to_array($xpath->query('//aside[@id="layout-menu"]//a/*[@data-nav-attention][@hidden]'))));
    }

    public static function currentPages(): array
    {
        $cases = [];
        foreach (['staff.home' => null, 'staff.daily-report.index' => null, 'staff.reservation-tickets.index' => 'reservations', 'staff.reservation-tickets.corrections' => 'reservations',
            'staff.finance-delivery.index' => 'reservations', 'staff.argo.index' => 'argo', 'staff.argo.reports.index' => 'argo', 'staff.argo.settings' => 'argo', 'staff.calendar.index' => 'workday',
            'staff.announcements.index' => 'workday', 'staff.department-files.index' => 'services', 'staff.sessions' => 'services'] as $route => $group) {
            foreach (['ar', 'en'] as $locale) {
                $cases[$route.' '.$locale] = [$locale, $route, $group];
            }
        }

        return $cases;
    }

    #[DataProvider('currentPages')]
    public function test_the_current_page_opens_only_its_own_group_and_marks_one_destination(string $locale, string $route, ?string $open): void
    {
        $xpath = $this->render($locale, 'department_head', 'RESERVATIONS', $route);
        foreach (['//aside[@id="layout-menu"]', '//details['.$this->cls('workspace-mobile-menu').']'] as $root) {
            $marked = $xpath->query($root.'//a[@aria-current="page"]');
            $this->assertSame(1, $marked->length, $root);
            $this->assertSame($this->url($locale, $route), $marked->item(0)->getAttribute('href'));
            $this->assertSame(1, $xpath->query($root.'//li['.$this->cls('active').']/a['.$this->cls('menu-link').']')->length, 'Only the marked destination carries the active fill.');
            foreach (iterator_to_array($xpath->query($root.'//li[@data-workspace-nav-group]')) as $group) {
                $isOpen = $group->getAttribute('data-workspace-nav-group') === $open;
                $this->assertSame($isOpen ? 'true' : 'false', $xpath->query('./button', $group)->item(0)->getAttribute('aria-expanded'));
                $this->assertSame($isOpen, str_contains(' '.$group->getAttribute('class').' ', ' open '));
                $this->assertSame($isOpen ? 1 : 0, $xpath->query('.//a[@aria-current="page"]', $group)->length);
            }
        }
    }

    #[DataProvider('locales')]
    public function test_a_single_permitted_link_is_shown_directly_and_finance_counts_appear_only_above_zero(string $locale): void
    {
        $visa = $this->render($locale, 'employee', 'VISA', 'staff.visa-requests.index');
        $menu = '//aside[@id="layout-menu"]//ul['.$this->cls('menu-inner').']';
        $this->assertSame(0, $visa->query($menu.'/li[@data-workspace-nav-group="visa"]')->length);
        $this->assertSame(1, $visa->query($menu.'/li['.$this->cls('active').']/a[@aria-current="page"][@href="'.$this->url($locale, 'staff.visa-requests.index').'"]/*[@data-nav-attention="visa_returned"]')->length);
        $this->assertSame(0, $visa->query('//*[@data-argo-nav] | //*[@data-daily-report-nav]')->length);

        $finance = $this->render($locale, 'employee', 'FINANCE', 'staff.finance-inbox.visa', ['financeUnread' => ['visa' => 3, 'tickets' => 0]]);
        $group = $menu.'/li[@data-workspace-nav-group="finance"]['.$this->cls('open').']';
        $this->assertSame([$this->url($locale, 'staff.finance-daily-report.index'), $this->url($locale, 'staff.finance-inbox.index'), $this->url($locale, 'staff.finance-inbox.visa'),
            $this->url($locale, 'staff.finance-inbox.tickets'), $this->url($locale, 'staff.finance-reports.index')], $this->hrefs($finance, $group.'/ul/li/a'));
        $this->assertSame(__('finance_inbox.section'), trim($finance->query($group.'/button/div')->item(0)->textContent));
        $this->assertSame(['3'], array_map(fn (DOMElement $badge): string => $badge->textContent, iterator_to_array($finance->query($group.'//a/span['.$this->cls('bg-label-primary').']'))));
        $this->assertSame(1, $finance->query($group.'/button/*[@data-nav-group-hint]')->length);
    }

    #[DataProvider('locales')]
    public function test_hr_keeps_its_own_handling_entries_inside_the_workday_group(string $locale): void
    {
        $xpath = $this->render($locale, 'hr', 'HR');
        $workday = $this->hrefs($xpath, '//aside[@id="layout-menu"]//li[@data-workspace-nav-group="workday"]/ul/li/a');
        $this->assertSame([$this->url($locale, 'staff.calendar.index'), $this->url($locale, 'staff.attendance.index'), $this->url($locale, 'staff.attendance-hr.index'),
            $this->url($locale, 'staff.complaints.hr.index'), $this->url($locale, 'staff.announcements.index')], $workday);
        $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]//ul['.$this->cls('menu-inner').']/li[1][@data-daily-report-nav]')->length);
    }

    public function test_every_live_count_has_a_menu_entry_a_script_field_and_a_label_in_both_languages(): void
    {
        $markup = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $markup .= file_get_contents($file->getPathname());
        }
        preg_match_all("/'attention' => '([a-z_]+)'/", $markup, $entries);
        $script = file_get_contents(public_path('js/calendar-notification-badge.js'));
        foreach (array_unique($entries[1]) as $entry) {
            $this->assertMatchesRegularExpression('/[ {]'.$entry.': \[/', $script, $entry);
            foreach (['ar', 'en'] as $locale) {
                $this->assertArrayHasKey($entry, require lang_path($locale.'/staff_notification_menu.php'), $locale);
            }
        }
        // Leave decisions are added to the attendance entry; every other key of PendingWork is its own entry.
        preg_match_all("/^            '([a-z_]+)' => /m", file_get_contents(app_path('Notifications/PendingWork.php')), $counts);
        $this->assertGreaterThan(9, count(array_unique($counts[1])));
        foreach (array_diff(array_unique($counts[1]), ['leave_decisions']) as $count) {
            $this->assertContains($count, $entries[1], $count);
        }
        $this->assertStringContainsString("'leave_decisions'", $script);
    }
}
