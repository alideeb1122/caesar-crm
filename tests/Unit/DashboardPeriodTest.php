<?php

namespace Tests\Unit;

use App\Dashboards\DashboardPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DashboardPeriodTest extends TestCase
{
    /** 2026-10-01 00:30 in Damascus (UTC+3), still 2026-09-30 in UTC. */
    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-09-30 21:30:00', 'UTC');
    }

    public function test_default_is_the_damascus_today_against_yesterday_with_utc_bounds(): void
    {
        $period = DashboardPeriod::fromQuery([], self::now());

        $this->assertSame('today', $period->key);
        $this->assertSame(['from' => '2026-10-01', 'to' => '2026-10-01', 'days' => 1,
            'from_utc' => '2026-09-30 21:00:00.000000', 'until_utc' => '2026-10-01 21:00:00.000000'], $period->toArray());
        $this->assertSame(['from' => '2026-09-30', 'to' => '2026-09-30', 'days' => 1,
            'from_utc' => '2026-09-29 21:00:00.000000', 'until_utc' => '2026-09-30 21:00:00.000000'], $period->comparison()->toArray());
    }

    public function test_week_month_and_custom_compare_the_preceding_equal_number_of_days(): void
    {
        $week = DashboardPeriod::fromQuery(['period' => 'week'], self::now());
        $this->assertSame(['2026-09-25', '2026-10-01', 7], [$week->toArray()['from'], $week->toArray()['to'], $week->days()]);
        $this->assertSame(['2026-09-18', '2026-09-24', 7], [$week->comparison()->toArray()['from'], $week->comparison()->toArray()['to'], $week->comparison()->days()]);

        $month = DashboardPeriod::fromQuery(['period' => 'month'], CarbonImmutable::parse('2026-10-15 09:00:00', 'UTC'));
        $this->assertSame(['2026-10-01', '2026-10-15', 15], [$month->toArray()['from'], $month->toArray()['to'], $month->days()]);
        $this->assertSame(['2026-09-16', '2026-09-30', 15], [$month->comparison()->toArray()['from'], $month->comparison()->toArray()['to'], $month->comparison()->days()]);

        $custom = DashboardPeriod::fromQuery(['period' => 'custom', 'from' => '2024-02-28', 'to' => '2024-03-01'], self::now());
        $this->assertSame(3, $custom->days());
        $this->assertSame(['2024-02-25', '2024-02-27'], [$custom->comparison()->toArray()['from'], $custom->comparison()->toArray()['to']]);
    }

    public function test_a_full_366_day_range_and_today_as_end_are_accepted(): void
    {
        $period = DashboardPeriod::fromQuery(['period' => 'custom', 'from' => '2025-10-01', 'to' => '2026-10-01'], self::now());

        $this->assertSame(366, $period->days());
        $this->assertSame(366, $period->comparison()->days());
        $this->assertSame('2026-10-01 21:00:00.000000', $period->toArray()['until_utc']);
    }

    public function test_bounds_follow_the_iana_offset_of_each_day(): void
    {
        // Damascus was UTC+2 in winter before its 2022 change to permanent UTC+3; the zone database decides each boundary.
        $period = DashboardPeriod::fromQuery(['period' => 'custom', 'from' => '2020-01-15', 'to' => '2020-07-15'], self::now());

        $this->assertSame('2020-01-14 22:00:00.000000', $period->toArray()['from_utc']);
        $this->assertSame('2020-07-15 21:00:00.000000', $period->toArray()['until_utc']);
        $this->assertSame(183, $period->days());
    }

    public static function invalid(): array
    {
        return [
            'unknown key' => [['period' => 'today', 'department' => 'VISA'], 'department'],
            'unknown period' => [['period' => 'year'], 'period'],
            'array period' => [['period' => ['today']], 'period'],
            'dates without custom' => [['period' => 'week', 'from' => '2026-09-01'], 'from'],
            'missing to' => [['period' => 'custom', 'from' => '2026-09-01'], 'to'],
            'impossible date' => [['period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-03-01'], 'from'],
            'non leap day' => [['period' => 'custom', 'from' => '2025-02-29', 'to' => '2025-03-01'], 'from'],
            'loose shape' => [['period' => 'custom', 'from' => '2026-9-01', 'to' => '2026-09-02'], 'from'],
            'trailing newline' => [['period' => 'custom', 'from' => "2026-09-01\n", 'to' => '2026-09-02'], 'from'],
            'integer date' => [['period' => 'custom', 'from' => 20260901, 'to' => '2026-09-02'], 'from'],
            'reversed' => [['period' => 'custom', 'from' => '2026-09-03', 'to' => '2026-09-02'], 'from'],
            'future end' => [['period' => 'custom', 'from' => '2026-09-01', 'to' => '2026-10-02'], 'to'],
            'far future end' => [['period' => 'custom', 'from' => '2026-09-01', 'to' => '9999-12-31'], 'to'],
            'too long' => [['period' => 'custom', 'from' => '2025-09-30', 'to' => '2026-10-01'], 'from'],
            'before minimum' => [['period' => 'custom', 'from' => '1999-12-31', 'to' => '2000-01-01'], 'from'],
            'comparison before minimum' => [['period' => 'custom', 'from' => '2000-01-01', 'to' => '2000-01-02'], 'from'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_invalid_queries_are_rejected_on_their_field(array $query, string $field): void
    {
        try {
            DashboardPeriod::fromQuery($query, self::now());
            $this->fail('An invalid period must be rejected.');
        } catch (ValidationException $error) {
            $this->assertSame([$field], array_keys($error->errors()));
        }
    }
}
