<?php

namespace Tests\Unit;

use App\Finance\FinanceReportPeriod;
use App\Finance\FinanceReports;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** FIN-REPORTS period normalization and list filters, without a database. */
class FinanceReportPeriodTest extends TestCase
{
    public static function weeks(): array
    {
        // 2026-11-14 is a Saturday and 2026-11-20 a Friday; the week also spans month and year ends.
        return [
            'saturday' => ['2026-11-14', '2026-11-14', '2026-11-20'], 'wednesday' => ['2026-11-18', '2026-11-14', '2026-11-20'],
            'friday' => ['2026-11-20', '2026-11-14', '2026-11-20'], 'next saturday' => ['2026-11-21', '2026-11-21', '2026-11-27'],
            'across a month' => ['2026-12-01', '2026-11-28', '2026-12-04'], 'across a year' => ['2027-01-01', '2026-12-26', '2027-01-01'],
            'leap february' => ['2028-02-29', '2028-02-26', '2028-03-03'],
        ];
    }

    #[DataProvider('weeks')]
    public function test_a_weekly_period_is_the_saturday_to_friday_week_containing_the_day(string $day, string $start, string $end): void
    {
        $this->assertSame(['start' => $start, 'end' => $end], FinanceReportPeriod::normalize('weekly', $day));
        $this->assertSame('6', (new DateTimeImmutable($start))->format('w'), 'Every week starts on Saturday.');
    }

    public function test_daily_and_monthly_periods_and_invalid_values(): void
    {
        $this->assertSame(['start' => '2026-11-18', 'end' => '2026-11-18'], FinanceReportPeriod::normalize('daily', '2026-11-18'));
        $this->assertSame(['start' => '2026-02-01', 'end' => '2026-02-28'], FinanceReportPeriod::normalize('monthly', '2026-02'));
        $this->assertSame(['start' => '2028-02-01', 'end' => '2028-02-29'], FinanceReportPeriod::normalize('monthly', '2028-02-17'));
        $this->assertSame(['start' => '2026-12-01', 'end' => '2026-12-31'], FinanceReportPeriod::normalize('monthly', '2026-12'));
        foreach ([['daily', '2026-02-30'], ['daily', '2026-11'], ['daily', '18-11-2026'], ['weekly', ''], ['monthly', '2026-13'], ['monthly', '1999-12'],
            ['daily', '1999-12-31'], ['hourly', '2026-11-18'], ['daily', ['2026-11-18']], ['daily', "2026-11-18\n"], ['daily', null]] as [$type, $value]) {
            $this->assertNull(FinanceReportPeriod::normalize($type, $value), json_encode([$type, $value]));
        }
        // 21:30 UTC on the 19th is already the 20th in Damascus (UTC+3).
        $this->assertSame('2026-11-20', FinanceReportPeriod::today(new DateTimeImmutable('2026-11-19 21:30:00', new DateTimeZone('UTC'))));
    }

    public function test_filters_keep_known_values_normalize_a_typed_date_and_flag_the_rest(): void
    {
        $filters = FinanceReports::filters(['type' => 'weekly', 'date' => '2026-11-18', 'page' => '2']);
        $this->assertSame(['type' => 'weekly', 'date' => '2026-11-18', 'period' => ['start' => '2026-11-14', 'end' => '2026-11-20'], 'page' => 2, 'invalid' => false], $filters);
        $this->assertSame(['type' => 'weekly', 'date' => '2026-11-18'], FinanceReports::context($filters));
        $this->assertNull(FinanceReports::filters(['date' => '2026-11-18'])['period'], 'Without a type the filter is the covering date itself.');
        foreach ([['type' => 'yearly'], ['type' => ['daily']], ['date' => '2026-02-30'], ['date' => '2026-11']] as $bad) {
            $this->assertTrue(FinanceReports::filters($bad)['invalid'], json_encode($bad));
        }
        $this->assertSame(1, FinanceReports::filters(['page' => '0'])['page']);
    }
}
