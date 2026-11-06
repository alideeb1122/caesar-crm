<?php

namespace Tests\Feature;

use App\Http\Controllers\OwnerController;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/** OWN-VUEXY-LIVE P2-VIEW without a database: the Owner overview composition reads only the summary and keeps its exact details folded once. */
class OwnerInteractiveOverviewTest extends TestCase
{
    private function render(array $dashboard, string $locale = 'en'): string
    {
        app()->setLocale($locale);
        $owner = (object) ['display_name_ar' => 'نور', 'display_name_en' => 'Nour', 'account_code' => 'OWN-TEST'];

        return view('owner.home', OwnerController::presentation($locale, $owner, 'overview') + [
            'languageUrl' => route('owner.home', ['lang' => $locale === 'ar' ? 'en' : 'ar']), 'errors' => new ViewErrorBag,
            'dashboard' => $dashboard + ['filters' => [], 'invalid' => [], 'reference' => null, 'summary' => null],
        ])->render();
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
