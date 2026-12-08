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
        return $xpath->query('//*[@data-owner-panel-figure="'.$key.'"]')->item(0);
    }

    /** A figure's shown count: today's animated counter carries its final value; a current-state row shows it as text. */
    private function value(DOMXPath $xpath, string $key): ?string
    {
        $figure = $this->figure($xpath, $key);
        $counter = $xpath->query('.//*[@data-owner-final]', $figure)->item(0);

        return $counter instanceof \DOMElement ? $counter->getAttribute('data-owner-final') : $xpath->query('.//strong/bdi', $figure)->item(0)?->textContent;
    }

    public function test_department_cards_lead_then_finance_quick_access_the_full_width_chart_and_attention(): void
    {
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => ['period' => 'week']], 'ar', $this->panels());

        $this->assertSeeInOrderHtml($html, ['data-owner-overview', 'owner-overview-filters', 'data-owner-panel="visa"', 'data-owner-panel="reservations"', 'data-owner-panel="hr"',
            'data-owner-finance-panel="ready"', 'data-finance-daily-headline="values"', 'data-owner-quick-access', 'owner-activity-card', 'data-owner-activity',
            'owner-attention-card', 'data-owner-details']);
        // The company activity block, the label and subtitle above the greeting, the visa ring and the money and hours cards are retired.
        $overview = $this->between($html, 'data-owner-overview', 'data-owner-details');
        foreach (['owner-welcome-card', 'dashboard-welcome.png', 'owner-home-shortcuts', 'owner-stats-card', 'data-owner-stat', 'owner-split-card', 'data-owner-queue',
            'data-owner-donut', 'data-owner-money', 'data-owner-hours', 'owner-secondary-row', 'لوحة المالك', 'تابع الأقسام، راقب الأداء', 'أداء الشركة',
            'طلبات الفيزا المنتظرة الآن', 'نتيجة التذاكر العادية', 'الساعات المعتمدة'] as $retired) {
            $this->assertStringNotContainsString($retired, $overview, $retired);
        }
        $this->assertMatchesRegularExpression('#<div class="owner-overview-heading">\s*<h1>(طاب صباحك|مساء الخير)، أ\. نور</h1>\s*<form#u', $html);
        // One set of department cards, each with today's own count; nothing else on the overview animates a count.
        $this->assertSame(1, substr_count($html, 'data-owner-panel="visa"'));
        $this->assertSame(4, substr_count($html, 'data-owner-count='));
        $this->assertSame(1, substr_count($html, 'data-owner-overview '));
    }

    public function test_finance_headline_reuses_the_frozen_figures_read_only_with_the_report_day_and_a_short_save_line(): void
    {
        $xpath = $this->xpath($this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []], 'en', $this->panels()));
        $section = $xpath->query('//section[@data-owner-finance-panel]')->item(0);
        $panel = $section->ownerDocument->saveHTML($section);

        $this->assertStringContainsString('data-finance-daily-figure="cash.USD"', $panel);
        $this->assertStringContainsString('<bdi dir="ltr">1,500.25</bdi>', $panel);
        $this->assertStringContainsString('data-finance-daily-difference>+100.25</bdi>', $panel);
        $this->assertStringContainsString('data-finance-daily-difference>0.00</bdi>', $panel);
        $this->assertStringContainsString(e(__('finance_daily.previous_blank', ['date' => '2026-12-04'])), $panel);
        // The report day leads above the figures; the save line keeps only the Damascus time and the employee, no repeated date or version.
        $this->assertSeeInOrderHtml($panel, ['data-finance-daily-day="2026-12-05">Report of 05/12/2026</p>', 'data-finance-daily-saved>Last saved 18:10 · Sara</p>', 'data-finance-daily-metric="cash"']);
        $this->assertStringNotContainsString('version 3', $panel);
        // The two explanatory lines are gone from the overview only.
        $this->assertStringNotContainsString(e(__('finance_daily.headline_help')), $panel);
        $this->assertStringNotContainsString('Read-only, from the last save', $panel);
        // Read-only: no form, no Finance staff route, only the Owner's own Finance page.
        $this->assertStringNotContainsString('<form', $panel);
        $this->assertStringNotContainsString('/staff/', $panel);
        $this->assertSame([route('owner.finance-reports.index', ['lang' => 'en'])], $this->hrefsIn($panel));

        $arabic = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []], 'ar', $this->panels());
        $this->assertStringContainsString('data-finance-daily-day="2026-12-05">تقرير يوم 05/12/2026</p>', $arabic);
        $this->assertStringContainsString('data-finance-daily-saved>آخر حفظ 18:10 · أ. سارة</p>', $arabic);

        // A save made on another day than the report keeps its date.
        $later = $this->panels();
        $later['finance']['saved_at'] = '2026-12-06 08:00:00.000000';
        $this->assertStringContainsString('data-finance-daily-saved>Last saved 11:00 · Sara</p>',
            $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []], 'en', $later));
    }

    public function test_department_cards_show_todays_entries_and_tell_zero_none_and_unavailable_apart(): void
    {
        $summary = $this->summary();
        $summary['today']['tickets'] = 0;
        $html = $this->render(['state' => 'ready', 'summary' => $summary, 'filters' => []], 'en', $this->panels(['summary' => null, 'complaints' => 0]));
        $xpath = $this->xpath($html);

        foreach (['visa.today' => '5', 'reservations.tickets' => '0', 'reservations.ground' => '0', 'hr.attendance_today' => '4',
            'visa.new' => '2', 'visa.awaiting_head' => '1', 'visa.change_request' => '0', 'hr.on_duty' => '6', 'hr.complaints' => '0'] as $key => $value) {
            $this->assertSame('count', $this->figure($xpath, $key)?->getAttribute('data-owner-panel-state'), $key);
            $this->assertSame($value, $this->value($xpath, $key), $key);
        }
        // Today's recorded attendance and the sessions open now are two figures with their own words.
        $this->assertStringContainsString(__('owner_overview.cards.attendance_today'), $this->figure($xpath, 'hr.attendance_today')->textContent);
        $this->assertStringContainsString(__('owner_overview.cards.on_duty'), $this->figure($xpath, 'hr.on_duty')->textContent);
        $this->assertStringContainsString('data-owner-today="2026-11-06">Today 06/11/2026', $html);
        $this->assertSame('text', $this->figure($xpath, 'hr.summary')->getAttribute('data-owner-panel-state'));
        $this->assertStringContainsString(__('owner_overview.cards.summary_none'), $this->figure($xpath, 'hr.summary')->textContent);

        $sent = $this->xpath($this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []], 'en', $this->panels()));
        $this->assertStringContainsString(__('owner_overview.cards.summary_at', ['date' => '2026-12-05', 'time' => '2026-12-05 17:00']).' · '.__('hr_workspace.summary.states.delivered'),
            $this->figure($sent, 'hr.summary')->textContent);
        $this->assertSame('3', $this->value($sent, 'hr.complaints'));

        // Unreadable sources say so and never show a zero.
        $summary = $this->summary();
        $summary['visa'] = null;
        $summary['attendance'] = ['status' => 'not_connected'];
        $unavailable = OwnerOverviewPanels::UNAVAILABLE;
        $html = $this->render(['state' => 'ready', 'summary' => $summary, 'filters' => []], 'en', $this->panels(['finance' => $unavailable, 'summary' => $unavailable, 'complaints' => $unavailable]));
        $xpath = $this->xpath($html);
        foreach (['visa.today', 'visa.new', 'visa.awaiting_head', 'visa.change_request', 'hr.attendance_today', 'hr.on_duty', 'hr.summary', 'hr.complaints'] as $key) {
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

    public function test_each_whole_card_is_one_link_to_its_owner_section_page_and_every_panel_link_stays_an_owner_read(): void
    {
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []], 'ar', $this->panels());
        $xpath = $this->xpath($html);
        $sections = OwnerController::presentation('ar', (object) ['display_name_ar' => 'نور', 'display_name_en' => 'Nour'], 'overview')['workspaceUrls'];
        foreach (['visa' => route('owner.page', ['page' => 'visa', 'lang' => 'ar']), 'reservations' => $sections['reservations'], 'hr' => $sections['hr']] as $card => $destination) {
            $links = $xpath->query('//*[@data-owner-panel="'.$card.'"]//a');
            $this->assertSame(1, $links->length, $card.' has a single destination, so nothing inside it is a nested control.');
            $this->assertSame(0, $xpath->query('//*[@data-owner-panel="'.$card.'"]//button | //*[@data-owner-panel="'.$card.'"]//input | //*[@data-owner-panel="'.$card.'"]//select')->length);
            $this->assertSame('owner-panel-link', $links->item(0)->getAttribute('class'));
            $this->assertSame($destination, $links->item(0)->getAttribute('href'));
        }
        $links = $xpath->query('//*[@data-owner-finance-panel]//a | //*[@data-owner-panel]//a | //*[@data-owner-quick-access]//a');
        $this->assertSame(7, $links->length);
        foreach (iterator_to_array($links) as $link) {
            $route = Route::getRoutes()->match(Request::create($link->getAttribute('href'), 'GET'));
            $this->assertStringStartsWith('owner.', $route->getName(), $link->getAttribute('href'));
            $this->assertSame(['GET', 'HEAD'], $route->methods());
            $this->assertStringContainsString('lang=ar', $link->getAttribute('href'));
        }
        $this->assertSame(0, $xpath->query('//*[@data-owner-panel]//form | //*[@data-owner-quick-access]//form | //*[@data-owner-finance-panel]//form')->length);
        // The quick access defaults, in the one list that defines them.
        $this->assertSame([route('owner.finance-reports.index', ['lang' => 'ar']), route('owner.hr.summaries.index', ['lang' => 'ar']),
            route('owner.hr.complaints.index', ['lang' => 'ar', 'status' => 'submitted'])],
            array_map(fn ($link) => $link->getAttribute('href'), iterator_to_array($xpath->query('//*[@data-owner-quick-access]//a'))));
        $this->assertSame(trans('owner_ui.shortcuts', [], 'ar'), trim($xpath->query('//*[@data-owner-quick-access]/h2')->item(0)->textContent));
    }

    public function test_complaint_panel_carries_a_count_only(): void
    {
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => []], 'ar', $this->panels(['complaints' => 2]));
        $card = $this->between($html, 'data-owner-panel="hr"', '</article>');
        $this->assertStringNotContainsString('CMP-', $card);
        $this->assertStringNotContainsString(e(trans('complaints.identities.anonymous', [], 'ar')), $card);
        $this->assertMatchesRegularExpression('#data-owner-panel-figure="hr.complaints" data-owner-panel-state="count">\s*<dt>'.preg_quote(trans('owner_overview.cards.new_complaints', [], 'ar'), '#').'</dt>\s*<dd><strong><bdi dir="ltr">2</bdi></strong></dd>#', $card);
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
            $this->assertSeeInOrderHtml($html, ['data-executive-dashboard="'.$dashboard['state'].'"', 'data-owner-panel="visa"', 'data-owner-finance-panel="ready"', 'data-owner-quick-access']);
            foreach (['visa.today', 'reservations.tickets', 'hr.attendance_today', 'hr.on_duty'] as $key) {
                $this->assertSame('unavailable', $this->figure($xpath, $key)->getAttribute('data-owner-panel-state'), $key);
            }
            $this->assertSame('count', $this->figure($xpath, 'hr.complaints')->getAttribute('data-owner-panel-state'));
            $this->assertSame('text', $this->figure($xpath, 'hr.summary')->getAttribute('data-owner-panel-state'));
            $this->assertStringNotContainsString('data-dashboard-count=', $html);
            $this->assertStringNotContainsString('data-owner-count=', $html);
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
            'today' => ['date' => '2026-11-06', 'work_date' => '2026-11-06', 'visa' => 5, 'tickets' => 3, 'ground' => 0, 'attendance_people' => 4],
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

    public function test_ready_summary_draws_one_full_width_chart_with_a_pressed_button_per_service_and_the_root_script_contract(): void
    {
        $summary = $this->summary();
        $html = $this->render(['state' => 'ready', 'summary' => $summary, 'filters' => ['period' => 'custom', 'from' => '2026-11-05', 'to' => '2026-11-06']], 'en', $this->panels());

        $this->assertMatchesRegularExpression('/<div class="owner-overview" data-owner-overview data-owner-current="Current period" data-owner-comparison="Comparison period"\s+data-owner-chart-unavailable="'
            .preg_quote(e(__('executive_dashboard.chart_unavailable')), '/').'">/', $html);
        $this->assertSame($summary['charts'], $this->island($html, 'data-owner-series'));
        $chart = $this->between($html, '<section class="card owner-activity-card"', '</section>');
        $this->assertMatchesRegularExpression('#<h2 id="owner-activity-title">Overall performance summary</h2><i class="ti tabler-chart-bar" aria-hidden="true"></i></div>#', $chart, 'The title has no subtitle beneath it.');
        $this->assertStringNotContainsString('<select', $chart);
        $xpath = $this->xpath($html);
        $buttons = iterator_to_array($xpath->query('//*[@role="group"][@aria-label="'.__('owner_overview.chart_filter').'"]/button[@type="button"]'));
        $this->assertSame([['visa', 'true', 'Visa', route('owner.page', ['page' => 'visa', 'lang' => 'en'])], ['tickets', 'false', 'Air tickets', route('owner.reservation-tickets.index', ['lang' => 'en'])],
            ['ground', 'false', 'Ground transport', route('owner.reservation-ground.index', ['lang' => 'en'])]],
            array_map(fn (\DOMElement $button): array => [$button->getAttribute('data-owner-module'), $button->getAttribute('aria-pressed'), trim($button->textContent), $button->getAttribute('data-owner-module-href')], $buttons));
        $this->assertStringContainsString('data-dashboard-period="custom">Custom range: <bdi dir="ltr">2026-11-05</bdi> – <bdi dir="ltr">2026-11-06</bdi>', $chart);
        $this->assertStringContainsString('href="#owner-overview-details"', $chart, 'The detailed figures stay one step away.');
        $this->assertMatchesRegularExpression('/data-owner-chart-status\s+hidden/', $html);
        // Today's department counts are their own integers with no denominator or percentage.
        foreach (['visa.today' => 5, 'reservations.tickets' => 3, 'reservations.ground' => 0, 'hr.attendance_today' => 4] as $key => $value) {
            $this->assertMatchesRegularExpression('#data-owner-panel-figure="'.preg_quote($key, '#').'" data-owner-panel-state="count">.*?<bdi dir="ltr" class="owner-count" data-owner-count="'.$value.'" data-owner-final="'.$value.'" aria-label="'.$value
                .'"><span class="owner-count-final">'.$value.'</span><span class="owner-count-visual" data-owner-count-visual aria-hidden="true">'.$value.'</span></bdi>#s', $html);
        }
        $overview = strip_tags($this->between($html, 'data-owner-overview', 'data-owner-details'));
        $this->assertStringNotContainsString('%', $overview);
        $this->assertStringNotContainsString(' / ', $overview);
    }

    public function test_needs_attention_is_one_full_width_section_with_a_counted_row_and_destination_per_item(): void
    {
        $html = $this->render(['state' => 'ready', 'summary' => $this->summary(), 'filters' => ['period' => 'week']], 'ar');

        $attention = $this->between($html, '<section class="card owner-attention-card"', '</section>');
        $this->assertStringContainsString('<h2 id="owner-attention-title">', $attention);
        $this->assertStringContainsString(trans('owner_overview.attention_title', [], 'ar'), $attention);
        $this->assertStringContainsString(trans('owner_overview.attention_count', ['count' => 3], 'ar'), $attention);
        $xpath = $this->xpath($html);
        $finance = route('owner.finance-delivery', ['lang' => 'ar']);
        foreach (['finance.visa' => ['0', $finance, 'الفيزا'], 'finance.tickets' => ['4', $finance, null], 'finance.ground' => ['0', $finance, null], 'finance.held' => ['3', $finance, null],
            'attendance.review' => ['1', route('owner.attendance.index', ['lang' => 'ar']), null]] as $key => [$count, $href, $section]) {
            $row = $xpath->query('//section[contains(@class,"owner-attention-card")]//a[@data-owner-attention="'.$key.'"]')->item(0);
            $this->assertNotNull($row, $key);
            $this->assertSame($href, $row->getAttribute('href'), $key);
            $this->assertSame($count, $xpath->query('.//bdi[contains(@class,"owner-attention-value")]', $row)->item(0)?->textContent, $key);
            $this->assertNotSame('', trim($xpath->query('.//small', $row)->item(0)?->textContent ?? ''), $key.' names its section.');
            if ($section !== null) {
                $this->assertSame($section, trim($xpath->query('.//small', $row)->item(0)->textContent));
            }
        }
        $this->assertMatchesRegularExpression('#data-owner-attention="finance.tickets">.*?<bdi dir="ltr" class="owner-attention-value is-open">4</bdi>#s', $attention);
        // It stands alone: no money, hours or queue card shares its row any more.
        $this->assertStringNotContainsString('owner-secondary-row', $html);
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
        $html = $this->render(['state' => 'ready', 'summary' => $summary, 'filters' => ['period' => 'week', 'department' => 'RES<b>']], 'ar', $this->panels());
        $xpath = $this->xpath($html);

        $this->assertStringNotContainsString('data-owner-series', $html);
        $this->assertMatchesRegularExpression('/data-owner-chart-status\s*>/', $html);
        foreach (['visa.today', 'hr.attendance_today'] as $key) {
            $this->assertSame('unavailable', $this->figure($xpath, $key)->getAttribute('data-owner-panel-state'), $key);
            $this->assertSame(0, $xpath->query('.//*[@data-owner-count]', $this->figure($xpath, $key))->length, $key);
        }
        $this->assertSame(2, substr_count($html, 'data-owner-count='));
        // A service that did not read has no chart button.
        $this->assertSame(['tickets', 'ground'], array_map(fn (\DOMElement $button): string => $button->getAttribute('data-owner-module'), iterator_to_array($xpath->query('//button[@data-owner-module]'))));
        $this->assertStringNotContainsString('data-owner-attention="attendance.review"', $html);
        $this->assertStringContainsString('<bdi dir="ltr">RES&lt;b&gt;</bdi>', $html);
        $this->assertStringNotContainsString('RES<b>', $html);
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
