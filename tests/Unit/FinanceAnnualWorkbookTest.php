<?php

namespace Tests\Unit;

use App\DepartmentFiles\DepartmentFileIntake;
use App\Finance\FinanceAnnualSampleWorkbook as Sample;
use App\Finance\FinanceDailyReportWorkbook;
use Tests\TestCase;
use ZipArchive;

/**
 * FIN-ANNUAL-WORKBOOK day-row contract on the synthetic annual template only: the template's own dates prove where each day
 * is, one workbook answers for two dates from independent rows, each account opens from its own previous closing in its own
 * currency, revenue is read with the day before as its source date, a missing opening stays a blank (never zero) and a moved,
 * sorted or stale workbook withholds the figures. The year rollover reads the next workbook's carried opening.
 */
class FinanceAnnualWorkbookTest extends TestCase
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

    private function book(int $year, array $data = [], array $options = []): string
    {
        $path = $this->paths[] = (string) tempnam(sys_get_temp_dir(), 'fan-test-');
        file_put_contents($path, Sample::bytes($year, $data, $options));

        return $path;
    }

    private function carry(string $amount = '1000'): array
    {
        return array_fill_keys(array_keys(Sample::ACCOUNTS), $amount);
    }

    private function approved(int $year = 2027): array
    {
        $annual = (new FinanceDailyReportWorkbook)->annual($this->book($year), $year);
        $this->assertNull($annual['refusal']);
        $this->assertSame([], $annual['problems']);

        return $annual['cells'];
    }

    private function figures(string $path, string $date, ?array $approved = null): array
    {
        $result = (new FinanceDailyReportWorkbook)->readDay($path, $approved ?? $this->approved((int) substr($date, 0, 4)), $date);
        $this->assertSame('values', $result['outcome'], json_encode($result));

        return $result['values'];
    }

    public function test_the_synthetic_template_passes_intake_and_proves_every_day_row_of_its_year(): void
    {
        $path = $this->book(2027);
        $this->assertNotNull(app(DepartmentFileIntake::class)->inspectPath($path, 'annual.xlsx', DepartmentFileIntake::XLSX));
        $annual = (new FinanceDailyReportWorkbook)->annual($path, 2027);
        $this->assertSame([Sample::SUMMARY, Sample::DAY_ROW], [$annual['sheet'], $annual['row']]);
        $this->assertSame(['sheet' => Sample::SUMMARY, 'cell' => 'A5'], $annual['cells']['CRM_REPORT_DATE']);
        $this->assertSame(['sheet' => Sample::SUMMARY, 'cell' => 'C5'], $annual['cells']['CRM_REVENUE_DATE']);
        foreach (['CRM_CASH_USD', 'CRM_CASH_SYP', 'CRM_CASH_IQD', 'CRM_CASH_AED', 'CRM_BANK_USD', 'CRM_BANK_AED', 'CRM_PROFIT_USD', 'CRM_REVENUE_IQD'] as $name) {
            $this->assertArrayHasKey($name, $annual['cells']);
        }

        $this->assertSame('day_date_mismatch:2026-01-01', (new FinanceDailyReportWorkbook)->annual($path, 2026)['refusal'], 'A template is for its own year only.');
        $leap = (new FinanceDailyReportWorkbook)->annual($this->book(2028), 2028);
        $this->assertNull($leap['refusal'], 'February 29 is a row of a leap year.');
        $this->assertSame(Sample::DAY_ROW + 365, Sample::row('2028-12-31'));

        // A day row holding another date, a missing date name or a contract name off the day row is refused.
        $sorted = $this->book(2027, [], ['overrides' => [Sample::SUMMARY => ['A100' => ['v' => '1', 's' => 1]]]]);
        $this->assertStringStartsWith('day_date_mismatch:', (string) (new FinanceDailyReportWorkbook)->annual($sorted, 2027)['refusal']);
        $names = Sample::names();
        unset($names['CRM_REPORT_DATE']);
        $this->assertSame('date_name_missing', (new FinanceDailyReportWorkbook)->annual($this->book(2027, [], ['names' => $names]), 2027)['refusal']);
        $this->assertSame('off_day_row:CRM_PROFIT_USD', (new FinanceDailyReportWorkbook)->annual($this->book(2027, [], ['names' => ['CRM_PROFIT_USD' => "'".Sample::SUMMARY."'!\$L\$6"] + Sample::names()]), 2027)['refusal']);
        $this->assertSame('stale_cache', (new FinanceDailyReportWorkbook)->annual($this->book(2027, [], ['fullCalcOnLoad' => true]), 2027)['refusal']);
    }

    public function test_one_workbook_answers_two_dates_from_independent_rows_with_prior_day_openings(): void
    {
        $path = $this->book(2027, ['carry' => $this->carry(), 'movements' => [
            ['2027-03-04', 'HOMS_CASH_USD', Sample::RECEIPT, '200'],
            ['2027-03-05', 'HOMS_CASH_USD', Sample::PAYMENT, '50.25'],
            ['2027-03-05', 'HOMS_SAVING_USD', Sample::RECEIPT, '10'],
            ['2027-03-05', 'ERBIL_CASH_IQD', Sample::RECEIPT, '25000'],
            ['2027-03-05', 'USDT_WALLET', Sample::RECEIPT, '99.5'],
        ]]);
        $approved = $this->approved();
        $fourth = $this->figures($path, '2027-03-04', $approved);
        $fifth = $this->figures($path, '2027-03-05', $approved);
        $sixth = $this->figures($path, '2027-03-06', $approved);

        // Four USD cash boxes (Homs regular and Saving included) opened at 1000 each; the 4th's receipt closes the 4th at 4200.
        $this->assertSame(['state' => 'ok', 'value' => '4200.00'], $fourth['cash']['USD']);
        // The 5th opens from the 4th's closing per box, then its own movements: 4200 - 50.25 + 10.
        $this->assertSame(['state' => 'ok', 'value' => '4159.75'], $fifth['cash']['USD']);
        $this->assertSame(['state' => 'ok', 'value' => '4159.75'], $sixth['cash']['USD'], 'A day without movements carries the closing forward.');
        // Currencies never mix: the IQD receipt changes only IQD; SYP has two boxes, AED one.
        $this->assertSame(['state' => 'ok', 'value' => '26000.00'], $fifth['cash']['IQD']);
        $this->assertSame(['state' => 'ok', 'value' => '1000.00'], $fourth['cash']['IQD']);
        $this->assertSame(['state' => 'ok', 'value' => '2000.00'], $fifth['cash']['SYP']);
        $this->assertSame(['state' => 'ok', 'value' => '1000.00'], $fifth['cash']['AED']);
        // Bank USD is the USD account plus the USDT wallet at its USD value, counted once.
        $this->assertSame(['state' => 'ok', 'value' => '2000.00'], $fourth['bank']['USD']);
        $this->assertSame(['state' => 'ok', 'value' => '2099.50'], $fifth['bank']['USD']);
        $this->assertSame(['state' => 'ok', 'value' => '1000.00'], $fifth['bank']['SYP']);
    }

    public function test_revenue_is_the_day_before_and_separate_from_profit_and_cash(): void
    {
        $path = $this->book(2027, ['carry' => $this->carry(), 'carry_revenue' => ['USD' => '321'],
            'revenue' => ['2027-03-04' => ['USD' => '780.5', 'SYP' => '150000']], 'profit' => ['2027-03-05' => '-42.5']]);
        $approved = $this->approved();
        $fifth = $this->figures($path, '2027-03-05', $approved);
        $this->assertSame(['state' => 'ok', 'value' => '780.50'], $fifth['revenue']['USD'], 'The report of the 5th shows the revenue dated the 4th.');
        $this->assertSame(['state' => 'ok', 'value' => '150000.00'], $fifth['revenue']['SYP']);
        $this->assertSame('not_numeric', $fifth['revenue']['AED']['state'], 'Revenue not entered is a blank, never zero.');
        $this->assertSame(['state' => 'ok', 'value' => '-42.50'], $fifth['profit']['USD']);
        $this->assertSame(['state' => 'ok', 'value' => '4000.00'], $fifth['cash']['USD'], 'Revenue is not a cash movement.');
        $this->assertSame('not_numeric', $this->figures($path, '2027-03-04', $approved)['revenue']['USD']['state'], 'The 4th shows the 3rd\'s revenue, not its own.');
        $this->assertSame(['state' => 'ok', 'value' => '321.00'], $this->figures($path, '2027-01-01', $approved)['revenue']['USD'], 'January 1 shows the carried December 31 revenue.');

        // A revenue date that is not the day before withholds the day's figures.
        $moved = $this->book(2027, ['carry' => $this->carry()], ['overrides' => [Sample::SUMMARY => ['C68' => ['f' => 'A68', 'v' => '46451', 's' => 1]]]]);
        $this->assertSame(['outcome' => 'unavailable', 'reason' => 'revenue_date_mismatch'], (new FinanceDailyReportWorkbook)->readDay($moved, $approved, '2027-03-05'));
    }

    public function test_a_missing_prior_closing_stays_blank_in_its_currency_only(): void
    {
        $carry = $this->carry();
        unset($carry['UAE_CASH_USD']);
        $carry['BANK_AED'] = '';
        $path = $this->book(2027, ['carry' => $carry, 'movements' => [['2027-06-01', 'UAE_CASH_USD', Sample::RECEIPT, '500']]]);
        $approved = $this->approved();
        foreach (['2027-01-01', '2027-06-01', '2027-12-31'] as $date) {
            $values = $this->figures($path, $date, $approved);
            $this->assertSame(['state' => 'not_numeric'], $values['cash']['USD'], 'No invented opening: '.$date);
            $this->assertSame(['state' => 'not_numeric'], $values['bank']['AED']);
            $this->assertSame(['state' => 'ok', 'value' => '2000.00'], $values['cash']['SYP']);
        }
    }

    public function test_a_shifted_or_moved_row_is_never_read_as_another_day(): void
    {
        $approved = $this->approved();
        // The 5th's row holds another date (for example after sorting): its figures are withheld.
        $sorted = $this->book(2027, ['carry' => $this->carry()], ['overrides' => [Sample::SUMMARY => ['A68' => ['v' => '46450', 's' => 1]]]]);
        $this->assertSame(['outcome' => 'unavailable', 'reason' => 'date_mismatch'], (new FinanceDailyReportWorkbook)->readDay($sorted, $approved, '2027-03-05'));
        $this->assertSame('values', (new FinanceDailyReportWorkbook)->readDay($sorted, $approved, '2027-03-06')['outcome'], 'Other rows stay readable.');

        // A name moved to another column would read another currency on the right row: refused for that figure.
        $moved = $this->book(2027, ['carry' => $this->carry()], ['names' => ['CRM_CASH_USD' => "'".Sample::SUMMARY."'!\$E\$5"] + Sample::names()]);
        $values = $this->figures($moved, '2027-03-05', $approved);
        $this->assertSame(['state' => 'mapping_changed'], $values['cash']['USD']);
        $this->assertSame('ok', $values['cash']['SYP']['state']);

        // Without an approved date name there is no day identity at all.
        $withoutDate = $approved;
        unset($withoutDate['CRM_REPORT_DATE']);
        $this->assertSame(['outcome' => 'unavailable', 'reason' => 'date_unreadable'], (new FinanceDailyReportWorkbook)->readDay($moved, $withoutDate, '2027-03-05'));
        $this->assertSame(['outcome' => 'unavailable', 'reason' => 'stale_cache'],
            (new FinanceDailyReportWorkbook)->readDay($this->book(2027, [], ['fullCalcOnLoad' => true]), $approved, '2027-03-05'));
    }

    public function test_year_rollover_carries_each_account_and_currency_into_january_first(): void
    {
        $closing = $this->book(2026, ['carry' => $this->carry('500'), 'movements' => [
            ['2026-12-31', 'HOMS_CASH_SYP', Sample::RECEIPT, '7500'], ['2026-12-31', 'UAE_CASH_AED', Sample::PAYMENT, '120'],
        ]]);
        $december = $this->figures($closing, '2026-12-31', $this->approved(2026));
        $this->assertSame(['state' => 'ok', 'value' => '8500.00'], $december['cash']['SYP']);

        // Finance enters the December 31 closing of each account in the next workbook's carry-forward sheet.
        $carry = $this->carry('500');
        $carry['HOMS_CASH_SYP'] = '8000';
        $carry['UAE_CASH_AED'] = '380';
        $january = $this->figures($this->book(2027, ['carry' => $carry]), '2027-01-01', $this->approved(2027));
        foreach (['cash', 'bank'] as $metric) {
            foreach (['USD', 'SYP', 'IQD', 'AED'] as $currency) {
                $this->assertSame($december[$metric][$currency], $january[$metric][$currency], "$metric $currency carries over unchanged");
            }
        }
    }
}
