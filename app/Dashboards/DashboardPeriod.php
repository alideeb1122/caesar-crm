<?php

namespace App\Dashboards;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * The validated period of an executive summary and its comparison period (D-096, D-101): pure, no database.
 * Request, ticket, ground and finance days are Damascus civil days [00:00, next 00:00) (D-044), converted to UTC through the
 * IANA zone so every boundary stays correct across any offset change. The comparison is always the immediately preceding
 * run of the same number of inclusive days.
 *
 * Query keys: period (today|week|month|custom, default today), from and to (Y-m-d, custom only). today compares with
 * yesterday; week is the seven days ending today; month is the current calendar month to today; custom is at most
 * MAX_DAYS days, never after today and never before MIN_DATE. Any other key, shape or value is rejected, never ignored.
 */
final class DashboardPeriod
{
    public const TIMEZONE = 'Asia/Damascus';

    public const PERIODS = ['today', 'week', 'month', 'custom'];

    public const MAX_DAYS = 366;

    /** A lower sanity bound: the comparison of a custom range never reaches before it. */
    public const MIN_DATE = '2000-01-01';

    private const DATE = '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D';

    private function __construct(
        public readonly string $key,
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
    ) {}

    /**
     * @param  array<array-key, mixed>  $query  only period/from/to, plus the caller's own extra keys already removed
     * @param  CarbonImmutable  $now  the current instant, any zone
     *
     * @throws ValidationException
     */
    public static function fromQuery(array $query, CarbonImmutable $now): self
    {
        $unknown = array_diff(array_map('strval', array_keys($query)), ['period', 'from', 'to']);
        if ($unknown !== []) {
            self::reject(array_values($unknown)[0]);
        }
        $key = $query['period'] ?? 'today';
        if (! is_string($key) || ! in_array($key, self::PERIODS, true)) {
            self::reject('period');
        }
        // Calendar arithmetic runs on plain UTC dates, so a local offset change never makes a day fractional.
        $today = CarbonImmutable::createFromFormat('!Y-m-d', $now->setTimezone(self::TIMEZONE)->toDateString(), 'UTC');
        if ($key !== 'custom') {
            foreach (['from', 'to'] as $field) {
                if (array_key_exists($field, $query)) {
                    self::reject($field);
                }
            }

            return new self($key, match ($key) {
                'today' => $today,
                'week' => $today->subDays(6),
                'month' => $today->startOfMonth(),
            }, $today);
        }

        $from = self::date($query, 'from');
        $to = self::date($query, 'to');
        if ($to->greaterThan($today)) {
            self::reject('to');
        }
        if ($from->greaterThan($to) || $from->diffInDays($to) + 1 > self::MAX_DAYS) {
            self::reject('from');
        }
        $period = new self($key, $from, $to);
        if ($period->comparison()->from->toDateString() < self::MIN_DATE) {
            self::reject('from');
        }

        return $period;
    }

    /** Inclusive civil days. */
    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    /** The immediately preceding period of the same inclusive day count. */
    public function comparison(): self
    {
        $days = $this->days();

        return new self('comparison', $this->from->subDays($days), $this->from->subDay());
    }

    /** @return array{0: string, 1: string} UTC DATETIME(6) bounds [start, end) of the inclusive local days */
    public function utcBounds(): array
    {
        return [self::utc($this->from), self::utc($this->to->addDay())];
    }

    /** @return array{from: string, to: string, days: int, from_utc: string, until_utc: string} */
    public function toArray(): array
    {
        [$start, $end] = $this->utcBounds();

        return ['from' => $this->from->toDateString(), 'to' => $this->to->toDateString(), 'days' => $this->days(), 'from_utc' => $start, 'until_utc' => $end];
    }

    private static function utc(CarbonImmutable $day): string
    {
        // A day that does not start at 00:00 local still maps to its first real instant.
        return CarbonImmutable::parse($day->toDateString().' 00:00:00', self::TIMEZONE)->utc()->format('Y-m-d H:i:s.u');
    }

    private static function date(array $query, string $field): CarbonImmutable
    {
        $value = $query[$field] ?? null;
        if (! is_string($value) || preg_match(self::DATE, $value, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || $value < self::MIN_DATE) {
            self::reject($field);
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');
    }

    private static function reject(string $field): never
    {
        throw ValidationException::withMessages([$field => 'invalid']);
    }
}
