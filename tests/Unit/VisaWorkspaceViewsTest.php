<?php

namespace Tests\Unit;

use App\Visa\VisaRequestSearch;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Synthetic direct-Blade rendering of V-UX3b markup: the contextual head route-field group, the honest unavailable summary
 * and the separate toolbar request search. Not authorization or database evidence (see VisaWorkspaceHttpTest on MariaDB).
 */
class VisaWorkspaceViewsTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function select(int $route, array $old = [], array $errors = []): string
    {
        $bag = new ViewErrorBag;
        $bag->put('default', new MessageBag($errors));

        return view('visa.reviews._select', ['command' => 'return', 'prefix' => 'return', 'old' => $old, 'errors' => $bag,
            'item' => (object) ['requires_transport_route_snapshot' => $route]])->render();
    }

    private function home(string $locale, string $role, mixed $summary, mixed $financeAttention = null): string
    {
        app()->setLocale($locale);

        return view('staff.home', [
            'user' => (object) ['display_name_ar' => 'مستخدم', 'display_name_en' => 'User', 'account_code' => 'S-000123'],
            'department' => (object) ['code' => 'VISA', 'status' => 'active', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa department'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'visaSummary' => $summary, 'financeAttention' => $financeAttention, 'errors' => new ViewErrorBag, 'catalogLanguageUrl' => '/x',
        ])->render();
    }

    public function test_route_fields_are_a_closed_native_group_unless_the_request_or_selection_needs_them(): void
    {
        $closed = $this->select(0);
        $this->assertMatchesRegularExpression('~<details class="visa-route-fields mb-2" id="return-route-fields"\s*>~', $closed);
        // Still real checkboxes inside the group, so the head can deliberately return them without JavaScript.
        foreach (['transport_from', 'transport_to'] as $field) {
            $this->assertMatchesRegularExpression('~<details[^>]*>.*name="select\[\]" value="'.$field.'"~s', $closed);
        }
        $this->assertSame(1, substr_count($closed, 'value="transport_from"'));
        $this->assertStringContainsString('value="service_id"', $closed);
        $this->assertDoesNotMatchRegularExpression('~<details[^>]*>(?:(?!</details>).)*value="service_id"~s', $closed);

        $this->assertMatchesRegularExpression('~id="return-route-fields"\s+open~', $this->select(1));
        $kept = $this->select(0, ['command' => 'return', 'select' => ['transport_to'], 'notes' => [], 'reason' => 'r']);
        $this->assertMatchesRegularExpression('~id="return-route-fields"\s+open~', $kept);
        $this->assertMatchesRegularExpression('~value="transport_to" id="return-select-transport_to"\s+checked~', $kept);
        $error = $this->select(0, ['command' => 'return', 'select' => ['service_id'], 'notes' => [], 'reason' => 'r'], ['fields.transport_from' => ['مطلوب']]);
        $this->assertMatchesRegularExpression('~id="return-route-fields"\s+open~', $error);
        $this->assertStringContainsString('مطلوب', $error);
    }

    #[DataProvider('locales')]
    public function test_unavailable_summary_is_never_shown_as_zero_and_search_is_separate_from_the_menu(string $locale): void
    {
        $html = $this->home($locale, 'department_head', 'unavailable');
        $this->assertStringContainsString(e(__('visa_workspace.unavailable')), $html);
        $this->assertStringNotContainsString('data-stage-count', $html);
        $this->assertStringContainsString('class="workspace-request-search" method="get" action="'.route('staff.visa-reviews.index').'"', $html);
        $this->assertMatchesRegularExpression('~<button class="btn btn-icon btn-text-secondary" type="submit"\s+name="view" value="all"~', $html);
        $this->assertStringContainsString('id="workspace-menu-search"', $html, 'The menu filter stays.');
        // D-257: one request field and one submit in the top bar; the menu filter moves into the sidebar, apart from it.
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$html);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//header//input[@type="search"]')->length);
        $this->assertSame(1, $xpath->query('//header//form[@class="workspace-request-search"][@role="search"]//input[@name="q"][@id="workspace-request-q"][@placeholder="'.__('visa_workspace.search_placeholder').'"]')->length);
        $this->assertSame(1, $xpath->query('//header//button[@type="submit"][ancestor::form[@class="workspace-request-search"]]')->length);
        $this->assertSame(1, $xpath->query('//header//label[@for="workspace-request-q"]')->length);
        $this->assertSame(0, $xpath->query('//header//*[@id="workspace-menu-search"]')->length);
        $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]/div[contains(@class,"workspace-search")][@role="search"][@hidden]/input[@id="workspace-menu-search"][@aria-label]')->length);
        $this->assertSame(0, $xpath->query('//details[contains(@class,"workspace-mobile-menu")]//input')->length, 'No-JS menu stays plain links.');
        $this->assertStringContainsString(e(__('visa_workspace.head_ready_help')), $html);
        $this->assertStringNotContainsString(e(__('staff.ready_help')), $html);
    }

    public static function visaRoles(): array
    {
        return ['ar employee' => ['ar', 'employee'], 'en employee' => ['en', 'employee'], 'ar head' => ['ar', 'department_head'], 'en head' => ['en', 'department_head']];
    }

    #[DataProvider('visaRoles')]
    public function test_visa_home_keeps_one_role_action_and_folds_the_help_without_duplicating_the_sidebar(string $locale, string $role): void
    {
        $row = (object) ['public_id' => 'VIS-000123', 'customer_name' => '<b>عميل</b>', 'creator_name_ar' => 'موظف', 'creator_name_en' => 'Clerk', 'stage' => 'awaiting_head',
            'claimed_at' => null, 'claimed_by_me' => 0, 'round_number' => 1, 'files_ready' => null, 'resubmitted_at' => '2026-10-30 10:00:00'];
        $html = $this->home($locale, $role, ['counts' => ['awaiting_head' => 1] + array_fill_keys(VisaRequestSearch::STAGES, 0), 'new_ready' => 0, 'returned' => [], 'awaiting_head' => [$row],
            'notices' => ['delivered' => 0, 'pending' => 0, 'attention' => 0, 'superseded' => 0]]);
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$html);
        $xpath = new \DOMXPath($dom);
        $url = fn (string $name, array $query = []): string => route($name, $query + ['lang' => $locale]);

        // No permanent readiness alert and no buttons repeating sidebar links; the queues and real counts stay.
        $this->assertStringNotContainsString(e(__('staff.ready_title')), $html);
        $this->assertSame(0, $xpath->query('//div[contains(@class,"alert-info")]')->length);
        foreach ([$url('staff.sessions'), $url('staff.visa-catalog.index', ['kind' => 'country']), $url('staff.finance-recipients.index'), $url('staff.visa-requests.index')] as $href) {
            $this->assertSame(0, $xpath->query('//a[contains(@class,"btn")][@href="'.$href.'"]')->length, $href);
        }
        $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]//a[@href="'.$url('staff.sessions').'"]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-stage-count="awaiting_head"][.="1"]')->length);

        // One primary action the role already has: New request for the employee, the review queue for the head.
        $primary = $role === 'employee' ? $url('staff.visa-requests.create') : $url('staff.visa-reviews.index');
        $this->assertSame(1, $xpath->query('//div[contains(@class,"page-heading")]//a[contains(@class,"btn-primary")]')->length);
        $this->assertSame(1, $xpath->query('//div[contains(@class,"page-heading")]//a[@href="'.$primary.'"]')->length);
        $this->assertSame($role === 'employee' ? 1 : 0, substr_count($html, 'href="'.$url('staff.visa-requests.create').'"'));
        foreach ($role === 'employee' ? ['staff.visa-requests.index'] : ['staff.visa-reviews.index', 'staff.finance-recipients.index'] as $sidebar) {
            $this->assertSame(1, $xpath->query('//aside[@id="layout-menu"]//a[@href="'.$url($sidebar).'"]')->length, $sidebar);
        }

        // The full help, including the file safety disclosure, stays one native toggle away without JavaScript.
        $help = __($role === 'employee' ? 'visa_request_ui.staff_ready_help' : 'visa_workspace.head_ready_help');
        $this->assertSame(1, $xpath->query('//details[contains(@class,"visa-home-help")][not(@open)]/summary[.="'.__('visa_workspace.home_help_toggle').'"]')->length);
        $this->assertSame($help, trim($xpath->query('//details[contains(@class,"visa-home-help")]/p')->item(0)->textContent));

        // The queue row keeps an isolated, unbroken request ID, whole badges including the pending-files warning, and escaped names.
        $this->assertSame(1, $xpath->query('//bdi[@dir="ltr"][contains(@class,"visa-request-pid")][.="VIS-000123"]')->length);
        $this->assertSame(1, $xpath->query('//div[contains(@class,"visa-request-badges")]/span[.="'.__('visa_workspace.files_pending').'"]')->length);
        $this->assertStringContainsString(e('<b>عميل</b>'), $html);
        $this->assertStringNotContainsString('<b>عميل</b>', $html);
    }

    #[DataProvider('visaRoles')]
    public function test_finance_attention_is_visible_without_opening_a_request_but_never_fakes_an_empty_count(string $locale, string $role): void
    {
        $this->assertStringNotContainsString('data-finance-attention-summary', $this->home($locale, $role, null));
        $pending = $this->home($locale, $role, null, 2);
        $this->assertStringContainsString(e(__('finance_alerts.home_pending', ['count' => 2])), $pending);
        $this->assertStringContainsString('data-finance-attention-summary', $pending);
        $this->assertStringContainsString(e(route('staff.notifications.index', ['lang' => $locale, 'type' => 'finance_failure', 'status' => 'open'])), $pending);
        $this->assertStringNotContainsString('finance:deliver', $pending);

        $unavailable = $this->home($locale, $role, null, 'unavailable');
        $this->assertStringContainsString(e(__('finance_alerts.home_unavailable')), $unavailable);
        $this->assertStringNotContainsString(e(__('finance_alerts.home_pending', ['count' => 0])), $unavailable);
    }

    #[DataProvider('locales')]
    public function test_superseded_notices_are_labelled_apart_from_delivered(string $locale): void
    {
        $counts = array_fill_keys(VisaRequestSearch::STAGES, 0);
        $html = $this->home($locale, 'department_head', ['counts' => $counts, 'new_ready' => 0, 'awaiting_head' => [],
            'notices' => ['delivered' => 0, 'pending' => 0, 'attention' => 0, 'superseded' => 2]]);
        $this->assertStringContainsString('data-notice-count="superseded">2<', $html);
        $this->assertStringContainsString('data-notice-count="delivered">0<', $html);
        $this->assertStringContainsString(e(__('visa_workspace.notices.superseded')), $html);
    }

    #[DataProvider('locales')]
    public function test_all_requests_view_does_not_claim_to_show_only_ready_submitted_requests(string $locale): void
    {
        app()->setLocale($locale);
        foreach (['queue', 'all'] as $view) {
            $html = view('visa.reviews.index', [
                'user' => (object) ['display_name_ar' => 'رئيس', 'display_name_en' => 'Head', 'account_code' => 'S-000123'],
                'department' => (object) ['code' => 'VISA', 'status' => 'active'], 'role' => 'department_head',
                'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'errors' => new ViewErrorBag,
                'catalogLanguageUrl' => '/x', 'items' => new LengthAwarePaginator([], 0, 25),
                'filters' => app(VisaRequestSearch::class)->filters(['view' => $view], 'head')['filters'],
                'invalid' => [], 'options' => ['countries' => [], 'suppliers' => [], 'employees' => []],
            ])->render();
            $this->assertStringContainsString(e(__($view === 'all' ? 'visa_workspace.head_all_help' : 'visa_review_ui.queue_help')), $html);
            $this->assertStringNotContainsString(e(__($view === 'all' ? 'visa_review_ui.queue_help' : 'visa_workspace.head_all_help')), $html);
        }
    }
}
