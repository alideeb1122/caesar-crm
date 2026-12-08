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
        $this->assertMatchesRegularExpression('~<button class="btn btn-icon workspace-request-submit" type="submit"\s+name="view" value="all"~', $html);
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

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$html);

        return new \DOMXPath($dom);
    }

    private function row(array $values): object
    {
        return (object) ($values + ['public_id' => 'VIS-000001', 'customer_name' => 'Customer', 'creator_name_ar' => 'موظف', 'creator_name_en' => 'Clerk',
            'stage' => 'awaiting_head', 'claimed_at' => null, 'claimed_by_me' => 0, 'round_number' => 1, 'files_ready' => 1,
            'return_reason' => null, 'returned_at' => '2026-11-01 09:00:00', 'resubmitted_at' => '2026-11-02 10:00:00']);
    }

    #[DataProvider('locales')]
    public function test_employee_home_leads_with_the_next_step_and_keeps_every_stage_count_and_row_action(string $locale): void
    {
        $counts = ['new' => 3, 'awaiting_employee' => 7, 'awaiting_head' => 1, 'change_request' => 2, 'approved' => 4];
        $returned = $this->row(['public_id' => 'VIS-000201', 'stage' => 'awaiting_employee', 'customer_name' => '<b>عميل</b>', 'return_reason' => '<i>أعد الجواز</i>']);
        $waiting = $this->row(['public_id' => 'VIS-000202']);
        $html = $this->home($locale, 'employee', ['counts' => $counts, 'returned' => [$returned], 'awaiting_head' => [$waiting]]);
        $xpath = $this->xpath($html);
        $url = fn (string $name, array $query = []): string => route($name, ['lang' => $locale] + $query);

        // The next step is the real returned count, with a keyboard-reachable jump to the returned queue heading.
        $this->assertSame(1, $xpath->query('//section[@data-visa-next="correct"][contains(@class,"is-attention")]//h2[@id="visa-next-title"][.="'.__('visa_workspace.next_correct_title').'"]')->length);
        $this->assertStringContainsString(e(__('visa_workspace.next_correct_help', ['count' => 7])), $html);
        $this->assertSame(1, $xpath->query('//section[@data-visa-next]//a[@href="#visa-queue-returned"]')->length);
        $this->assertSame(1, $xpath->query('//h2[@id="visa-queue-returned"]')->length);

        // Every stage keeps exactly one real count linked to its own list, in request order and grouped by who acts next.
        $this->assertSame(['intake', 'employee', 'decision', 'finance'], array_map(fn (\DOMElement $step): string => $step->getAttribute('data-visa-step'),
            iterator_to_array($xpath->query('//ol[contains(@class,"visa-home-flow")]/li'))));
        foreach ($counts as $stage => $count) {
            $this->assertSame(1, $xpath->query('//*[@data-stage-count="'.$stage.'"]')->length, $stage);
            $this->assertSame(1, $xpath->query('//a[@href="'.$url('staff.visa-requests.index', ['stage' => $stage]).'"]/*[@data-stage-count="'.$stage.'"][.="'.$count.'"]')->length, $stage);
            $this->assertStringContainsString(e(__('visa_workspace.stage_options.'.$stage)), $html);
        }
        $this->assertSame(1, $xpath->query('//li[@data-visa-step="employee"][contains(@class,"is-attention")]//*[.="'.__('visa_workspace.your_turn').'"]')->length);
        $this->assertSame(1, $xpath->query('//*[contains(@class,"visa-home-turn")]')->length);
        $this->assertSame(4, $xpath->query('//section[@aria-labelledby="visa-counts-title"]//h3')->length);

        // The returned queue says it shows only the latest rows; both rows keep their actions, and only the returned one is correctable.
        $this->assertStringContainsString(e(__('visa_workspace.shown_latest', ['shown' => 1, 'total' => 7])), $html);
        $this->assertSame(1, substr_count($html, 'href="'.$url('staff.visa-requests.correction', ['publicId' => 'VIS-000201']).'"'));
        $this->assertStringNotContainsString($url('staff.visa-requests.correction', ['publicId' => 'VIS-000202']), $html);
        foreach (['VIS-000201', 'VIS-000202'] as $publicId) {
            $this->assertSame(1, $xpath->query('//li[contains(@class,"visa-home-row")]//a[@href="'.$url('staff.visa-requests.show', ['publicId' => $publicId]).'"]')->length, $publicId);
        }
        $this->assertStringContainsString(e('<i>أعد الجواز</i>'), $html);
        $this->assertStringNotContainsString('<i>أعد الجواز</i>', $html);
        $this->assertStringNotContainsString('<b>عميل</b>', $html);

        // Head-only parts never reach the employee.
        $this->assertStringNotContainsString('data-visa-notices', $html);
        $this->assertStringNotContainsString(e(__('visa_workspace.flow_finance_help')), $html);
        $this->assertStringNotContainsString($url('staff.finance-delivery.index'), $html);
        $this->assertSame(1, $xpath->query('//main[@id="content"]//section[@aria-labelledby="visa-counts-title"]')->length);
        $this->assertSame(0, $xpath->query('//main//a[contains(@href,"/staff/visa/reviews")]')->length);

        $clear = $this->home($locale, 'employee', ['counts' => array_fill_keys(VisaRequestSearch::STAGES, 0), 'returned' => [], 'awaiting_head' => []]);
        $this->assertStringContainsString('data-visa-next="clear"', $clear);
        $this->assertStringContainsString(e(__('visa_workspace.next_clear_title')), $clear);
        $this->assertStringNotContainsString('href="#visa-queue-returned"', $clear);
        $this->assertStringNotContainsString('visa-home-turn', $clear);
        $this->assertStringNotContainsString(e(__('visa_workspace.shown_latest', ['shown' => 0, 'total' => 0])), $clear);
        $this->assertStringContainsString(e(__('visa_workspace.employee_returned_empty')), $clear);
    }

    #[DataProvider('locales')]
    public function test_head_home_follows_the_request_lifecycle_and_keeps_queued_apart_from_delivered(string $locale): void
    {
        $counts = ['new' => 4, 'awaiting_employee' => 2, 'awaiting_head' => 2, 'change_request' => 3, 'approved' => 6];
        $mine = $this->row(['public_id' => 'VIS-000301', 'creator_name_ar' => '<b>موظف</b>', 'creator_name_en' => '<b>Clerk</b>']);
        $other = $this->row(['public_id' => 'VIS-000302', 'claimed_at' => '2026-11-03 08:00:00', 'claimed_by_me' => 0]);
        $html = $this->home($locale, 'department_head', ['counts' => $counts, 'new_ready' => 1, 'awaiting_head' => [$mine, $other],
            'notices' => ['delivered' => 2, 'pending' => 3, 'attention' => 1, 'superseded' => 0]]);
        $xpath = $this->xpath($html);
        $url = fn (string $name, array $query = []): string => route($name, ['lang' => $locale] + $query);

        // New submissions, returns with employees, the head's decisions (corrections and proposals) and approvals, in that order.
        $this->assertStringNotContainsString('data-visa-next', $html);
        foreach (['intake' => ['new'], 'employee' => ['awaiting_employee'], 'decision' => ['awaiting_head', 'change_request'], 'finance' => ['approved']] as $group => $stages) {
            $this->assertSame(1, $xpath->query('//li[@data-visa-step="'.$group.'"]/div/h3[.="'.__('visa_workspace.flow.head.'.$group).'"]')->length, $group);
            foreach ($stages as $stage) {
                $href = $url('staff.visa-reviews.index', ['view' => 'all', 'stage' => $stage]);
                $this->assertSame(1, $xpath->query('//li[@data-visa-step="'.$group.'"]//a[@href="'.$href.'"]/*[@data-stage-count="'.$stage.'"][.="'.$counts[$stage].'"]')->length, $stage);
            }
        }
        $this->assertSame(1, $xpath->query('//li[@data-visa-step="intake"]//*[.="'.__('visa_workspace.new_ready', ['count' => 1]).'"]')->length);
        $this->assertSame(1, $xpath->query('//li[@data-visa-step="decision"][contains(@class,"is-attention")]')->length);
        $this->assertSame(1, $xpath->query('//*[contains(@class,"visa-home-turn")]')->length);
        $this->assertSame(1, $xpath->query('//li[@data-visa-step="finance"]//p[.="'.__('visa_workspace.flow_finance_help').'"]')->length);

        // Decision rows: decide only an unclaimed ready round, open one another head holds; names stay escaped.
        $this->assertSame(1, $xpath->query('//a[@href="'.$url('staff.visa-reviews.show', ['publicId' => 'VIS-000301']).'"][contains(@class,"btn-primary")][starts-with(normalize-space(.),"'.__('visa_workspace.decide').'")]')->length);
        $this->assertSame(1, $xpath->query('//a[@href="'.$url('staff.visa-reviews.show', ['publicId' => 'VIS-000302']).'"][contains(@class,"btn-outline-primary")][starts-with(normalize-space(.),"'.__('visa_workspace.open').'")]')->length);
        $this->assertStringContainsString(e('<b>'.($locale === 'ar' ? 'موظف' : 'Clerk').'</b>'), $html);
        $this->assertStringNotContainsString('<b>Clerk</b>', $html);
        $this->assertStringNotContainsString(e(__('visa_workspace.shown_latest', ['shown' => 2, 'total' => 2])), $html);

        // Latest notice states: needs attention first, each with its own word; queued is never shown as delivered.
        $this->assertSame(['attention', 'pending', 'delivered', 'superseded'], array_map(fn (\DOMElement $count): string => $count->getAttribute('data-notice-count'),
            iterator_to_array($xpath->query('//section[@data-visa-notices]//*[@data-notice-count]'))));
        foreach (['attention' => 1, 'pending' => 3, 'delivered' => 2, 'superseded' => 0] as $group => $count) {
            $this->assertSame(1, $xpath->query('//span[contains(@class,"visa-home-notice-'.$group.'")][span[@data-notice-count="'.$group.'"][.="'.$count.'"]][span[.="'.__('visa_workspace.notices.'.$group).'"]]')->length, $group);
        }
        $this->assertNotSame(__('visa_workspace.notices.pending'), __('visa_workspace.notices.delivered'));
        $this->assertStringContainsString(e(__('visa_workspace.notices_help')), $html);
        $this->assertSame(1, $xpath->query('//section[@data-visa-notices]//a[@href="'.$url('staff.finance-delivery.index').'"]')->length);

        // Employee actions and Owner pages are not the head's.
        $this->assertStringNotContainsString($url('staff.visa-requests.create'), $html);
        $this->assertStringNotContainsString('/correction', $html);
        $this->assertSame(0, $xpath->query('//main//a[contains(@href,"/owner")]')->length);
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
