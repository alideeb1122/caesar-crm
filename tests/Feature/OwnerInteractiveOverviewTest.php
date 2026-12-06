<?php

namespace Tests\Feature;

use App\Dashboards\OwnerOverviewPanels;
use App\Http\Controllers\OwnerController;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/** OWN-VUEXY-LIVE P2-VIEW without a database: the Owner overview composition reads only the summary and keeps its exact details folded once. */
class OwnerInteractiveOverviewTest extends TestCase
{
    private function render(array $dashboard, string $locale = 'en', ?array $panels = null): string
    {
        app()->setLocale($locale);
        $owner = (object) ['display_name_ar' => 'نور', 'display_name_en' => 'Nour', 'account_code' => 'OWN-TEST'];

        return view('owner.home', OwnerController::presentation($locale, $owner, 'overview') + [
            'languageUrl' => route('owner.home', ['lang' => $locale === 'ar' ? 'en' : 'ar']), 'errors' => new ViewErrorBag,
            'dashboard' => $dashboard + ['filters' => [], 'invalid' => [], 'reference' => null, 'summary' => null],
        ] + ($panels === null ? [] : ['panels' => $panels]))->render();
    }

    /** OwnerOverviewPanels' shape: a frozen Finance headline, HR's newest sent summary and the waiting complaint count. */
    private function panels(array $overrides = []): array
    {
        return array_replace([
            'finance' => ['date' => '2026-12-05', 'today' => '2026-12-05', 'previous_date' => '2026-12-04', 'previous_state' => 'values', 'state' => 'values', 'reason' => null,
                'version' => 3, 'saved_at' => '2026-12-05 15:10:00.000000', 'saved_by_ar' => 'سارة', 'saved_by_en' => 'Sara', 'saved' => true, 'values' => [],
                'metrics' => [
                    'cash' => ['USD' => ['state' => 'ok', 'value' => '1500.25', 'previous' => '1400.00', 'difference' => '+100.25']],
                    'bank' => ['LOCAL' => ['state' => 'ok', 'value' => '2750000.00', 'previous' => '2750000.00', 'difference' => '0.00']],
                    'profit' => ['USD' => ['state' => 'ok', 'value' => '-640.75', 'previous' => null, 'difference' => null]],
                ]],
            'summary' => (object) ['id' => 9, 'work_date' => '2026-12-05', 'captured_at' => '2026-12-05 14:00:00.000000', 'on_duty_count' => 4, 'people_count' => 6,
                'state' => 'delivered', 'delivery_error' => null, 'requester_ar' => 'موارد', 'requester_en' => 'HR person'],
            'complaints' => 3,
        ], $overrides);
    }

    private function figure(DOMXPath $xpath, string $key): ?\DOMElement
    {
        return $xpath->query('//a[@data-owner-panel-figure="'.$key.'"]')->item(0);
    }

    public function test_company_activity_stays_on_top_then_finance_department_cards_quick_access_and_the_charts(): void
    {
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => ['period' => 'week']], 'ar', $this->panels());

        $this->assertSeeInOrderHtml($html, ['data-owner-overview', 'owner-overview-filters', 'owner-stats-card', 'data-owner-stat="visa"', 'data-owner-finance-panel="ready"',
            'data-finance-daily-headline="values"', 'data-owner-panel="visa"', 'data-owner-panel="reservations"', 'data-owner-panel="hr"', 'data-owner-quick-access',
            'owner-analytics-row', 'data-owner-activity', 'owner-secondary-row', 'data-owner-details']);
        // The promotional card is retired; the period it carried now heads the company activity card.
        foreach (['owner-welcome-card', 'dashboard-welcome.png', 'owner-home-shortcuts'] as $retired) {
            $this->assertStringNotContainsString($retired, $html);
        }
        $this->assertMatchesRegularExpression('#owner-stats-card">.*?<h2>'.preg_quote(trans('owner_overview.stats_title', [], 'ar'), '#').'</h2><p data-dashboard-period="custom">#s', $html);
        // The same four company figures, unchanged, before anything else.
        $this->assertSame(4, substr_count($html, 'data-owner-count='));
        $this->assertSame(1, substr_count($html, 'data-owner-overview '));
    }

    public function test_finance_headline_reuses_the_frozen_figures_read_only_with_the_same_currency_difference(): void
    {
        $xpath = $this->xpath($this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []], 'en', $this->panels()));
        $section = $xpath->query('//section[@data-owner-finance-panel]')->item(0);
        $panel = $section->ownerDocument->saveHTML($section);

        $this->assertStringContainsString('data-finance-daily-figure="cash.USD"', $panel);
        $this->assertStringContainsString('<bdi dir="ltr">1,500.25</bdi>', $panel);
        $this->assertStringContainsString('data-finance-daily-difference>+100.25</bdi>', $panel);
        $this->assertStringContainsString('data-finance-daily-difference>0.00</bdi>', $panel);
        $this->assertStringContainsString(e(__('finance_daily.previous_blank', ['date' => '2026-12-04'])), $panel);
        $this->assertStringContainsString(e(__('finance_daily.headline_date', ['date' => '2026-12-05'])), $panel);
        $this->assertStringContainsString('2026-12-05 18:10', $panel, 'The last save in Damascus time.');
        // Read-only: no form, no Finance staff route, only the Owner's own Finance page.
        $this->assertStringNotContainsString('<form', $panel);
        $this->assertStringNotContainsString('/staff/', $panel);
        $this->assertSame([route('owner.finance-reports.index', ['lang' => 'en'])], $this->hrefsIn($panel));
    }

    public function test_department_cards_tell_zero_none_and_unavailable_apart(): void
    {
        $summary = $this->summary();
        $summary['tickets']['current']['ordinary']['tickets'] = 0;
        $html = $this->render(['state' => 'ready', 'summary' => $summary, 'filters' => []], 'en', $this->panels(['summary' => null, 'complaints' => 0]));
        $xpath = $this->xpath($html);

        foreach (['visa.new' => '2', 'visa.awaiting_head' => '1', 'visa.change_request' => '0', 'reservations.tickets' => '0', 'reservations.ground' => '0', 'hr.on_duty' => '6', 'hr.complaints' => '0'] as $key => $value) {
            $this->assertSame('count', $this->figure($xpath, $key)?->getAttribute('data-owner-panel-state'), $key);
            $this->assertSame($value, $xpath->query('.//strong/bdi', $this->figure($xpath, $key))->item(0)?->textContent, $key);
        }
        $this->assertSame('text', $this->figure($xpath, 'hr.summary')->getAttribute('data-owner-panel-state'));
        $this->assertStringContainsString(__('owner_overview.cards.summary_none'), $this->figure($xpath, 'hr.summary')->textContent);

        $sent = $this->xpath($this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []], 'en', $this->panels()));
        $this->assertStringContainsString(__('owner_overview.cards.summary_at', ['date' => '2026-12-05', 'time' => '2026-12-05 17:00']).' · '.__('hr_workspace.summary.states.delivered'),
            $this->figure($sent, 'hr.summary')->textContent);
        $this->assertSame('3', $sent->query('.//strong/bdi', $this->figure($sent, 'hr.complaints'))->item(0)?->textContent);

        // Unreadable sources say so and never show a zero.
        $summary = $this->summary();
        $summary['visa'] = null;
        $summary['attendance'] = ['status' => 'not_connected'];
        $unavailable = OwnerOverviewPanels::UNAVAILABLE;
        $html = $this->render(['state' => 'ready', 'summary' => $summary, 'filters' => []], 'en', $this->panels(['finance' => $unavailable, 'summary' => $unavailable, 'complaints' => $unavailable]));
        $xpath = $this->xpath($html);
        foreach (['visa.new', 'visa.awaiting_head', 'visa.change_request', 'hr.on_duty', 'hr.summary', 'hr.complaints'] as $key) {
            $this->assertSame('unavailable', $this->figure($xpath, $key)?->getAttribute('data-owner-panel-state'), $key);
            $this->assertSame(0, $xpath->query('.//strong', $this->figure($xpath, $key))->length, $key);
            $this->assertStringContainsString(__('ui_reference.unavailable'), $this->figure($xpath, $key)->textContent, $key);
        }
        $this->assertSame('count', $this->figure($xpath, 'reservations.tickets')->getAttribute('data-owner-panel-state'), 'Each card keeps the sources that did read.');
        $this->assertStringContainsString('data-owner-finance-panel="unavailable"', $html);
        $this->assertStringContainsString(e(__('finance_daily.report_states.read_failed')), $html);
        $this->assertStringNotContainsString('data-finance-daily-figure', $html);

        $none = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []], 'en', $this->panels(['finance' => ['date' => null, 'today' => '2026-12-06']]));
        $this->assertStringContainsString('data-finance-daily-headline="none"', $none);
        $this->assertStringContainsString(e(__('finance_daily.headline_none')), $none);
    }

    public function test_every_panel_and_quick_access_link_opens_an_existing_owner_read_page(): void
    {
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []], 'ar', $this->panels());
        $xpath = $this->xpath($html);
        $links = $xpath->query('//*[@data-owner-finance-panel]//a | //*[@data-owner-panel]//a | //*[@data-owner-quick-access]//a');
        $this->assertGreaterThan(10, $links->length);
        foreach (iterator_to_array($links) as $link) {
            $route = Route::getRoutes()->match(Request::create($link->getAttribute('href'), 'GET'));
            $this->assertStringStartsWith('owner.', $route->getName(), $link->getAttribute('href'));
            $this->assertSame(['GET', 'HEAD'], $route->methods());
            $this->assertStringContainsString('lang=ar', $link->getAttribute('href'));
        }
        $this->assertSame(0, $xpath->query('//*[@data-owner-panel]//form | //*[@data-owner-quick-access]//form | //*[@data-owner-finance-panel]//form')->length);
        $visa = route('owner.page', ['page' => 'visa', 'lang' => 'ar']);
        $this->assertSame($visa.'&stage=new', $this->figure($xpath, 'visa.new')->getAttribute('href'));
        $this->assertSame($visa.'&stage=awaiting_head', $this->figure($xpath, 'visa.awaiting_head')->getAttribute('href'));
        $this->assertSame(route('owner.reservation-tickets.index', ['lang' => 'ar']), $this->figure($xpath, 'reservations.tickets')->getAttribute('href'));
        $this->assertSame(route('owner.reservation-ground.index', ['lang' => 'ar']), $this->figure($xpath, 'reservations.ground')->getAttribute('href'));
        $this->assertSame(route('owner.attendance.index', ['lang' => 'ar']), $this->figure($xpath, 'hr.on_duty')->getAttribute('href'));
        $this->assertSame(route('owner.hr.summaries.index', ['lang' => 'ar']), $this->figure($xpath, 'hr.summary')->getAttribute('href'));
        $this->assertSame(route('owner.hr.complaints.index', ['lang' => 'ar', 'status' => 'submitted']), $this->figure($xpath, 'hr.complaints')->getAttribute('href'));
        // The quick access defaults, in the one list that defines them.
        $this->assertSame([route('owner.finance-reports.index', ['lang' => 'ar']), route('owner.hr.summaries.index', ['lang' => 'ar']),
            route('owner.hr.complaints.index', ['lang' => 'ar', 'status' => 'submitted'])],
            array_map(fn ($link) => $link->getAttribute('href'), iterator_to_array($xpath->query('//*[@data-owner-quick-access]//a'))));
        $this->assertSame(trans('owner_ui.shortcuts', [], 'ar'), trim($xpath->query('//*[@data-owner-quick-access]/h2')->item(0)->textContent));

        // A department-scoped summary drops the stage links, as the ring does: the visa list has no department filter.
        $summary = $this->summary();
        $summary['department'] = 'VISA';
        $scoped = $this->xpath($this->render(['state' => 'ready', 'summary' => $summary, 'filters' => ['department' => 'VISA']], 'ar', $this->panels()));
        foreach (['visa.new', 'visa.awaiting_head', 'visa.change_request'] as $key) {
            $this->assertSame($visa, $this->figure($scoped, $key)->getAttribute('href'), $key);
        }
    }

    public function test_complaint_panel_carries_a_count_only(): void
    {
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []], 'ar', $this->panels(['complaints' => 2]));
        $card = $this->between($html, 'data-owner-panel="hr"', '</article>');
        $this->assertStringNotContainsString('CMP-', $card);
        $this->assertStringNotContainsString(e(trans('complaints.identities.anonymous', [], 'ar')), $card);
        $this->assertMatchesRegularExpression('#data-owner-panel-figure="hr.complaints" data-owner-panel-state="count">\s*<span>'.preg_quote(trans('owner_overview.cards.new_complaints', [], 'ar'), '#').'</span>\s*<strong><bdi dir="ltr">2</bdi></strong>#', $card);
    }

    public function test_panels_stay_when_the_summary_is_invalid_or_unavailable(): void
    {
        foreach ([['state' => 'invalid', 'invalid' => ['period'], 'filters' => ['period' => 'year']], ['state' => 'unavailable', 'reference' => 'a1b2c3d4e5f6']] as $dashboard) {
            $html = $this->render($dashboard, 'en', $this->panels());
            $xpath = $this->xpath($html);
            // Still the original summary state above, without the interactive composition or its scripts.
            $this->assertStringNotContainsString('data-owner-overview ', $html);
            $this->assertStringNotContainsString('owner-overview.js', $html);
            $this->assertStringNotContainsString('apexcharts', $html);
            $this->assertSeeInOrderHtml($html, ['data-executive-dashboard="'.$dashboard['state'].'"', 'data-owner-finance-panel="ready"', 'data-owner-panel="visa"', 'data-owner-quick-access']);
            foreach (['visa.new', 'reservations.tickets', 'hr.on_duty'] as $key) {
                $this->assertSame('unavailable', $this->figure($xpath, $key)->getAttribute('data-owner-panel-state'), $key);
            }
            $this->assertSame('count', $this->figure($xpath, 'hr.complaints')->getAttribute('data-owner-panel-state'));
            $this->assertSame('text', $this->figure($xpath, 'hr.summary')->getAttribute('data-owner-panel-state'));
            $this->assertStringNotContainsString('data-dashboard-count=', $html);
        }
    }

    private function assertSeeInOrderHtml(string $html, array $markers): void
    {
        $offset = 0;
        foreach ($markers as $marker) {
            $position = strpos($html, $marker, $offset);
            $this->assertNotFalse($position, $marker);
            $offset = $position + strlen($marker);
        }
    }

    /** @return list<string> */
    private function hrefsIn(string $fragment): array
    {
        preg_match_all('/href="([^"]+)"/', $fragment, $matches);

        return array_map('html_entity_decode', $matches[1]);
    }

    private function summary(): array
    {
        $period = fn (string $from, string $to): array => ['from' => $from, 'to' => $to, 'days' => 2, 'from_utc' => '', 'until_utc' => ''];
        $money = ['count' => 2, 'sale' => '999999999999999.999', 'cost' => '0.001', 'result' => '999999999999999.998'];
        $operations = fn (array $refund): array => ['issued' => ['tickets' => 2, 'money' => []], 'change' => ['tickets' => 0, 'money' => []], 'split' => ['tickets' => 0, 'money' => []],
            'full_refund' => ['tickets' => 1, 'money' => $refund], 'partial_refund' => ['tickets' => 0, 'money' => []]];
        $finance = array_fill_keys(['queued', 'processing', 'retry_wait', 'partial', 'failed_attention', 'unknown', 'attention'], 0);
        $totals = ['people' => 2, 'sessions' => 3, 'open_sessions' => 0, 'completed_sessions' => 2, 'pending_review_sessions' => 1, 'voided_sessions' => 0,
            'regular_seconds' => 30659, 'overtime_seconds' => 3599, 'adjusted_sessions' => 1, 'auto_closed_sessions' => 1];
        $days = fn (string $first, string $second, int $a, int $b): array => [['date' => $first, 'count' => $a], ['date' => $second, 'count' => $b]];

        return ['reader' => 'owner', 'department' => null, 'semantics' => 'operational_current', 'generated_at_utc' => '',
            'period' => ['key' => 'custom', 'timezone' => 'Asia/Damascus', 'basis' => 'created_at', 'current' => $period('2026-11-05', '2026-11-06'),
                'comparison' => $period('2026-11-03', '2026-11-04')],
            'visa' => ['current' => ['requests' => 1234, 'money' => []], 'comparison' => ['requests' => 1, 'money' => []],
                'queue' => ['new' => 2, 'awaiting_employee' => 0, 'awaiting_head' => 1, 'change_request' => 0]],
            'tickets' => ['current' => ['ordinary' => ['tickets' => 7, 'money' => ['IQD' => ['count' => 1, 'sale' => '1500.000', 'cost' => '1000.000', 'result' => '500.000'], 'USD' => $money]],
                'operations' => $operations(['USD' => ['count' => 1, 'to_customer' => '70.000', 'from_supplier' => '20.500', 'result' => '-49.500']])],
                'comparison' => ['ordinary' => ['tickets' => 0, 'money' => []], 'operations' => $operations([])]],
            'ground' => ['current' => ['orders' => 0, 'money' => []], 'comparison' => ['orders' => 5, 'money' => []]],
            'finance' => ['semantics' => 'current_state', 'attention_basis' => 'stored_delivery_status_only',
                'held' => ['status' => 'connected', 'basis' => 'attachment_metadata_only', 'count' => 3, 'waiting' => 1, 'usable' => 0],
                'visa' => $finance, 'tickets' => ['attention' => 4] + $finance, 'ground' => $finance],
            'attendance' => ['status' => 'connected', 'basis' => 'effective_work_date', 'current' => $totals, 'comparison' => array_map(fn (): int => 0, $totals),
                'now' => ['open_sessions' => 6, 'pending_review_sessions' => 1], 'not_recorded_days' => null],
            'charts' => ['basis' => 'created_at', 'timezone' => 'Asia/Damascus', 'series' => [
                'visa' => ['current' => $days('2026-11-05', '2026-11-06', 3, 0), 'comparison' => $days('2026-11-03', '2026-11-04', 0, 1)],
                'tickets' => ['current' => $days('2026-11-05', '2026-11-06', 7, 0), 'comparison' => $days('2026-11-03', '2026-11-04', 0, 0)],
                'ground' => ['current' => $days('2026-11-05', '2026-11-06', 0, 0), 'comparison' => $days('2026-11-03', '2026-11-04', 5, 0)]]]];
    }

    private function island(string $html, string $marker): mixed
    {
        $this->assertSame(1, preg_match('#<script type="application/json" '.$marker.'>(.*?)</script>#s', $html, $match), $marker);

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($document);
    }

    public function test_ready_summary_reads_in_the_overview_with_actual_counts_and_the_root_script_contract(): void
    {
        $summary = $this->summary();
        $html = $this->render(['state' => 'ready', 'summary' => $summary, 'filters' => ['period' => 'custom', 'from' => '2026-11-05', 'to' => '2026-11-06']]);

        $this->assertMatchesRegularExpression('/<div class="owner-overview" data-owner-overview data-owner-current="Current period" data-owner-comparison="Comparison period"\s+data-owner-chart-unavailable="'
            .preg_quote(e(__('executive_dashboard.chart_unavailable')), '/').'" data-owner-total-label="Waiting">/', $html);
        $this->assertSame($summary['charts'], $this->island($html, 'data-owner-series'));
        $this->assertMatchesRegularExpression('#<select data-owner-module>\s*<option value="visa">Visa requests</option>\s*<option value="tickets">Ordinary tickets</option>\s*<option value="ground">Ground orders</option>#', $html);
        $this->assertStringContainsString('data-owner-activity', $html);
        $this->assertMatchesRegularExpression('/data-owner-chart-status\s+hidden/', $html);
        // Each statistic is that service's own count; attendance is open sessions now with no denominator or percentage.
        foreach (['visa' => 1234, 'tickets' => 7, 'ground' => 0, 'attendance' => 6] as $module => $value) {
            $this->assertMatchesRegularExpression('#data-owner-stat="'.$module.'">.*?<bdi dir="ltr" class="owner-count" data-owner-count="'.$value.'" data-owner-final="'.$value.'" aria-label="'.$value
                .'"><span class="owner-count-final">'.$value.'</span><span class="owner-count-visual" data-owner-count-visual aria-hidden="true">'.$value.'</span></bdi>#s', $html);
        }
        $this->assertSame(4, substr_count($html, 'data-owner-count='));
        $this->assertSame(route('owner.attendance.index', ['lang' => 'en']), $this->xpath($html)->query('//a[@data-owner-stat="attendance"]')->item(0)?->getAttribute('href'));
        $overview = strip_tags($this->between($html, 'data-owner-overview', 'data-owner-details'));
        $this->assertStringNotContainsString('%', $overview);
        $this->assertStringNotContainsString(' / ', $overview);
        $this->assertStringContainsString('data-dashboard-period="custom"', $html);
    }

    public function test_queue_ring_hours_money_and_attention_keep_one_unit_each(): void
    {
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => ['period' => 'week']]);

        $this->assertSame([['label' => __('visa_workspace.stage_options.new'), 'value' => 2], ['label' => __('visa_workspace.stage_options.awaiting_employee'), 'value' => 0],
            ['label' => __('visa_workspace.stage_options.awaiting_head'), 'value' => 1], ['label' => __('visa_workspace.stage_options.change_request'), 'value' => 0]], $this->island($html, 'data-owner-queue'));
        $this->assertStringContainsString('data-owner-donut', $html);
        // Every-department stage links exist only because the summary is not filtered by department.
        $this->assertSame(route('owner.page', ['page' => 'visa', 'lang' => 'en']).'&stage=awaiting_head', $this->xpath($html)->query('//a[@data-owner-stage="awaiting_head"]')->item(0)?->getAttribute('href'));
        $this->assertStringContainsString('data-owner-hours data-regular-seconds="30659" data-overtime-seconds="3599" data-owner-hours-label="'.e(__('owner_overview.hours_label')).'"', $html);
        $this->assertStringContainsString('data-seconds="30659">8:30</bdi>', $html);
        // One currency, exact strings, never added to IQD; the refund result stays out of the money card.
        $card = $this->between($html, 'data-owner-money="tickets"', '</article>');
        $this->assertStringContainsString('data-owner-money-result="USD">999999999999999.998</bdi>', $card);
        $this->assertStringContainsString('500.000 IQD', $card);
        $this->assertStringNotContainsString('-49.500', $card);
        $this->assertStringContainsString(__('owner_overview.money_help', ['currency' => 'USD']), $card);
        $attention = $this->between($html, 'owner-attention-card', '</article>');
        $this->assertMatchesRegularExpression('#data-owner-attention="finance.tickets">.*?<bdi dir="ltr" class="owner-attention-value is-open">4</bdi>#s', $attention);
        $this->assertMatchesRegularExpression('#data-owner-attention="finance.held">.*?>3</bdi>#s', $attention);
        $this->assertMatchesRegularExpression('#data-owner-attention="attendance.review">.*?>1</bdi>#s', $attention);
        $this->assertStringContainsString(__('owner_overview.attention_count', ['count' => 3]), $attention);
    }

    public function test_the_original_exact_figures_stay_folded_once_without_repeating_the_old_composition(): void
    {
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => ['period' => 'week']]);

        $this->assertMatchesRegularExpression('/<details class="card owner-overview-details" id="owner-overview-details" data-owner-details>/', $html);
        $this->assertStringContainsString('data-executive-details-only', $html);
        foreach (['visa.current">1234', 'visa.queue.awaiting_head">1', 'tickets.current.ordinary">7', 'ground.comparison">5', 'finance.tickets.attention">4', 'finance.held.count">3',
            'attendance.now.open_sessions">6', 'attendance.now.pending_review_sessions">1'] as $marker) {
            $this->assertSame(1, substr_count($html, 'data-dashboard-count="'.$marker.'</bdi>'), $marker);
        }
        $this->assertStringContainsString('data-dashboard-count="attendance.current.regular_seconds" data-seconds="30659">8:30</bdi>', $html);
        $this->assertStringContainsString('<bdi dir="ltr" data-money="result">-49.500</bdi>', $html);
        $this->assertStringContainsString(__('executive_dashboard.unavailable_not_zero'), $html);
        foreach (['data-dashboard-kpi', 'data-executive-charts', 'js/executive-dashboard.js', 'id="dashboard-period"', 'executive-dashboard-filters'] as $old) {
            $this->assertStringNotContainsString($old, $html, $old);
        }
        $this->assertSame(1, substr_count($html, 'ui/vuexy/charts/apexcharts.js'));
        $this->assertSame(1, substr_count($html, 'name="period"'));
        $this->assertSame(1, substr_count($html, 'js/owner-overview.js'));
        $this->assertDoesNotMatchRegularExpression('/<details[^>]*data-owner-details[^>]*\sopen/', $html);
    }

    public function test_unknown_sources_read_as_unavailable_and_never_as_zero(): void
    {
        $summary = $this->summary();
        $summary['attendance'] = ['status' => 'not_connected'];
        $summary['visa'] = null;
        $summary['department'] = 'RES<b>';
        unset($summary['charts']);
        $html = $this->render(['state' => 'ready', 'summary' => $summary, 'filters' => ['period' => 'week', 'department' => 'RES<b>']], 'ar');

        $this->assertStringNotContainsString('data-owner-series', $html);
        $this->assertMatchesRegularExpression('/data-owner-chart-status\s*>/', $html);
        foreach (['visa', 'attendance'] as $module) {
            $this->assertStringContainsString('data-owner-unavailable="'.$module.'">'.trans('ui_reference.unavailable', [], 'ar'), $html);
            $this->assertSame(0, $this->xpath($html)->query('//*[@data-owner-stat="'.$module.'"]//*[@data-owner-count]')->length);
        }
        $this->assertSame(2, substr_count($html, 'data-owner-count='));
        $this->assertStringNotContainsString('data-owner-queue', $html);
        $this->assertStringNotContainsString('data-owner-hours ', $html);
        $this->assertStringNotContainsString('data-owner-attention="attendance.review"', $html);
        $this->assertStringContainsString('<bdi dir="ltr">RES&lt;b&gt;</bdi>', $html);
        $this->assertStringNotContainsString('RES<b>', $html);
    }

    public function test_department_scope_drops_stage_links_and_zero_hours_draw_no_ring(): void
    {
        $summary = $this->summary();
        $summary['department'] = 'VISA';
        $summary['attendance']['current']['regular_seconds'] = 0;
        $summary['attendance']['current']['overtime_seconds'] = 0;
        $html = $this->render(['state' => 'ready', 'summary' => $summary, 'filters' => ['period' => 'week', 'department' => 'VISA']]);

        $this->assertSame(0, $this->xpath($html)->query('//*[@data-owner-stage][@href]')->length);
        $this->assertSame(1, $this->xpath($html)->query('//div[@class="owner-legend-row"][@data-owner-stage="new"]')->length);
        $this->assertStringNotContainsString('data-owner-hours ', $html);
        $this->assertStringContainsString(__('owner_overview.hours_empty'), $html);
        $this->assertStringContainsString('data-seconds="0">0:00</bdi>', $html);
    }

    public function test_queue_labels_are_escaped_inside_the_json_island(): void
    {
        app()->setLocale('en');
        __('visa_workspace.title');
        app('translator')->addLines(['visa_workspace.stage_options.new' => '</script><img src=x>'], 'en');
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []]);

        $this->assertStringNotContainsString('</script><img', $html);
        $this->assertSame('</script><img src=x>', $this->island($html, 'data-owner-queue')[0]['label']);
    }

    public function test_invalid_and_unavailable_homes_keep_the_original_summary_without_the_overview(): void
    {
        $invalid = $this->render(['state' => 'invalid', 'invalid' => ['period'], 'filters' => ['period' => 'year']]);
        $unavailable = $this->render(['state' => 'unavailable', 'reference' => 'a1b2c3d4e5f6']);
        foreach ([$invalid, $unavailable] as $html) {
            $this->assertStringNotContainsString('data-owner-overview', $html);
            $this->assertStringNotContainsString('owner-overview.js', $html);
            $this->assertStringContainsString('owner-home-heading', $html);
            $this->assertStringContainsString('id="dashboard-period"', $html);
            $this->assertStringNotContainsString('data-executive-details-only', $html);
        }
        $this->assertStringContainsString('data-dashboard-invalid', $invalid);
        $this->assertStringContainsString('data-dashboard-unavailable', $unavailable);
    }

    private function between(string $html, string $start, string $end): string
    {
        $from = strpos($html, $start);
        $this->assertNotFalse($from, $start);

        return substr($html, $from, strpos($html, $end, $from) - $from);
    }
}
