<?php

namespace Tests\Unit;

use App\Visa\VisaRequestSearch;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * S14-C1 synthetic direct-Blade rendering of the request list filters/rows and the employee request detail summary. Markup,
 * link and escaping contracts only; neither browser, mobile nor authorization evidence (see the MariaDB HTTP tests).
 */
class VisaRequestListDetailViewsTest extends TestCase
{
    private const XSS = '<script>alert("x")</script>';

    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function shell(string $locale, string $role = 'employee'): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'account_code' => 'S-000123'],
            'department' => (object) ['code' => 'VISA', 'status' => 'active', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa department'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'errors' => new ViewErrorBag, 'catalogLanguageUrl' => '/x',
        ];
    }

    private function row(array $overrides = []): object
    {
        return (object) ($overrides + ['public_id' => 'VIS-000007', 'request_mode' => 'visa', 'country_name_ar_snapshot' => 'الأردن', 'country_name_en_snapshot' => 'Jordan',
            'visa_type_name_ar_snapshot' => null, 'visa_type_name_en_snapshot' => null, 'service_name_ar_snapshot' => null, 'service_name_en_snapshot' => null,
            'customer_name' => self::XSS, 'creator_name_ar' => 'موظف', 'creator_name_en' => 'Employee', 'stage' => 'new', 'files_ready' => 1, 'status' => 'under_review',
            'submission_date' => '2026-10-20', 'return_reason' => null, 'returned_at' => null, 'resubmitted_at' => null, 'claimed_at' => null, 'claimed_by_me' => 0, 'round_number' => null]);
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$html);

        return new \DOMXPath($dom);
    }

    private function hrefQuery(string $href): array
    {
        parse_str((string) parse_url(html_entity_decode($href), PHP_URL_QUERY), $query);

        return $query;
    }

    private function index(string $locale, array $query, array $rows = []): string
    {
        $search = app(VisaRequestSearch::class)->filters($query, 'employee');

        return view('visa.requests.index', $this->shell($locale) + [
            'items' => new LengthAwarePaginator($rows, count($rows), 25, 1, ['path' => '/staff/visa/requests']),
            'filters' => $search['filters'], 'invalid' => $search['invalid'], 'options' => ['countries' => [], 'suppliers' => [], 'employees' => []],
        ])->render();
    }

    #[DataProvider('locales')]
    public function test_search_and_status_stay_in_sight_and_the_rest_folds_into_advanced_filters(string $locale): void
    {
        $xpath = $this->xpath($this->index($locale, []));
        // Search and status are outside the disclosure; the disclosure is closed, labelled and still holds real named controls.
        $this->assertSame(1, $xpath->query('//form[@id="requests-filters"]/div//input[@name="q"][@type="search"][not(ancestor::details)]')->length);
        $this->assertSame(1, $xpath->query('//form[@id="requests-filters"]//select[@name="status"][not(ancestor::details)]')->length);
        $this->assertSame(1, $xpath->query('//form[@id="requests-filters"]//select[@name="stage"][not(ancestor::details)]')->length);
        $this->assertSame(1, $xpath->query('//details[contains(@class,"visa-request-search-more")][not(@open)]/summary[contains(.,"'.__('visa_workspace.advanced_filters').'")]')->length);
        foreach (['per_page', 'payment', 'from', 'to'] as $field) {
            $this->assertSame(1, $xpath->query('//details//*[@name="'.$field.'"]')->length, $field);
        }
        $this->assertSame(1, $xpath->query('//label[@for="requests-filter-q"]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-filter-chips]')->length, 'No active filter feedback without a filter.');
        $this->assertSame(0, $xpath->query('//a[@data-filter-reset]')->length, 'Reset appears only after a filter is used.');
        $this->assertSame(1, $xpath->query('//form[@id="requests-filters"]//button[@type="submit"]')->length);
    }

    #[DataProvider('locales')]
    public function test_active_filters_are_listed_escaped_and_each_link_drops_only_its_own_condition(string $locale): void
    {
        $html = $this->index($locale, ['q' => self::XSS, 'status' => 'issued', 'stage' => 'approved', 'from' => '2026-10-01', 'per_page' => '50']);
        $this->assertStringNotContainsString(self::XSS, $html);
        $xpath = $this->xpath($html);
        $this->assertSame(1, $xpath->query('//details[contains(@class,"visa-request-search-more")][@open]')->length, 'Opens while an advanced filter is used.');
        $this->assertSame(1, $xpath->query('//*[@data-active-filters="1"]')->length, 'Only the date is an active advanced filter.');

        $chips = [];
        foreach ($xpath->query('//*[@data-filter-chips]//a[@data-filter-chip]') as $link) {
            $chips[$link->getAttribute('data-filter-chip')] = [$link->textContent, $this->hrefQuery($link->getAttribute('href'))];
            $this->assertStringStartsWith(route('staff.visa-requests.index').'?', $link->getAttribute('href'));
        }
        $this->assertSame(['q', 'status', 'stage', 'from'], array_keys($chips), 'Page size is not a narrowing filter.');
        $all = ['lang' => $locale, 'q' => self::XSS, 'status' => 'issued', 'stage' => 'approved', 'from' => '2026-10-01', 'per_page' => '50'];
        foreach ($chips as $field => [$text, $query]) {
            $this->assertSame(array_diff_key($all, [$field => true]), $query, $field);
            $this->assertStringContainsString(__('visa_workspace.filter.'.$field), $text);
            $this->assertStringContainsString(__('visa_workspace.remove_filter'), $text);
        }
        $this->assertStringContainsString(__('visa_request_ui.statuses.issued'), $chips['status'][0]);
        $this->assertStringContainsString(__('visa_workspace.stage_options.approved'), $chips['stage'][0]);
        $this->assertStringContainsString(self::XSS, $chips['q'][0], 'Shown as text, not markup.');
        // Submission-date filters keep their submission-date label.
        $this->assertStringContainsString(__('visa_workspace.filter.from'), $chips['from'][0]);
    }

    #[DataProvider('locales')]
    public function test_head_and_owner_rows_keep_their_own_actions_and_chips_keep_the_head_view(string $locale): void
    {
        $this->shell($locale, 'department_head');
        $search = app(VisaRequestSearch::class)->filters(['view' => 'all', 'country' => '4'], 'head');
        $options = ['countries' => [(object) ['id' => 4, 'name_ar' => 'الأردن', 'name_en' => 'Jordan']], 'suppliers' => [], 'employees' => []];
        $rows = [$this->row(), $this->row(['public_id' => 'VIS-000008', 'stage' => 'change_request'])];
        $items = new LengthAwarePaginator($rows, 2, 25, 1, ['path' => '/staff/visa/reviews']);
        $common = ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'items' => $items, 'filters' => $search['filters'], 'invalid' => [], 'options' => $options];

        $filters = $this->xpath(view('visa.requests._filters', $common + ['action' => '/staff/visa/reviews'])->render());
        $chip = $filters->query('//a[@data-filter-chip="country"]')->item(0);
        $this->assertNotNull($chip);
        $this->assertSame(['lang' => $locale, 'view' => 'all'], $this->hrefQuery($chip->getAttribute('href')));
        $this->assertStringContainsString($locale === 'ar' ? 'الأردن' : 'Jordan', $chip->textContent);

        $head = view('visa.requests._list', $common + ['reader' => 'head', 'caption' => 'c', 'emptyText' => 'e'])->render();
        $this->assertStringNotContainsString(self::XSS, $head);
        $xpath = $this->xpath($head);
        $this->assertSame(1, $xpath->query('//td[contains(@class,"visa-request-row-actions")]//a[contains(@class,"btn-primary")][@href="'.route('staff.visa-reviews.show', ['publicId' => 'VIS-000007', 'lang' => $locale]).'"]')->length);
        $this->assertSame(1, $xpath->query('//td[contains(@class,"visa-request-row-actions")]//a[@href="'.route('staff.visa-changes.show', ['publicId' => 'VIS-000008', 'lang' => $locale]).'"]')->length);
        $this->assertSame(2, $xpath->query('//span[contains(@class,"badge")][.="'.__('visa_request_ui.statuses.under_review').'"]')->length);

        $owner = $this->xpath(view('visa.requests._list', $common + ['reader' => 'owner', 'caption' => 'c', 'emptyText' => 'e'])->render());
        $this->assertSame(0, $owner->query('//a')->length, 'The Owner list stays without any action.');
        $this->assertSame(0, $owner->query('//td[contains(@class,"visa-request-row-actions")]')->length);
    }

    private function detail(string $locale, array $overrides = []): string
    {
        $item = (object) ($overrides + [
            'public_id' => 'VIS-000001', 'request_mode' => 'visa', 'country_name_ar_snapshot' => 'الأردن', 'country_name_en_snapshot' => 'Jordan',
            'visa_type_name_ar_snapshot' => null, 'visa_type_name_en_snapshot' => null, 'service_name_ar_snapshot' => null, 'service_name_en_snapshot' => null,
            'supplier_name_ar_snapshot' => null, 'supplier_name_en_snapshot' => null, 'custom_supplier_name' => null, 'requires_transport_route_snapshot' => 0,
            'transport_from' => null, 'transport_to' => null, 'payment_status' => 'on_account', 'cash_location' => null, 'cash_method' => null, 'cash_channel' => null,
            'customer_type' => 'regular_customer', 'customer_name' => self::XSS, 'phone' => null, 'submission_date' => '2026-10-18', 'currency_code' => 'USD',
            'sale_amount' => '10.000', 'cost_amount' => '4.000', 'initial_notes' => 'n', 'status' => 'submitted', 'preparation_status' => 'preparing',
            'created_at' => '2026-10-18 08:00:00', 'travelers' => ['N1', 'N2'], 'attachments' => [], 'transitions' => [],
        ]);

        return view('visa.requests.show', $this->shell($locale) + ['item' => $item])->render();
    }

    private function round(string $state, int $number): object
    {
        return (object) ['round_number' => $number, 'state' => $state, 'base_version' => 1, 'return_reason' => 'سبب', 'returned_at' => '2026-10-21 10:00:00',
            'resubmitted_at' => null, 'claimed_at' => null, 'claimed_by_me' => false, 'decided_at' => null, 'decision_reason' => null,
            'returned_name_ar' => 'رئيس', 'returned_name_en' => 'Head', 'claimed_name_ar' => null, 'claimed_name_en' => null, 'decided_name_ar' => null, 'decided_name_en' => null, 'fields' => []];
    }

    #[DataProvider('locales')]
    public function test_detail_summary_leads_with_id_status_and_the_employee_actions_before_the_record(string $locale): void
    {
        $html = $this->detail($locale);
        $this->assertStringNotContainsString(self::XSS, $html);
        $xpath = $this->xpath($html);
        $hero = '//section[contains(@class,"visa-request-hero")]';
        $this->assertSame(1, $xpath->query($hero.'//h2//bdi[@dir="ltr"][.="VIS-000001"]')->length);
        $this->assertSame(1, $xpath->query($hero.'//dd/span[.="'.__('visa_request_ui.statuses.submitted').'"]')->length);
        $this->assertSame(1, $xpath->query($hero.'//dd/span[.="'.__('visa_request_ui.preparation.preparing').'"]')->length);
        $this->assertSame(1, $xpath->query($hero.'//a[@href="'.route('staff.visa-requests.change', ['publicId' => 'VIS-000001', 'lang' => $locale]).'"]')->length);
        $this->assertSame(1, $xpath->query($hero.'//a[@href="'.route('staff.visa-requests.index', ['lang' => $locale]).'"]')->length);
        // No correction is offered or stage claimed without a recorded open round.
        $this->assertStringNotContainsString('/correction', $html);
        $this->assertSame(0, $xpath->query($hero.'//dt[.="'.__('visa_workspace.filter.stage').'"]')->length);
        // The summary comes first, then the record, travelers, files and history; the file rules stay one native toggle away.
        $positions = array_map(fn (string $id): int|false => strpos($html, 'id="'.$id.'"'), ['request-summary-title', 'request-details-title', 'request-travelers-title', 'request-attachments-title', 'request-timeline-title']);
        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
        $this->assertSame(1, $xpath->query('//details[contains(@class,"visa-request-help")][not(@open)]/p[.="'.__('visa_request_ui.pending_help').'"]')->length);
        $this->assertSame(0, $xpath->query('//*[@role="dialog"] | //*[contains(@class,"modal")]')->length, 'Full page, no popup.');
    }

    #[DataProvider('locales')]
    public function test_detail_shows_the_refund_pair_beside_the_original_amounts_only_for_a_refundable_rejection(string $locale): void
    {
        $dd = fn (string $html, string $label): array => array_map(fn (\DOMNode $node): string => trim($node->textContent),
            iterator_to_array($this->xpath($html)->query('//dl[contains(@class,"visa-request-facts")]/div[dt[.="'.$label.'"]]/dd')));
        $refund = $this->detail($locale, ['status' => 'rejected', 'refund_to_customer' => '12.500', 'refund_from_supplier' => '10.000']);
        $this->assertSame(['10.000 USD'], $dd($refund, __('visa_request_ui.fields.sale_amount')));
        $this->assertSame(['4.000 USD'], $dd($refund, __('visa_request_ui.fields.cost_amount')));
        $this->assertSame(['12.500 USD'], $dd($refund, __('visa_request_ui.fields.refund_to_customer')));
        $this->assertSame(['10.000 USD'], $dd($refund, __('visa_request_ui.fields.refund_from_supplier')));
        $this->assertSame(['-2.500 USD'], $dd($refund, __('visa_request_ui.refund_result')));

        // A rejection approved before the pair existed is shown as not recorded, never as zero.
        $legacy = $this->detail($locale, ['status' => 'rejected']);
        $this->assertSame([__('visa_request_ui.refund_unknown')], $dd($legacy, __('visa_request_ui.refund_title')));
        $this->assertSame([], $dd($legacy, __('visa_request_ui.fields.refund_to_customer')));
        foreach (['submitted', 'issued', 'rejected_non_refundable'] as $status) {
            $other = $this->detail($locale, ['status' => $status]);
            $this->assertSame([], $dd($other, __('visa_request_ui.refund_title')));
            $this->assertSame([], $dd($other, __('visa_request_ui.refund_result')));
        }
    }

    #[DataProvider('locales')]
    public function test_detail_shows_the_recorded_open_round_and_keeps_the_correction_link_only_when_returned(string $locale): void
    {
        $returned = $this->xpath($this->detail($locale, ['rounds' => [$this->round('accepted', 1), $this->round('awaiting_employee', 2)], 'correction_round' => 2]));
        $hero = '//section[contains(@class,"visa-request-hero")]';
        $this->assertSame(1, $returned->query($hero.'//dd/span[.="'.__('visa_review_ui.stages.awaiting_employee', ['round' => 2]).'"]')->length);
        $this->assertSame(1, $returned->query($hero.'//a[contains(@class,"btn-primary")][@href="'.route('staff.visa-requests.correction', ['publicId' => 'VIS-000001', 'lang' => $locale]).'"]')->length);
        $this->assertSame(1, $returned->query('//section[@aria-labelledby="entry-history-title"]')->length, 'The round history stays on the page.');

        $waiting = $this->detail($locale, ['rounds' => [$this->round('awaiting_head', 1)], 'correction_round' => null]);
        $this->assertSame(1, $this->xpath($waiting)->query($hero.'//dd/span[.="'.__('visa_review_ui.stages.awaiting_head', ['round' => 1]).'"]')->length);
        $this->assertStringNotContainsString('/correction', $waiting, 'Waiting for the head is not a correction.');

        $closed = $this->xpath($this->detail($locale, ['rounds' => [$this->round('rejected', 1)], 'correction_round' => null]));
        $this->assertSame(0, $closed->query($hero.'//dt[.="'.__('visa_workspace.filter.stage').'"]')->length, 'A closed round claims no stage.');
    }
}
