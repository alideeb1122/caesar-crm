<?php

namespace Tests\Unit;

use App\Http\Controllers\OwnerController;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * FIN-ANNUAL-WORKBOOK synthetic Blade rendering, no database: today's card names the year's workbook and offers submission of
 * the save it shows, the days list keeps the business date, the last save and the submission apart, the headline shows the
 * submitted figures with a later difference reported, revenue with its own source date and no change, and the earlier daily
 * reports stay listed. The Owner sees annual days read-only. Persistence and access are proven in FinanceAnnualWorkbookHttpTest.
 */
class FinanceAnnualWorkbookViewsTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function shell(string $locale): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['id' => 5, 'display_name_ar' => 'موظف المالية', 'display_name_en' => 'Finance clerk', 'account_code' => 'S-000005'],
            'department' => (object) ['code' => 'FINANCE', 'status' => 'active', 'name_ar' => 'المالية', 'name_en' => 'Finance'],
            'role' => 'employee', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'errors' => new ViewErrorBag, 'sessions' => [],
        ];
    }

    private function day(string $date, ?string $submittedAt = null, string $source = 'onlyoffice'): object
    {
        return (object) ['id' => 9, 'annual' => true, 'business_date' => $date, 'business_year' => (int) substr($date, 0, 4), 'source' => $source,
            'state' => $source === 'onlyoffice' ? 'saved' : 'not_saved', 'version_number' => 4, 'version_created_at' => '2027-03-05 18:00:00.000000',
            'saver_name_ar' => 'سارة', 'saver_name_en' => 'Sara', 'starter_name_ar' => 'أحمد <i>x</i>', 'starter_name_en' => 'Ahmad', 'opened_at' => '2027-03-05 06:00:00.000000',
            'submitted_at' => $submittedAt, 'submitter_name_ar' => $submittedAt ? 'رئيس' : null, 'submitter_name_en' => $submittedAt ? 'Head' : null,
            'submitted_version_number' => $submittedAt ? 3 : null, 'submission_state' => $submittedAt ? 'submitted' : 'draft'];
    }

    private function headline(array $overrides = []): array
    {
        return array_replace([
            'date' => '2027-03-05', 'today' => '2027-03-06', 'previous_date' => '2027-03-04', 'previous_state' => 'values', 'state' => 'values', 'reason' => null,
            'version' => 4, 'saved_at' => '2027-03-05 18:00:00.000000', 'saved_by_ar' => 'سارة', 'saved_by_en' => 'Sara', 'saved' => true, 'annual' => true, 'year' => 2027,
            'submission' => ['at' => '2027-03-06 07:15:00.000000', 'by_ar' => 'رئيس', 'by_en' => 'Head', 'version' => 3], 'changed' => true,
            'metrics' => [
                'cash' => ['USD' => ['state' => 'ok', 'value' => '4159.75', 'previous' => '4200.00', 'difference' => '-40.25']],
                'bank' => ['USD' => ['state' => 'ok', 'value' => '2099.50', 'previous' => '2000.00', 'difference' => '+99.50']],
                'profit' => ['USD' => ['state' => 'ok', 'value' => '-42.50', 'previous' => null, 'difference' => null]],
                'revenue' => ['USD' => ['state' => 'ok', 'value' => '780.50', 'previous' => null, 'difference' => null], 'AED' => ['state' => 'not_numeric', 'previous' => null, 'difference' => null]],
            ],
        ], $overrides);
    }

    #[DataProvider('locales')]
    public function test_todays_card_names_the_workbook_and_offers_submission_of_the_shown_save(string $locale): void
    {
        $html = view('staff.home', $this->shell($locale) + ['financeDaily' => ['today' => '2027-03-05', 'report' => $this->day('2027-03-05'), 'template' => 'approved',
            'annualYear' => 2027, 'headline' => $this->headline(['submission' => null, 'changed' => false])], 'financeInbox' => ['visa' => 0, 'tickets' => 0],
            'financeUnread' => ['visa' => 0, 'tickets' => 0]])->render();

        $this->assertStringContainsString('data-finance-annual-today="draft"', $html);
        $this->assertStringContainsString(e(__('finance_daily.annual_today', ['year' => 2027])), $html);
        $this->assertStringContainsString('action="'.route('staff.finance-daily-report.submit', ['date' => '2027-03-05']).'"', $html);
        $this->assertStringContainsString('name="version" value="4"', $html, 'The submission names the save it shows.');
        $this->assertStringContainsString('data-finance-annual-headline="draft"', $html);

        $notOpened = view('staff.home', $this->shell($locale) + ['financeDaily' => ['today' => '2027-03-05', 'report' => null, 'template' => 'approved',
            'annualYear' => 2027, 'headline' => ['date' => null, 'today' => '2027-03-05']], 'financeInbox' => ['visa' => 0, 'tickets' => 0], 'financeUnread' => ['visa' => 0, 'tickets' => 0]])->render();
        $this->assertStringContainsString('data-finance-annual-today="not_opened"', $notOpened);
        $this->assertStringContainsString(e(__('finance_daily.annual_not_opened', ['year' => 2027])), $notOpened);
        $this->assertStringNotContainsString('data-finance-annual-submit', $notOpened);

        $submitted = view('staff.home', $this->shell($locale) + ['financeDaily' => ['today' => '2027-03-05', 'report' => $this->day('2027-03-05', '2027-03-06 07:15:00.000000'),
            'template' => 'approved', 'annualYear' => 2027, 'headline' => $this->headline()], 'financeInbox' => ['visa' => 0, 'tickets' => 0], 'financeUnread' => ['visa' => 0, 'tickets' => 0]])->render();
        $this->assertStringContainsString('data-finance-annual-submitted', $submitted);
        $this->assertStringNotContainsString('data-finance-annual-submit=', $submitted, 'A submitted day offers no second submission.');
        // 07:15 UTC on the 6th is 10:15 in Damascus: the submission time is not the business date.
        $this->assertStringContainsString('2027-03-06 10:15', $submitted);
    }

    #[DataProvider('locales')]
    public function test_headline_shows_submitted_figures_a_later_difference_and_dated_revenue_without_change(string $locale): void
    {
        $html = view('staff.home', $this->shell($locale) + ['financeDaily' => ['today' => '2027-03-06', 'report' => null, 'template' => 'approved', 'annualYear' => 2027,
            'headline' => $this->headline()], 'financeInbox' => ['visa' => 0, 'tickets' => 0], 'financeUnread' => ['visa' => 0, 'tickets' => 0]])->render();

        $this->assertStringContainsString(e(__('finance_daily.headline_annual', ['date' => '2027-03-05', 'year' => 2027])), $html);
        $this->assertStringContainsString('data-finance-annual-headline="submitted"', $html);
        $this->assertStringContainsString('data-finance-annual-changed', $html);
        $this->assertStringContainsString('data-finance-daily-figure="revenue.USD"', $html);
        $this->assertStringContainsString('data-finance-daily-revenue-date="2027-03-04"', $html, 'Revenue carries its own source date.');
        $revenue = substr($html, strpos($html, 'data-finance-daily-metric="revenue"'), 2500);
        $this->assertStringContainsString('780.50', $revenue);
        $this->assertStringNotContainsString('data-finance-daily-difference', $revenue, 'No change is computed for revenue.');
        $this->assertStringContainsString('data-finance-daily-figure-state="not_numeric"', $revenue);
        $this->assertStringContainsString('data-finance-daily-difference>-40.25<', $html);

        // A daily headline (no annual keys) keeps its earlier presentation and shows no revenue card.
        $daily = view('staff.home', $this->shell($locale) + ['financeDaily' => ['today' => '2026-12-05', 'report' => null, 'template' => 'approved',
            'headline' => array_diff_key($this->headline(['date' => '2026-12-05', 'metrics' => ['cash' => $this->headline()['metrics']['cash']]]), array_flip(['annual', 'year', 'submission', 'changed']))],
            'financeInbox' => ['visa' => 0, 'tickets' => 0], 'financeUnread' => ['visa' => 0, 'tickets' => 0]])->render();
        $this->assertStringContainsString(e(__('finance_daily.headline_date', ['date' => '2026-12-05'])), $daily);
        $this->assertStringNotContainsString('data-finance-annual', $daily);
        $this->assertStringNotContainsString('data-finance-daily-metric="revenue"', $daily);
    }

    #[DataProvider('locales')]
    public function test_the_report_page_lists_annual_days_apart_from_the_earlier_daily_reports(string $locale): void
    {
        $daily = (object) ['id' => 3, 'business_date' => '2026-12-05', 'source' => 'onlyoffice', 'state' => 'saved', 'version_number' => 2,
            'version_created_at' => '2026-12-05 10:00:00.000000', 'saver_name_ar' => 'سارة', 'saver_name_en' => 'Sara', 'starter_name_ar' => 'أحمد', 'starter_name_en' => 'Ahmad'];
        $html = view('finance.daily-report.index', $this->shell($locale) + ['today' => '2027-03-06', 'report' => null, 'template' => 'approved', 'annualYear' => 2027,
            'headline' => ['date' => null, 'today' => '2027-03-06'], 'editorEnabled' => true,
            'reports' => new LengthAwarePaginator([$daily], 1, 25, 1, ['path' => '/x']),
            'days' => new LengthAwarePaginator([$this->day('2027-03-05', '2027-03-06 07:15:00.000000'), $this->day('2027-03-04')], 2, 25, 1, ['path' => '/x', 'pageName' => 'days']),
        ])->render();

        $this->assertStringContainsString('data-finance-annual-day="2027-03-05"', $html);
        $this->assertStringContainsString('data-finance-annual-submission="submitted"', $html);
        $this->assertStringContainsString('data-finance-annual-submit="2027-03-04"', $html, 'An unsubmitted saved day can be submitted.');
        $this->assertStringNotContainsString('data-finance-annual-submit="2027-03-05"', $html);
        $this->assertStringContainsString(route('staff.finance-daily-report.edit', ['date' => '2027-03-04', 'lang' => $locale]), $html);
        $this->assertStringNotContainsString('<i>x</i>', $html);
        // Earlier daily reports stay listed with their own open and download.
        $this->assertStringContainsString('data-finance-daily-row="2026-12-05"', $html);
        $this->assertStringContainsString(e(__('finance_daily.daily_list_title')), $html);
        $this->assertStringContainsString(route('staff.finance-daily-report.download', ['date' => '2026-12-05', 'lang' => $locale]), $html);
        $this->assertLessThan(strpos($html, 'data-finance-daily-row="2026-12-05"'), strpos($html, 'data-finance-annual-days'));
    }

    #[DataProvider('locales')]
    public function test_the_editor_names_the_day_location_even_unscanned(string $locale): void
    {
        $html = view('finance.files.editor', $this->shell($locale) + ['config' => ['document' => []], 'api' => 'https://docs.example.test/api.js', 'unscanned' => true,
            'version' => (object) ['version_number' => 4], 'file' => (object) ['id' => 1, 'title' => 'x'], 'editorTitle' => 't',
            'editorLocation' => __('finance_daily.annual_location', ['date' => '2027-03-05', 'row' => 68, 'sheet' => 'الملخص اليومي'])])->render();
        $this->assertStringContainsString('data-finance-annual-location', $html);
        $this->assertStringContainsString('68', $html);
    }

    #[DataProvider('locales')]
    public function test_the_owner_sees_annual_days_read_only(string $locale): void
    {
        $owner = (object) ['display_name_ar' => 'مالك', 'display_name_en' => 'Owner', 'account_code' => 'O-1'];
        $html = view('owner.finance-reports', OwnerController::presentation($locale, $owner, 'finance-reports') + [
            'errors' => new ViewErrorBag, 'pageTitle' => 'x', 'languageUrl' => '/x', 'latest' => collect(), 'history' => new LengthAwarePaginator([], 0, 25, 1, ['path' => '/x']),
            'filters' => ['type' => '', 'date' => '', 'period' => null, 'page' => 1, 'invalid' => false], 'context' => [],
            'daily' => ['today' => '2027-03-06', 'headline' => $this->headline(), 'recent' => [$this->day('2027-03-05', '2027-03-06 07:15:00.000000'), $this->day('2027-03-04', null, 'blank')]],
            'dailyViewer' => true,
        ])->render();

        $this->assertStringContainsString('data-owner-finance-annual-day="submitted"', $html);
        $this->assertStringContainsString(route('owner.finance-reports.daily.view', ['date' => '2027-03-05', 'lang' => $locale]), $html);
        $this->assertStringNotContainsString(route('owner.finance-reports.daily.view', ['date' => '2027-03-04', 'lang' => $locale]), $html, 'Nothing to read before the first save.');
        $this->assertStringNotContainsString('data-finance-annual-submit', $html, 'The Owner cannot submit.');
        $this->assertStringNotContainsString('/staff/finance/daily-report', $html);
    }
}
