<?php

namespace Tests\Unit;

use App\DepartmentFiles\DepartmentFileIntake;
use App\Finance\FinanceDailyReports;
use App\Finance\FinanceDailyReportWorkbook;
use Tests\Support\SyntheticFinanceWorkbook as Book;
use Tests\TestCase;
use ZipArchive;

/**
 * FIN-DAILY-REPORT metric-cell contract on synthetic workbooks only: cached formula results are read as stored, and an error,
 * a missing cache, an empty or text cell, a moved or missing name, a stale-cache workbook, a date mismatch, an external link and
 * a DTD never become a figure, let alone zero. Same-currency differences are exact to the cent.
 */
class FinanceDailyReportWorkbookTest extends TestCase
{
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is required for workbooks.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function book(array $cells, array $names, array $options = []): string
    {
        return $this->paths[] = Book::path($cells, $names, $options);
    }

    private function approved(): array
    {
        $mapping = (new FinanceDailyReportWorkbook)->mapping($this->book(Book::cells(), Book::contractNames()));
        $this->assertNull($mapping['refusal']);
        $this->assertSame([], $mapping['problems']);

        return $mapping['cells'];
    }

    public function test_mapping_resolves_named_single_cells_including_quoted_arabic_and_leading_space_sheets(): void
    {
        $cells = $this->approved();
        $this->assertSame(['sheet' => Book::SUMMARY, 'cell' => 'C60'], $cells['CRM_PROFIT_USD']);
        $this->assertArrayNotHasKey('CRM_PROFIT_LOCAL', $cells, 'A currency the workbook does not name is simply absent.');

        $argo = (new FinanceDailyReportWorkbook)->mapping($this->book([' ARGO' => ['G48' => ['v' => '1']]], ['CRM_CASH_USD' => "' ARGO'!\$G\$48"]));
        $this->assertSame(['sheet' => ' ARGO', 'cell' => 'G48'], $argo['cells']['CRM_CASH_USD']);

        $bad = (new FinanceDailyReportWorkbook)->mapping($this->book([], [
            'CRM_CASH_USD' => "'".Book::SUMMARY."'!\$E\$6:\$E\$18", 'CRM_BANK_USD' => '#REF!', 'CRM_PROFIT_USD' => "'لا توجد'!\$C\$60",
            'CRM_BANK_LOCAL' => '[1]Sheet!$A$1', 'CRM_CASH_LOCAL' => "'".Book::SUMMARY."'!\$E\$6,'".Book::SUMMARY."'!\$H\$6",
        ]));
        $this->assertSame(['CRM_CASH_USD' => 'name_invalid', 'CRM_CASH_LOCAL' => 'name_invalid', 'CRM_BANK_USD' => 'name_invalid', 'CRM_BANK_LOCAL' => 'name_invalid',
            'CRM_PROFIT_USD' => 'sheet_missing'], $bad['problems']);
        $this->assertSame([], $bad['cells']);
    }

    public function test_cached_results_are_read_per_currency_without_adding_or_converting(): void
    {
        $cells = Book::cells('1500.255', '2750000', '9800.5', '125000000', '-640.75');
        $cells[Book::SUMMARY] += ['I6' => ['v' => '50000'], 'J6' => ['v' => '367.25']];
        $names = Book::contractNames();
        unset($names['CRM_CASH_LOCAL']);
        $names += [
            'CRM_CASH_SYP' => "'".Book::SUMMARY."'!\$H\$6",
            'CRM_CASH_IQD' => "'".Book::SUMMARY."'!\$I\$6",
            'CRM_CASH_AED' => "'".Book::SUMMARY."'!\$J\$6",
        ];
        $workbook = new FinanceDailyReportWorkbook;
        $path = $this->book($cells, $names);
        $result = $workbook->read($path, $workbook->mapping($path)['cells'], '2026-12-05');

        $this->assertSame('values', $result['outcome']);
        $this->assertSame([
            'cash' => [
                'USD' => ['state' => 'ok', 'value' => '1500.26'],
                'SYP' => ['state' => 'ok', 'value' => '2750000.00'],
                'IQD' => ['state' => 'ok', 'value' => '50000.00'],
                'AED' => ['state' => 'ok', 'value' => '367.25'],
            ],
            'bank' => ['USD' => ['state' => 'ok', 'value' => '9800.50'], 'LOCAL' => ['state' => 'ok', 'value' => '125000000.00']],
            'profit' => ['USD' => ['state' => 'ok', 'value' => '-640.75']],
        ], $result['values']);
    }

    public function test_errors_missing_caches_text_and_empty_cells_are_never_figures(): void
    {
        $cells = [Book::SUMMARY => [
            'E6' => ['f' => "' ARGO'!E48", 't' => 'e', 'v' => '#REF!'],
            'H6' => ['f' => 'SUM(H2:H5)'],
            'E19' => ['t' => 'str', 'f' => 'TEXT(E20,"0")', 'v' => '9800'],
            'C60' => ['f' => 'SUM(C56:C59)', 'v' => '640.75'],
        ]];
        $result = (new FinanceDailyReportWorkbook)->read($this->book($cells, Book::contractNames()), $this->approved(), '2026-12-05');

        $this->assertSame('values', $result['outcome']);
        $this->assertSame(['state' => 'formula_error'], $result['values']['cash']['USD']);
        $this->assertSame(['state' => 'missing_cache'], $result['values']['cash']['LOCAL']);
        $this->assertSame(['state' => 'not_numeric'], $result['values']['bank']['USD']);
        $this->assertSame(['state' => 'empty'], $result['values']['bank']['LOCAL'], 'An absent cell is empty, never zero.');
        $this->assertSame(['state' => 'ok', 'value' => '640.75'], $result['values']['profit']['USD']);
    }

    public function test_a_missing_or_moved_name_withholds_only_that_figure(): void
    {
        $names = Book::contractNames();
        unset($names['CRM_BANK_USD']);
        $names['CRM_CASH_USD'] = "' ARGO'!\$E\$6";
        $result = (new FinanceDailyReportWorkbook)->read($this->book(Book::cells(), $names), $this->approved(), '2026-12-05');

        $this->assertSame(['state' => 'mapping_changed'], $result['values']['cash']['USD']);
        $this->assertSame(['state' => 'name_missing'], $result['values']['bank']['USD']);
        $this->assertSame('ok', $result['values']['cash']['LOCAL']['state']);
    }

    public function test_workbook_level_refusals_withhold_every_figure(): void
    {
        $workbook = new FinanceDailyReportWorkbook;
        $approved = $this->approved();
        $read = fn (array $options, array $names = []): array => $workbook->read($this->book(Book::cells(), $names + Book::contractNames(), $options), $approved + ($names === [] ? [] : ['CRM_REPORT_DATE' => ['sheet' => Book::SUMMARY, 'cell' => 'A1']]), '2026-12-05');

        $this->assertSame(['outcome' => 'unavailable', 'reason' => 'stale_cache'], $read(['fullCalcOnLoad' => true]));
        $this->assertSame(['outcome' => 'unavailable', 'reason' => 'external_links'], $read(['extra' => ['xl/externalLinks/externalLink1.xml' => '<externalLink/>']]));
        $this->assertSame(['outcome' => 'unavailable', 'reason' => 'unsafe_xml'], $read(['doctype' => '<!DOCTYPE workbook [<!ENTITY x "y">]>']));
        $this->assertSame(['outcome' => 'unavailable', 'reason' => 'unreadable'], $workbook->read($this->paths[] = $this->garbage(), $approved, '2026-12-05'));

        // The workbook's own date, when approved, must be the report's day (46361 is 2026-12-05 in the 1900 date system).
        $dated = fn (string $serial, bool $date1904 = false): array => $workbook->read($this->book(array_merge_recursive(Book::cells(), [Book::SUMMARY => ['A1' => ['v' => $serial]]]),
            Book::contractNames() + ['CRM_REPORT_DATE' => "'".Book::SUMMARY."'!\$A\$1"], ['date1904' => $date1904]),
            $approved + ['CRM_REPORT_DATE' => ['sheet' => Book::SUMMARY, 'cell' => 'A1']], '2026-12-05');
        $this->assertSame('values', $dated('46361')['outcome']);
        $this->assertSame('values', $dated('44899', true)['outcome']);
        $this->assertSame(['outcome' => 'unavailable', 'reason' => 'date_mismatch'], $dated('46032'));
    }

    public function test_the_synthetic_workbook_passes_the_administrative_xlsx_intake(): void
    {
        $path = $this->book(Book::cells(), Book::contractNames());
        $this->assertNotNull(app(DepartmentFileIntake::class)->inspectPath($path, 'report.xlsx', DepartmentFileIntake::XLSX));
    }

    public function test_differences_are_exact_in_the_same_currency(): void
    {
        $this->assertSame('+0.10', FinanceDailyReports::difference('0.30', '0.20'));
        $this->assertSame('-1250000.50', FinanceDailyReports::difference('123750000.00', '125000000.50'));
        $this->assertSame('0.00', FinanceDailyReports::difference('-5.00', '-5.00'));
        $this->assertSame('+10.05', FinanceDailyReports::difference('5.00', '-5.05'));
    }

    private function garbage(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fdr-bad-');
        file_put_contents($path, 'not a zip');

        return $path;
    }
}
