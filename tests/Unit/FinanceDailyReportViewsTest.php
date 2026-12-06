<?php

namespace Tests\Unit;

use App\Http\Controllers\OwnerController;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * FIN-DAILY-REPORT synthetic Blade rendering, no database: the Finance home starts with today's report instead of the blue ready
 * notice and keeps the inbox summary below; other roles keep their home; figures show per currency with the same-currency
 * change, and a blank or failed figure shows its state, never zero; the Owner's Finance page has the matching read-only section
 * with no start, edit or save control. Access, persistence and the editor are proven over HTTP in FinanceDailyReportHttpTest.
 */
class FinanceDailyReportViewsTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function shell(string $role, string $code, string $locale): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['id' => 5, 'display_name_ar' => 'موظف المالية', 'display_name_en' => 'Finance clerk', 'account_code' => 'S-000005'],
            'department' => (object) ['code' => $code, 'status' => 'active', 'name_ar' => 'المالية', 'name_en' => 'Finance'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'errors' => new ViewErrorBag, 'sessions' => [],
        ];
    }

    private function row(string $date, string $source = 'onlyoffice', string $state = 'saved'): object
    {
        return (object) ['id' => 3, 'business_date' => $date, 'source' => $source, 'state' => $state, 'version_number' => $source === 'onlyoffice' ? 2 : 1,
            'version_created_at' => '2026-12-05 21:30:00.000000', 'saver_name_ar' => 'سارة <b>المالية</b>', 'saver_name_en' => 'Sara',
            'starter_name_ar' => 'أحمد', 'starter_name_en' => 'Ahmad'];
    }

    private function headline(array $overrides = []): array
    {
        return array_replace([
            'date' => '2026-12-05', 'today' => '2026-12-05', 'previous_date' => '2026-12-04', 'previous_state' => 'values', 'state' => 'values', 'reason' => null,
            'version' => 2, 'saved_at' => '2026-12-05 21:30:00.000000', 'saved_by_ar' => 'سارة', 'saved_by_en' => 'Sara', 'saved' => true,
            'metrics' => [
                'cash' => ['USD' => ['state' => 'ok', 'value' => '1500.25', 'previous' => '1400.00', 'difference' => '+100.25'],
                    'SYP' => ['state' => 'ok', 'value' => '2750000.00', 'previous' => null, 'difference' => null],
                    'IQD' => ['state' => 'ok', 'value' => '50000.00', 'previous' => '49500.00', 'difference' => '+500.00'],
                    'AED' => ['state' => 'ok', 'value' => '367.25', 'previous' => null, 'difference' => null]],
                'bank' => ['USD' => ['state' => 'formula_error', 'previous' => '10.00', 'difference' => null]],
                'profit' => ['USD' => ['state' => 'ok', 'value' => '-640.75', 'previous' => '-600.00', 'difference' => '-40.75']],
            ],
        ], $overrides);
    }

    private function home(string $locale, array $financeDaily, array $extra = []): string
    {
        return view('staff.home', $this->shell('employee', 'FINANCE', $locale) + ['financeDaily' => $financeDaily, 'financeInbox' => ['visa' => 2, 'tickets' => 1],
            'financeUnread' => ['visa' => 2, 'tickets' => 1]] + $extra)->render();
    }

    #[DataProvider('locales')]
    public function test_finance_home_starts_with_todays_report_then_figures_then_the_inbox(string $locale): void
    {
        $recent = [(object) ['id' => 41, 'air_ticket_id' => null, 'event_type' => 'request', 'public_id' => 'VIS-000041', 'customer_name' => 'عميل <i>تجريبي</i>']];
        $html = $this->home($locale, ['today' => '2026-12-05', 'report' => $this->row('2026-12-05'), 'template' => 'approved', 'headline' => $this->headline()],
            ['financeRecent' => $recent]);

        $this->assertStringNotContainsString(e(__('staff.ready_title')), $html, 'The blue ready notice is gone for Finance.');
        $this->assertStringNotContainsString('alert alert-info', $html);
        $this->assertLessThan(strpos($html, 'data-finance-daily-headline'), strpos($html, 'data-finance-daily-today'));
        $this->assertLessThan(strpos($html, 'data-finance-inbox-summary'), strpos($html, 'data-finance-daily-headline'), 'The inbox summary stays below.');
        $this->assertStringContainsString('action="'.route('staff.finance-daily-report.open').'"', $html);
        $this->assertStringContainsString('name="date" value="2026-12-05"', $html);
        $this->assertStringContainsString(e(__('finance_daily.open_today')), $html);
        $this->assertStringContainsString('href="'.e(route('staff.finance-daily-report.index', ['lang' => $locale])).'"', $html, 'Previous reports are one link away.');
        // 21:30 UTC is 00:30 the next day in Damascus.
        $this->assertStringContainsString('2026-12-06 00:30', $html);
        $this->assertStringNotContainsString('<b>المالية</b>', $html);
        // Recent inbox entries come from the scoped list and open their own read-only detail.
        $this->assertStringContainsString(route('staff.finance-inbox.show', ['id' => 41, 'lang' => $locale]), $html);
        $this->assertStringNotContainsString('<i>تجريبي</i>', $html);
    }

    #[DataProvider('locales')]
    public function test_figures_are_per_currency_with_same_currency_change_and_never_zero_for_a_failed_cell(string $locale): void
    {
        $html = $this->home($locale, ['today' => '2026-12-05', 'report' => null, 'template' => 'approved', 'headline' => $this->headline()]);

        $this->assertStringContainsString('data-finance-daily-figure="cash.USD"', $html);
        foreach (['SYP', 'IQD', 'AED'] as $currency) {
            $this->assertStringContainsString('data-finance-daily-figure="cash.'.$currency.'"', $html);
            $this->assertStringContainsString(e(trans('finance_daily.currencies.'.$currency, [], $locale)), $html);
        }
        $this->assertStringContainsString('1,500.25', $html);
        $this->assertStringContainsString('2,750,000.00', $html);
        $this->assertStringContainsString('data-finance-daily-difference>+100.25<', $html);
        $this->assertStringContainsString('data-finance-daily-difference>+500.00<', $html);
        $this->assertStringContainsString('data-finance-daily-difference>-40.75<', $html);
        $this->assertStringContainsString(e(__('finance_daily.previous_blank', ['date' => '2026-12-04'])), $html, 'No yesterday figure in this currency: no change shown.');
        $this->assertStringContainsString('data-finance-daily-figure-state="formula_error"', $html);
        $failed = substr($html, strpos($html, 'data-finance-daily-figure="bank.USD"'), 600);
        $this->assertStringNotContainsString('<bdi dir="ltr">', $failed, 'A failed figure shows no number at all, never zero.');
        $this->assertStringContainsString(e(__('finance_daily.blank')), $failed);
        $this->assertStringContainsString(e(__('finance_daily.not_started')), $html);
    }

    #[DataProvider('locales')]
    public function test_states_without_figures_say_why(string $locale): void
    {
        $none = $this->home($locale, ['today' => '2026-12-05', 'report' => null, 'template' => 'none', 'headline' => ['date' => null, 'today' => '2026-12-05']]);
        $this->assertStringContainsString(e(__('finance_daily.headline_none')), $none);
        $this->assertStringContainsString(e(__('finance_daily.template_none_notice')), $none);
        $this->assertStringNotContainsString('action="'.route('staff.finance-daily-report.open').'"', $none, 'Nothing to start from without a template.');

        $stale = $this->home($locale, ['today' => '2026-12-05', 'report' => $this->row('2026-12-05', 'blank', 'not_saved'), 'template' => 'unapproved',
            'headline' => $this->headline(['date' => '2026-12-04', 'state' => 'unavailable', 'reason' => 'stale_cache', 'metrics' => []])]);
        $this->assertStringContainsString('data-finance-daily-state="unavailable"', $stale);
        $this->assertStringContainsString(e(__('finance_daily.reasons.stale_cache')), $stale);
        $this->assertStringContainsString(e(__('finance_daily.headline_not_today')), $stale);
        $this->assertStringContainsString(e(__('finance_daily.template_unapproved_notice')), $stale);
        $this->assertStringContainsString(e(__('finance_daily.not_saved_yet')), $stale);

        $failed = view('staff.home', $this->shell('employee', 'FINANCE', $locale) + ['financeDaily' => 'unavailable'])->render();
        $this->assertStringContainsString('data-finance-daily-home="unavailable"', $failed);
    }

    public function test_other_roles_keep_their_home(): void
    {
        $html = view('staff.home', $this->shell('employee', 'HR', 'ar') + ['financeDaily' => null])->render();
        $this->assertStringContainsString(e(__('staff.ready_title')), $html);
        $this->assertStringNotContainsString('data-finance-daily', $html);
        $this->assertStringNotContainsString(route('staff.finance-daily-report.index', ['lang' => 'ar']), $html, 'No Finance link for another department.');
    }

    #[DataProvider('locales')]
    public function test_owner_finance_page_has_the_read_only_section(string $locale): void
    {
        $owner = (object) ['display_name_ar' => 'مالك', 'display_name_en' => 'Owner', 'account_code' => 'O-1'];
        $html = view('owner.finance-reports', OwnerController::presentation($locale, $owner, 'finance-reports') + [
            'errors' => new ViewErrorBag, 'pageTitle' => 'x', 'languageUrl' => '/x', 'latest' => collect(), 'history' => new LengthAwarePaginator([], 0, 25, 1, ['path' => '/x']),
            'filters' => ['type' => '', 'date' => '', 'period' => null, 'page' => 1, 'invalid' => false], 'context' => [],
            'daily' => ['today' => '2026-12-05', 'headline' => $this->headline(), 'recent' => [$this->row('2026-12-05'), $this->row('2026-12-04', 'blank', 'not_saved')]],
            'dailyViewer' => true,
        ])->render();

        $this->assertStringContainsString('data-owner-finance-daily', $html);
        $this->assertStringContainsString('data-finance-daily-headline="values"', $html);
        $this->assertStringContainsString(route('owner.finance-reports.daily.view', ['date' => '2026-12-05', 'lang' => $locale]), $html);
        $this->assertStringContainsString(route('owner.finance-reports.daily.download', ['date' => '2026-12-05', 'lang' => $locale]), $html);
        $this->assertStringNotContainsString(route('owner.finance-reports.daily.view', ['date' => '2026-12-04', 'lang' => $locale]), $html, 'A never-saved report offers nothing to read.');
        $this->assertStringNotContainsString('/staff/finance/daily-report', $html, 'No start, edit or save control for the Owner.');
        $this->assertStringNotContainsString('method="post"', substr($html, strpos($html, 'data-owner-finance-daily'), 6000));
    }
}
