<?php

namespace Tests\Unit;

use App\Attendance\WorkDate;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AttendanceWorkDateTest extends TestCase
{
    public static function instants(): array
    {
        return [
            'last microsecond before 06:00' => ['2026-11-02 02:59:59.999999', '2026-11-01'],
            'exactly 06:00' => ['2026-11-02 03:00:00', '2026-11-02'],
            'local midnight stays on previous day' => ['2026-11-01 21:00:00', '2026-11-01'],
            'month boundary' => ['2026-04-01 02:00:00', '2026-03-31'],
            'year boundary' => ['2027-01-01 02:59:00', '2026-12-31'],
            'early leap day' => ['2028-02-29 02:00:00', '2028-02-28'],
            'early day after leap day' => ['2028-03-01 02:00:00', '2028-02-29'],
            // Winter 2021 was UTC+2: a fixed +03:00 would wrongly move these two instants.
            'historical winter before 06:00' => ['2021-01-15 03:30:00', '2021-01-14'],
            'historical winter 06:00' => ['2021-01-15 04:00:00', '2021-01-15'],
        ];
    }

    #[DataProvider('instants')]
    public function test_server_instant_is_attributed_to_the_damascus_work_date(string $utc, string $workDate): void
    {
        $this->assertSame($workDate, WorkDate::of(new DateTimeImmutable($utc, new DateTimeZone('UTC'))));
    }

    public function test_attribution_depends_on_the_instant_not_on_the_input_timezone(): void
    {
        $this->assertSame('2026-11-01', WorkDate::of(new DateTimeImmutable('2026-11-02 07:59:59.999999', new DateTimeZone('+05:00'))));
    }

    public static function windows(): array
    {
        return [
            'regular day' => ['2026-11-01', '2026-11-01 03:00:00', '2026-11-02 03:00:00'],
            'year end' => ['2026-12-31', '2026-12-31 03:00:00', '2027-01-01 03:00:00'],
            'before leap day' => ['2028-02-28', '2028-02-28 03:00:00', '2028-02-29 03:00:00'],
            'leap day' => ['2028-02-29', '2028-02-29 03:00:00', '2028-03-01 03:00:00'],
            'historical winter' => ['2021-01-15', '2021-01-15 04:00:00', '2021-01-16 04:00:00'],
            // Daylight saving began at local midnight on 2021-03-26, so this work date lasted 23 hours.
            'historical daylight saving start' => ['2021-03-25', '2021-03-25 04:00:00', '2021-03-26 03:00:00'],
            'historical daylight saving end' => ['2021-10-28', '2021-10-28 03:00:00', '2021-10-29 04:00:00'],
        ];
    }

    #[DataProvider('windows')]
    public function test_work_date_window_runs_from_local_06_00_until_06_00_of_the_next_civil_day(string $workDate, string $start, string $end): void
    {
        [$from, $until] = WorkDate::bounds($workDate);
        $this->assertSame([$start.'.000000', $end.'.000000', 'UTC', 'UTC'],
            [$from->format('Y-m-d H:i:s.u'), $until->format('Y-m-d H:i:s.u'), $from->getTimezone()->getName(), $until->getTimezone()->getName()]);
        $this->assertSame($workDate, WorkDate::of($from));
        $this->assertSame($workDate, WorkDate::of($until->modify('-1 microsecond')));
        $this->assertNotSame($workDate, WorkDate::of($until));
    }

    public static function malformedDates(): array
    {
        return ['empty' => [''], 'rollover' => ['2026-02-29'], 'unpadded' => ['2026-1-01'], 'month 13' => ['2026-13-01'],
            'zero year' => ['0000-01-01'], 'with time' => ['2026-11-01 06:00'], 'trailing bytes' => ['2026-11-01'."\0"],
            'trailing newline' => ["2026-11-01\n"], 'end outside database range' => ['9999-12-31']];
    }

    #[DataProvider('malformedDates')]
    public function test_malformed_work_date_is_rejected(string $workDate): void
    {
        $this->expectException(InvalidArgumentException::class);
        WorkDate::bounds($workDate);
    }
}
