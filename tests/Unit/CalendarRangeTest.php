<?php

namespace Tests\Unit;

use App\Calendar\CalendarRange;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CalendarRangeTest extends TestCase
{
    public function test_six_week_month_window_is_converted_from_damascus_midnight_not_utc_midnight(): void
    {
        $this->assertSame(['from_date' => '2026-10-26', 'until_date' => '2026-12-07',
            'from_utc' => '2026-10-25 21:00:00', 'until_utc' => '2026-12-06 21:00:00'], CalendarRange::normalize('2026-10-26', '2026-12-07'));
    }

    public static function invalidRanges(): array
    {
        return ['empty' => ['', '2026-11-01'], 'rollover' => ['2026-02-29', '2026-03-01'], 'reverse' => ['2026-11-02', '2026-11-01'],
            'zero' => ['2026-11-01', '2026-11-01'], 'over 42 days' => ['2026-10-26', '2026-12-08'],
            'trailing bytes' => ['2026-11-01'."\0", '2026-11-02'], 'zero year' => ['0000-01-01', '0000-01-02']];
    }

    #[DataProvider('invalidRanges')]
    public function test_invalid_feed_window_is_rejected_instead_of_fetching_unbounded_events(string $from, string $until): void
    {
        $this->expectException(ValidationException::class);
        CalendarRange::normalize($from, $until);
    }
}
