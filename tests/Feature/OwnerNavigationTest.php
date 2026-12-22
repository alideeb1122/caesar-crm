<?php

namespace Tests\Feature;

use App\Http\Controllers\OwnerController;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * OWNER-NAV without a database: the grouped Owner menu as every Owner screen renders it through OwnerController::presentation,
 * in the desktop sidebar and the no-JS narrow menu alike. Groups keep the approved order, the current page opens only its
 * own group, and every destination the flat menu had is still there.
 */
class OwnerNavigationTest extends TestCase
{
    /** Every $current an Owner screen passes to OwnerController::presentation, with the group that must open (null: none). */
    private const SCREENS = [
        'overview' => null, 'calendar' => 'daily', 'attendance' => 'daily', 'assignments' => 'daily', 'announcements' => 'daily', 'department-reports' => 'daily',
        'visa' => 'operations', 'reservations' => 'operations', 'transport' => 'operations',
        'finance-reports' => 'finance', 'visa-finance-report' => 'finance', 'reservation-report' => 'finance', 'finance-delivery' => 'finance', 'finance-recipients' => 'finance',
        'hr' => 'company', 'departments' => 'company', 'employees' => 'company', 'reports' => 'company', 'files' => 'company',
        'conversations' => 'company', 'audit' => 'company', 'sessions' => 'company', 'settings' => 'company',
        // The notification centre is reached from the bell, as before; it opens no group.
        'notifications' => null,
    ];

    private function render(string $locale, string $current): DOMXPath
    {
        app()->setLocale($locale);
        $owner = (object) ['display_name_ar' => 'مالك', 'display_name_en' => 'Owner', 'account_code' => 'OWN-TEST'];
        $html = view('owner.workspace', OwnerController::presentation($locale, $owner, $current) + ['errors' => new ViewErrorBag, 'languageUrl' => '/x'])->render();
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($document);
    }

    private function cls(string $class): string
    {
        return 'contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")';
    }

    /** @return list<string> */
    private function hrefs(DOMXPath $xpath, string $root): array
    {
        return array_map(fn (DOMElement $link): string => $link->getAttribute('href'), iterator_to_array($xpath->query($root.'//ul['.$this->cls('menu-inner').']//a['.$this->cls('menu-link').']')));
    }

    #[DataProvider('locales')]
    public function test_overview_stays_first_then_four_groups_in_the_approved_order(string $locale): void
    {
        $xpath = $this->render($locale, 'overview');
        $menu = '//aside[@id="layout-menu"]//ul['.$this->cls('menu-inner').']';
        $top = $xpath->query($menu.'/li');
        $this->assertSame(5, $top->length);
        $first = $xpath->query('./a['.$this->cls('menu-link').']', $top->item(0))->item(0);
        $this->assertSame(route('owner.home', ['lang' => $locale]), $first?->getAttribute('href'));
        $this->assertSame(__('owner_preview.overview'), trim($first->textContent));

        $expected = [
            'daily' => [__('calendar_inbox.menu'), __('attendance_ui.title'), __('owner_preview.assignments'), __('owner_preview.announcements'), __('department_reports.owner.menu')],
            'operations' => [__('owner_preview.visa'), __('owner_preview.reservations'), __('owner_preview.transport')],
            'finance' => [__('finance_daily.menu'), __('finance_daily.previous_reports'), __('visa_finance_report.menu'), __('reservation_report.menu'),
                __('finance_delivery.owner_title'), __('finance_recipients.owner_title')],
            'company' => [__('owner_navigation.hr'), __('owner_departments.title'), __('owner_navigation.accounts'), __('owner_preview.reports'), __('owner_preview.files'),
                __('owner_navigation.conversations'), __('owner_preview.audit'), __('owner.sessions'), __('owner_preview.settings')],
        ];
        $groups = [];
        foreach (iterator_to_array($xpath->query($menu.'/li[@data-owner-nav-group]')) as $group) {
            $key = $group->getAttribute('data-owner-nav-group');
            $this->assertSame(__('owner_navigation.groups.'.$key), trim($xpath->query('./button/div', $group)->item(0)?->textContent ?? ''));
            $groups[$key] = array_map(fn (DOMElement $link): string => trim($link->textContent), iterator_to_array($xpath->query('./ul['.$this->cls('menu-sub').']/li/a', $group)));
        }
        $this->assertSame($expected, $groups);
        // OWNER-NAV-ICONS: every destination, desktop and narrow, leads with one decorative glyph bundled in icons.css.
        $bundled = file_get_contents(public_path('ui/vuexy/icons.css'));
        $nested = iterator_to_array($xpath->query('//ul['.$this->cls('menu-sub').']/li/a'));
        $this->assertCount(46, $nested);
        foreach ($nested as $link) {
            $icon = $xpath->query('./*', $link)->item(0);
            $this->assertSame(1, $xpath->query('./i', $link)->length, $link->textContent);
            $this->assertSame('i', $icon->nodeName, $link->textContent);
            $this->assertSame('true', $icon->getAttribute('aria-hidden'));
            $this->assertSame(1, preg_match('/(?:^| )menu-icon icon-base ti tabler-([a-z0-9-]+)$/', $icon->getAttribute('class'), $glyph), $link->textContent);
            $this->assertStringContainsString('.tabler-'.$glyph[1].' {', $bundled, $link->textContent);
        }
        // The two comprehensive report entries open the Owner's read-only Finance page and its latest-saves section.
        $finance = route('owner.finance-reports.index', ['lang' => $locale]);
        $financeLinks = iterator_to_array($xpath->query('//aside[@id="layout-menu"]//li[@data-owner-nav-group="finance"]//a'));
        $this->assertSame([$finance, $finance.'#owner-finance-daily-recent-title'], array_map(fn (DOMElement $link): string => $link->getAttribute('href'), array_slice($financeLinks, 0, 2)));
    }

    #[DataProvider('locales')]
    public function test_every_destination_of_the_flat_menu_stays_reachable_on_desktop_and_narrow_menus(string $locale): void
    {
        $xpath = $this->render($locale, 'visa');
        $desktop = $this->hrefs($xpath, '//aside[@id="layout-menu"]');
        // The no-JS narrow menu repeats the same destinations in the same order; with JS the sidebar itself is the drawer.
        $this->assertSame($desktop, $this->hrefs($xpath, '//details['.$this->cls('workspace-mobile-menu').']'));
        $this->assertSame($desktop, array_values(array_unique($desktop)), 'No destination is listed twice.');
        $previous = [route('owner.home', ['lang' => $locale]), route('owner.calendar.index', ['lang' => $locale]), route('owner.attendance.index', ['lang' => $locale]),
            route('owner.hr.summaries.index', ['lang' => $locale]), route('owner.departments', ['lang' => $locale]), route('owner.accounts', ['lang' => $locale]),
            route('owner.department-files.index', ['lang' => $locale]), route('owner.announcements.index', ['lang' => $locale]), route('owner.sessions', ['lang' => $locale]),
            route('owner.finance-recipients', ['lang' => $locale]), route('owner.finance-delivery', ['lang' => $locale]), route('owner.visa-finance-report.index', ['lang' => $locale]),
            route('owner.reservation-report.index', ['lang' => $locale]), route('owner.finance-reports.index', ['lang' => $locale]),
            // CRM-V5-22: the settings entry opens the report recipients instead of the status page.
            route('owner.department-reports.index', ['lang' => $locale]), route('owner.report-recipients.index', ['lang' => $locale])];
        foreach (['visa', 'reservations', 'transport', 'reports', 'assignments', 'conversations', 'audit'] as $page) {
            $previous[] = route('owner.page', ['page' => $page, 'lang' => $locale]);
        }
        foreach ($previous as $url) {
            $this->assertContains($url, $desktop);
        }
        foreach ($desktop as $url) {
            $route = Route::getRoutes()->match(Request::create(strtok($url, '#'), 'GET'));
            $this->assertStringStartsWith('owner.', $route->getName(), $url);
        }
        // Complaints and attendance summaries stay tabs of the HR entry, never entries of their own.
        $this->assertNotContains(route('owner.hr.complaints.index', ['lang' => $locale]), $desktop);
        $this->assertSame(24, count($desktop));
    }

    public static function screens(): array
    {
        $cases = [];
        foreach (array_keys(self::SCREENS) as $current) {
            foreach (['ar', 'en'] as $locale) {
                $cases[$current.' '.$locale] = [$locale, $current];
            }
        }

        return $cases;
    }

    #[DataProvider('screens')]
    public function test_the_current_page_opens_only_its_own_group_and_marks_one_destination(string $locale, string $current): void
    {
        $xpath = $this->render($locale, $current);
        $open = self::SCREENS[$current];
        foreach (['//aside[@id="layout-menu"]', '//details['.$this->cls('workspace-mobile-menu').']'] as $root) {
            $marked = $xpath->query($root.'//a[@aria-current="page"]');
            $this->assertSame($current === 'notifications' ? 0 : 1, $marked->length, $root);
            foreach (iterator_to_array($xpath->query($root.'//li[@data-owner-nav-group]')) as $group) {
                $isOpen = $group->getAttribute('data-owner-nav-group') === $open;
                $button = $xpath->query('./button', $group)->item(0);
                $this->assertSame($isOpen ? 'true' : 'false', $button->getAttribute('aria-expanded'), $group->getAttribute('data-owner-nav-group'));
                $this->assertSame($isOpen, str_contains(' '.$group->getAttribute('class').' ', ' open '));
                $this->assertSame($isOpen, str_contains(' '.$group->getAttribute('class').' ', ' active '));
                $this->assertSame($isOpen ? 1 : 0, $xpath->query('.//a[@aria-current="page"]', $group)->length);
            }
            if ($open === null && $current === 'overview') {
                $this->assertSame(route('owner.home', ['lang' => $locale]), $marked->item(0)->getAttribute('href'));
            }
            if ($marked->length === 1) {
                $this->assertTrue(str_contains(' '.$marked->item(0)->parentNode->getAttribute('class').' ', ' active '));
                $this->assertSame(1, $xpath->query($root.'//li['.$this->cls('active').']/a['.$this->cls('menu-link').']')->length, 'Only the marked destination carries the active fill.');
            }
        }
    }

    #[DataProvider('locales')]
    public function test_group_toggles_are_labelled_keyboard_buttons_and_the_menu_filter_indexes_grouped_links(string $locale): void
    {
        $xpath = $this->render($locale, 'hr');
        $toggles = $xpath->query('//aside[@id="layout-menu"]//li[@data-owner-nav-group]/button');
        $this->assertSame(4, $toggles->length);
        foreach (iterator_to_array($toggles) as $toggle) {
            $this->assertSame('button', $toggle->getAttribute('type'));
            $this->assertTrue(str_contains(' '.$toggle->getAttribute('class').' ', ' menu-toggle '));
            $this->assertContains($toggle->getAttribute('aria-expanded'), ['true', 'false']);
            $this->assertNotSame('', trim($toggle->textContent));
            $this->assertSame(1, $xpath->query('following-sibling::*[1][self::ul]['.$this->cls('menu-sub').']', $toggle)->length);
        }
        $this->assertSame(0, $xpath->query('//a[starts-with(@href, "javascript")]')->length);
        // The sidebar filter (vuexy-workspace-menu.js) indexes every link under .menu-inner, closed groups included.
        $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]//input[@id="workspace-menu-search"]')->length);
        $this->assertSame(24, $xpath->query('//aside[@id="layout-menu"]//ul['.$this->cls('menu-inner').']//a[@href]')->length);
        $this->assertSame(0, $xpath->query('//aside[@id="layout-menu"]//form')->length);
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }
}
