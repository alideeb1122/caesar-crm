<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** OWN2-UI-HELD presentation without a database: distinct ready, empty, invalid and unavailable states, escaping and isolation. */
class ExecutiveDashboardViewTest extends TestCase
{
    private function render(array $dashboard, string $reader = 'owner', string $locale = 'en'): string
    {
        app()->setLocale($locale);

        return view('dashboards._executive', ['dashboard' => $dashboard + ['filters' => [], 'invalid' => [], 'reference' => null, 'summary' => null],
            'locale' => $locale, 'reader' => $reader, 'action' => 'https://crm.test/owner', 'links' => ['finance' => 'https://crm.test/owner/finance-delivery']])->render();
    }

    private function summary(): array
    {
        $period = fn (string $from, string $to, int $days): array => ['from' => $from, 'to' => $to, 'days' => $days, 'from_utc' => '', 'until_utc' => ''];
        $money = ['count' => 2, 'sale' => '999999999999999.999', 'cost' => '0.001', 'result' => '999999999999999.998'];
        $tickets = ['ordinary' => ['tickets' => 2, 'money' => ['IQD' => $money]], 'operations' => [
            'issued' => ['tickets' => 2, 'money' => ['IQD' => $money]], 'change' => ['tickets' => 0, 'money' => []], 'split' => ['tickets' => 0, 'money' => []],
            'full_refund' => ['tickets' => 1, 'money' => ['USD' => ['count' => 1, 'to_customer' => '70.000', 'from_supplier' => '20.500', 'result' => '-49.500']]],
            'partial_refund' => ['tickets' => 0, 'money' => []]]];
        $empty = ['ordinary' => ['tickets' => 0, 'money' => []], 'operations' => array_map(fn () => ['tickets' => 0, 'money' => []], $tickets['operations'])];
        $finance = array_fill_keys(['queued', 'processing', 'retry_wait', 'partial', 'failed_attention', 'unknown', 'attention'], 0);

        return ['reader' => 'owner', 'department' => 'RES<b>', 'semantics' => 'operational_current', 'generated_at_utc' => '',
            'period' => ['key' => 'week', 'timezone' => 'Asia/Damascus', 'basis' => 'created_at', 'current' => $period('2026-09-25', '2026-10-01', 7),
                'comparison' => $period('2026-09-18', '2026-09-24', 7)],
            'visa' => null, 'tickets' => ['current' => $tickets, 'comparison' => $empty], 'ground' => ['current' => ['orders' => 0, 'money' => []], 'comparison' => ['orders' => 0, 'money' => []]],
            'finance' => ['semantics' => 'current_state', 'attention_basis' => 'stored_delivery_status_only',
                'held' => ['status' => 'connected', 'basis' => 'attachment_metadata_only', 'count' => 3, 'waiting' => 1, 'usable' => 0],
                'visa' => $finance, 'tickets' => ['queued' => 4] + $finance, 'ground' => $finance],
            'attendance' => ['status' => 'not_connected']];
    }

    public function test_ready_summary_isolates_money_codes_and_dates_and_never_shows_attendance_as_zero(): void
    {
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => ['period' => 'week', 'department' => '"><x>']]);

        $this->assertStringContainsString('data-executive-dashboard="ready"', $html);
        $this->assertStringContainsString('Last 7 days', $html);
        $this->assertStringContainsString('Compared with the previous 7 days', $html);
        $this->assertStringContainsString('<bdi dir="ltr">2026-09-18</bdi>', $html);
        $this->assertStringContainsString('<bdi dir="ltr" data-money="sale">999999999999999.999</bdi>', $html);
        $this->assertStringContainsString('<bdi dir="ltr" data-money="result">-49.500</bdi>', $html);
        $this->assertStringContainsString('<bdi dir="ltr">RES&lt;b&gt;</bdi>', $html);
        $this->assertStringNotContainsString('"><x>', $html);
        $this->assertStringContainsString('data-dashboard-count="finance.held.count">3</bdi>', $html);
        $this->assertStringContainsString('data-dashboard-attendance="not_connected">'.__('ui_reference.unavailable'), $html);
        $this->assertStringNotContainsString('no_registration', $html);
        $this->assertStringNotContainsString(__('executive_dashboard.attendance_missing.scope'), $html);
        $this->assertStringContainsString(__('executive_dashboard.empty'), $html);
        $this->assertStringContainsString('method="get"', $html);
        $this->assertStringContainsString('Month to date', $html);
    }

    public function test_connected_attendance_shows_recorded_facts_and_keeps_empty_days_unknown(): void
    {
        $totals = ['people' => 2, 'sessions' => 3, 'open_sessions' => 0, 'completed_sessions' => 2, 'pending_review_sessions' => 1, 'voided_sessions' => 0,
            'regular_seconds' => 30659, 'overtime_seconds' => 3599, 'adjusted_sessions' => 1, 'auto_closed_sessions' => 1];
        $summary = ['attendance' => ['status' => 'connected', 'basis' => 'effective_work_date', 'current' => $totals,
            'comparison' => array_map(fn (): int => 0, $totals), 'now' => ['open_sessions' => 1, 'pending_review_sessions' => 1], 'not_recorded_days' => null]] + $this->summary();
        $html = $this->render(['state' => 'ready', 'summary' => $summary, 'filters' => ['period' => 'week']], 'head', 'ar');

        $this->assertStringContainsString('data-dashboard-attendance="connected"', $html);
        // 8h 30m 59s and 59m 59s are rounded down for display; the exact seconds stay alongside.
        $this->assertMatchesRegularExpression('/data-dashboard-count="attendance\.current\.regular_seconds" data-seconds="30659">8:30<\/bdi>/', $html);
        $this->assertStringContainsString('data-seconds="3599">0:59</bdi>', $html);
        $this->assertStringContainsString('data-dashboard-count="attendance.now.pending_review_sessions">1</bdi>', $html);
        $this->assertStringContainsString('data-dashboard-count="attendance.comparison.people">0</bdi>', $html);
        $this->assertStringContainsString(trans('executive_dashboard.attendance_unknown', [], 'ar'), $html);
        $this->assertStringNotContainsString('data-dashboard-attendance="not_connected"', $html);
        // A summary from before the proven missing-registration contract keeps both figures unknown, never zero.
        foreach (['current', 'comparison'] as $period) {
            foreach (['known_not_recorded_days', 'proven_person_days'] as $key) {
                $this->assertStringContainsString('data-dashboard-unknown="attendance.'.$period.'.no_registration.'.$key.'">'.trans('executive_dashboard.attendance_missing.unknown', [], 'ar').'</span>', $html);
            }
        }
        $this->assertStringNotContainsString('.no_registration.known_not_recorded_days">0', $html);
    }

    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }

    #[DataProvider('locales')]
    public function test_proven_missing_registrations_show_person_days_and_keep_an_empty_cohort_unknown(string $locale): void
    {
        $totals = ['people' => 1, 'sessions' => 1, 'open_sessions' => 0, 'completed_sessions' => 1, 'pending_review_sessions' => 0, 'voided_sessions' => 0,
            'regular_seconds' => 28800, 'overtime_seconds' => 0, 'adjusted_sessions' => 0, 'auto_closed_sessions' => 0];
        $attendance = fn (array $current, array $comparison): array => ['attendance' => ['status' => 'connected', 'basis' => 'effective_work_date',
            'current' => $totals, 'comparison' => $totals, 'now' => ['open_sessions' => 0, 'pending_review_sessions' => 0], 'not_recorded_days' => null,
            'no_registration' => ['scope' => 'proven_subset', 'basis' => 'closed_whole_day_proof', 'current' => $current, 'comparison' => $comparison]]] + $this->summary();
        $count = fn (string $period, string $key, int $value): string => 'data-dashboard-count="attendance.'.$period.'.no_registration.'.$key.'">'.$value.'</bdi>';
        $unknown = fn (string $period, string $key): string => 'data-dashboard-unknown="attendance.'.$period.'.no_registration.'.$key.'">'
            .trans('executive_dashboard.attendance_missing.unknown', [], $locale).'</span>';

        $html = $this->render(['state' => 'ready', 'summary' => $attendance(['proven_person_days' => 12, 'known_not_recorded_days' => 3],
            ['proven_person_days' => 0, 'known_not_recorded_days' => null]), 'filters' => ['period' => 'week']], 'owner', $locale);
        $this->assertMatchesRegularExpression('#<li><span>'.preg_quote(trans('executive_dashboard.attendance_missing.known_not_recorded_days', [], $locale), '#')
            .'</span><bdi dir="ltr" class="executive-dashboard-number" '.preg_quote($count('current', 'known_not_recorded_days', 3), '#').'</li>#', $html);
        $this->assertStringContainsString($count('current', 'proven_person_days', 12), $html);
        // Nobody proven required: the coverage is a real zero, the missing days stay unknown.
        $this->assertStringContainsString($count('comparison', 'proven_person_days', 0), $html);
        $this->assertStringContainsString($unknown('comparison', 'known_not_recorded_days'), $html);
        $this->assertStringContainsString(trans('executive_dashboard.attendance_missing.scope', [], $locale), $html);
        $this->assertStringContainsString(trans('executive_dashboard.attendance_unknown', [], $locale), $html);
        // The recorded facts are unchanged beside the new rows.
        $this->assertStringContainsString('data-dashboard-count="attendance.current.regular_seconds" data-seconds="28800">8:00</bdi>', $html);
        $this->assertStringContainsString('data-dashboard-count="attendance.now.open_sessions">0</bdi>', $html);

        // A known cohort that all recorded is a real zero, independent of the other period.
        $html = $this->render(['state' => 'ready', 'summary' => $attendance(['proven_person_days' => 0, 'known_not_recorded_days' => null],
            ['proven_person_days' => 4, 'known_not_recorded_days' => 0]), 'filters' => ['period' => 'week']], 'head', $locale);
        $this->assertStringContainsString($count('comparison', 'known_not_recorded_days', 0), $html);
        $this->assertStringContainsString($count('comparison', 'proven_person_days', 4), $html);
        $this->assertStringContainsString($unknown('current', 'known_not_recorded_days'), $html);
        $this->assertStringNotContainsString($count('current', 'known_not_recorded_days', 0), $html);
    }

    private function chartPayload(string $html): array
    {
        $this->assertSame(1, preg_match('#<script type="application/json" data-executive-charts-data>(.*?)</script>#s', $html, $match));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_ready_charts_carry_only_visible_module_counts_and_no_money_or_department_text(): void
    {
        $summary = $this->summary();
        $summary['ground']['comparison']['orders'] = 5;
        $html = $this->render(['state' => 'ready', 'summary' => $summary, 'filters' => ['period' => 'week']]);

        $this->assertStringContainsString('ui/vuexy/charts/apexcharts.js?v=', $html);
        $this->assertStringContainsString('ui/vuexy/charts/apex-charts.css?v=', $html);
        $this->assertLessThan(strpos($html, 'js/executive-dashboard.js'), strpos($html, 'ui/vuexy/charts/apexcharts.js'));
        $this->assertMatchesRegularExpression('/<section class="executive-dashboard-charts[^"]*"[^>]*data-executive-charts hidden/', $html);
        $this->assertSame([
            'labels' => ['current' => 'Current period', 'comparison' => 'Comparison period'],
            // Visa is not visible to this reader, so it has no bar; refunds and money are never charted.
            'operations' => [['label' => 'Ordinary tickets', 'current' => 2, 'comparison' => 0], ['label' => 'Ground orders', 'current' => 0, 'comparison' => 5]],
            'attendance' => null,
        ], $this->chartPayload($html));
        $this->assertStringNotContainsString('RES<b>', $html);
        $this->assertMatchesRegularExpression('/data-executive-chart="attendance">\s*<figcaption[^>]*>Approved attendance hours<\/figcaption>\s*<p class="small mb-0" data-chart-status>'.preg_quote(__('ui_reference.unavailable'), '/').'/', $html);
        $this->assertStringNotContainsString('data-dashboard-count="visa.', $html);
    }

    public function test_connected_attendance_chart_uses_the_exact_approved_seconds_in_arabic(): void
    {
        $totals = ['people' => 2, 'sessions' => 3, 'open_sessions' => 0, 'completed_sessions' => 2, 'pending_review_sessions' => 1, 'voided_sessions' => 0,
            'regular_seconds' => 30659, 'overtime_seconds' => 3599, 'adjusted_sessions' => 1, 'auto_closed_sessions' => 1];
        $summary = ['attendance' => ['status' => 'connected', 'basis' => 'effective_work_date', 'current' => $totals,
            'comparison' => ['regular_seconds' => 0, 'overtime_seconds' => 7200] + $totals, 'now' => ['open_sessions' => 0, 'pending_review_sessions' => 0], 'not_recorded_days' => null]] + $this->summary();
        $payload = $this->chartPayload($this->render(['state' => 'ready', 'summary' => $summary, 'filters' => []], 'head', 'ar'));

        $this->assertSame([
            ['label' => trans('executive_dashboard.chart_categories.regular', [], 'ar'), 'current' => 30659, 'comparison' => 0],
            ['label' => trans('executive_dashboard.chart_categories.overtime', [], 'ar'), 'current' => 3599, 'comparison' => 7200],
        ], $payload['attendance']);
        $this->assertSame(trans('executive_dashboard.current', [], 'ar'), $payload['labels']['current']);
    }

    public function test_chart_labels_are_escaped_inside_the_json_island(): void
    {
        app()->setLocale('en');
        __('executive_dashboard.title'); // load the group first so only this one line is replaced
        app('translator')->addLines(['executive_dashboard.chart_categories.ground' => '</script><img src=x>'], 'en');
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []]);

        $this->assertStringNotContainsString('</script><img', $html);
        $this->assertSame('</script><img src=x>', $this->chartPayload($html)['operations'][1]['label']);
    }

    public function test_visa_reader_gets_its_queue_ring_and_full_figures_stay_folded(): void
    {
        $summary = $this->summary();
        $summary['visa'] = ['current' => ['requests' => 3, 'money' => []], 'comparison' => ['requests' => 1, 'money' => []],
            'queue' => ['new' => 2, 'awaiting_employee' => 0, 'awaiting_head' => 1, 'change_request' => 0]];
        $html = $this->render(['state' => 'ready', 'summary' => $summary, 'filters' => ['period' => 'week']]);

        $this->assertSame([
            ['label' => __('visa_workspace.stage_options.new'), 'value' => 2], ['label' => __('visa_workspace.stage_options.awaiting_employee'), 'value' => 0],
            ['label' => __('visa_workspace.stage_options.awaiting_head'), 'value' => 1], ['label' => __('visa_workspace.stage_options.change_request'), 'value' => 0],
        ], $this->chartPayload($html)['queue']);
        $this->assertSame(['label' => 'Visa requests', 'current' => 3, 'comparison' => 1], $this->chartPayload($html)['operations'][0]);
        $this->assertStringContainsString('data-executive-chart="queue" data-chart-total="'.__('executive_dashboard.chart_queue_total').'"', $html);
        // The exact queue stays readable beside the ring and in the folded figures.
        $this->assertStringContainsString('data-dashboard-count="visa.queue.awaiting_head">1</bdi>', $html);
        $this->assertStringContainsString('data-dashboard-kpi="visa"', $html);
        // Finance delivery reads only in its module card, never as a top statistic beside the held files.
        $this->assertStringNotContainsString('data-dashboard-kpi="finance"', $html);
        $this->assertStringContainsString('data-dashboard-count="finance.held.count">3</bdi>', $html);
        // Nothing is open by default; the extra filters have nothing in use.
        $this->assertDoesNotMatchRegularExpression('/<details[^>]*\sopen[\s>]/', $html);
        $this->assertStringNotContainsString('data-dashboard-active-filters', $html);
        $this->assertStringNotContainsString('%', strip_tags($html));
    }

    public function test_extra_filters_open_while_in_use_or_refused_and_keep_their_native_names(): void
    {
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => ['period' => 'week', 'department' => 'RES']]);
        $this->assertMatchesRegularExpression('/<details class="executive-dashboard-more" data-dashboard-more\s+open\s*>/', $html);
        $this->assertStringContainsString('data-dashboard-active-filters="1"', $html);
        $this->assertStringContainsString('name="department" value="RES"', $html);

        $invalid = $this->render(['state' => 'invalid', 'invalid' => ['from'], 'filters' => ['period' => 'week', 'from' => 'x']], 'head');
        $this->assertMatchesRegularExpression('/data-dashboard-more\s+open\s*>/', $invalid);
        $this->assertMatchesRegularExpression('/class="form-control\s+is-invalid\s*" type="date" id="dashboard-from" name="from"/', $invalid);
        $this->assertStringContainsString('name="period"', $invalid);
        $this->assertStringContainsString('name="to"', $invalid);
    }

    public function test_invalid_and_unavailable_states_show_no_figures(): void
    {
        $invalid = $this->render(['state' => 'invalid', 'invalid' => ['period', '<i>'], 'filters' => ['period' => 'year']], 'head', 'ar');
        $this->assertStringContainsString('data-dashboard-invalid', $invalid);
        $this->assertStringContainsString(trans('executive_dashboard.fields.period', [], 'ar'), $invalid);
        $this->assertStringContainsString('&lt;i&gt;', $invalid);
        $this->assertStringNotContainsString('data-dashboard-count', $invalid);
        $this->assertStringNotContainsString('id="dashboard-department"', $invalid);

        $unavailable = $this->render(['state' => 'unavailable', 'reference' => 'a1b2c3d4e5f6']);
        $this->assertStringContainsString('data-dashboard-unavailable', $unavailable);
        $this->assertStringContainsString('<bdi dir="ltr"><code>a1b2c3d4e5f6</code></bdi>', $unavailable);
        $this->assertStringNotContainsString('data-dashboard-count', $unavailable);
        $this->assertStringNotContainsString('data-dashboard-attendance', $unavailable);
        foreach ([$invalid, $unavailable] as $html) {
            $this->assertStringNotContainsString('apexcharts', $html);
            $this->assertStringNotContainsString('data-executive-charts', $html);
            $this->assertStringContainsString('js/executive-dashboard.js', $html);
        }
    }
}
