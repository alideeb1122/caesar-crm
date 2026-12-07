<?php

namespace Tests\Unit;

use App\Finance\FinanceReports;
use App\Http\Controllers\OwnerController;
use DOMDocument;
use DOMXPath;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * FIN-REPORTS synthetic Blade rendering: three upload controls with an explicit Saturday-to-Friday week, the same filter,
 * latest uploads and history on both pages, uploader and Damascus upload time, sidebar entries, and no upload for the Owner.
 */
class FinanceReportViewsTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function rows(): array
    {
        $row = fn (int $id, string $type, string $start, string $end, string $at, string $name): object => (object) ['id' => $id, 'report_type' => $type,
            'period_start' => $start, 'period_end' => $end, 'original_name' => $name, 'mime_type' => 'application/pdf', 'size_bytes' => 2048, 'created_at' => $at,
            'uploader_role_key' => 'employee', 'uploader_name_ar' => 'سارة <b>المالية</b>', 'uploader_name_en' => 'Sara'];

        return [
            $row(12, 'weekly', '2026-11-14', '2026-11-20', '2026-11-19 21:30:00.000000', 'week-v2.pdf'),
            $row(11, 'weekly', '2026-11-14', '2026-11-20', '2026-11-19 08:00:00.000000', 'week-v1.pdf'),
            $row(10, 'monthly', '2026-10-01', '2026-10-31', '2026-11-01 07:00:00.000000', 'october.xlsx'),
        ];
    }

    private function lists(array $query): array
    {
        $rows = $this->rows();

        return ['latest' => collect($rows), 'history' => new LengthAwarePaginator($rows, 3, 25, 1, ['path' => '/x']), 'filters' => FinanceReports::filters($query),
            'context' => FinanceReports::context(FinanceReports::filters($query))];
    }

    #[DataProvider('locales')]
    public function test_finance_page_has_three_upload_controls_explicit_week_and_shared_history(string $locale): void
    {
        app()->setLocale($locale);
        $html = view('finance.reports.index', [
            'user' => (object) ['display_name_ar' => 'مالية', 'display_name_en' => 'Finance', 'account_code' => 'S-000500'],
            'department' => (object) ['code' => 'FINANCE', 'status' => 'active', 'name_ar' => 'المالية', 'name_en' => 'Finance'],
            'role' => 'employee', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'errors' => new ViewErrorBag,
            'viewer' => (object) ['id' => 5, 'role' => 'employee'],
        ] + $this->lists(['type' => 'weekly', 'date' => '2026-11-18']))->render();
        foreach (['daily' => 'date', 'weekly' => 'date', 'monthly' => 'month'] as $type => $input) {
            $this->assertMatchesRegularExpression('/<input type="hidden" name="type" value="'.$type.'">\s*<div>\s*<label[^>]*>[^<]*<\/label>\s*<input[^>]*name="period" type="'.$input.'"/', $html, $type);
        }
        $this->assertSame(3, substr_count($html, 'method="post" action="'.route('staff.finance-reports.store').'"'));
        $this->assertSame(3, substr_count($html, 'enctype="multipart/form-data"'));
        $this->assertStringContainsString(e(__('finance_reports.week_help')), $html);
        $week = __('finance_reports.periods.weekly', ['start' => '2026-11-14', 'end' => '2026-11-20']);
        $this->assertStringContainsString(e(__('finance_reports.filter_period', ['period' => $week])), $html, 'The filtered week names its Saturday start and Friday end.');
        // Upload time is Damascus: 21:30 UTC on the 19th is 00:30 on the 20th.
        $this->assertStringContainsString('2026-11-20 00:30', $html);
        $this->assertStringContainsString(route('staff.finance-reports.download', ['id' => 12, 'lang' => $locale]), $html);
        $this->assertStringNotContainsString('<b>المالية</b>', $html);
        $this->assertStringContainsString(e(__('finance_reports.not_scanned')), $html);
        $this->assertStringContainsString('href="'.e(route('staff.finance-reports.index', ['lang' => $locale])).'"', $html, 'The sidebar lists the reports area.');
        $this->assertStringContainsString('href="'.e(route('staff.department-files.index', ['lang' => $locale])).'"', $html, 'Administrative files stay their own entry.');
        $this->assertLessThan(strpos($html, 'week-v1.pdf'), strpos($html, 'week-v2.pdf'), 'The newest upload for a period comes first.');
    }

    #[DataProvider('locales')]
    public function test_owner_page_has_the_same_filter_and_history_without_upload_and_an_explicit_finance_menu_item(string $locale): void
    {
        app()->setLocale($locale);
        $owner = (object) ['display_name_ar' => 'مالك', 'display_name_en' => 'Owner', 'account_code' => 'O-1'];
        $html = view('owner.finance-reports', OwnerController::presentation($locale, $owner, 'finance-reports') + [
            'errors' => new ViewErrorBag, 'pageTitle' => 'x', 'languageUrl' => '/x',
        ] + $this->lists(['type' => 'monthly', 'date' => '2026-10-09']))->render();
        $this->assertStringNotContainsString('enctype="multipart/form-data"', $html);
        $this->assertStringNotContainsString(route('staff.finance-reports.store'), $html);
        $this->assertStringContainsString('action="'.route('owner.finance-reports.index').'"', $html);
        $this->assertStringContainsString(e(__('finance_reports.filter_period', ['period' => __('finance_reports.periods.monthly', ['month' => '2026-10'])])), $html);
        $this->assertStringContainsString(route('owner.finance-reports.download', ['id' => 10, 'lang' => $locale]), $html);
        $this->assertStringNotContainsString('/staff/finance/reports', $html);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $menu = new DOMXPath($document);
        $financeGroup = '//*[@id="layout-menu"]//li[@data-owner-nav-group="finance"]';
        $this->assertSame(1.0, $menu->evaluate('count('.$financeGroup.'/button[@aria-expanded="true"])'));
        $reportLink = $financeGroup.'//a[@aria-current="page" and @href="'.route('owner.finance-reports.index', ['lang' => $locale]).'"]';
        $this->assertSame(__('finance_daily.menu'), $menu->evaluate('normalize-space('.$reportLink.')'));
    }
}
