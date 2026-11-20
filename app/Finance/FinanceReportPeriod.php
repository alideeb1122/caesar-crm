<?php

namespace App\Finance;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Date;

/**
 * FIN-REPORTS period rules, pure and without a database. A daily report covers one Damascus date, a weekly report the
 * Saturday-to-Friday week containing the chosen date (the shared calendar's first day is Saturday), and a monthly report one
 * calendar month. Every value is normalized to an inclusive [start, end] pair of Y-m-d dates; anything else is null.
 */
final class FinanceReportPeriod
{
    public const TYPES = ['daily', 'weekly', 'monthly'];

    public const TIMEZONE = 'Asia/Damascus';

    public const MIN_DATE = '2000-01-01';

    private const DATE = '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D';

    private const MONTH = '/\A([0-9]{4})-([0-9]{2})\z/D';

    /** @return array{start: string, end: string}|null */
    public static function normalize(string $type, mixed $value): ?array
    {
        if (! in_array($type, self::TYPES, true) || ! is_string($value)) {
            return null;
        }
        if ($type === 'monthly') {
            if (preg_match(self::MONTH, $value) === 1) {
                $value .= '-01';
            }
            $date = self::date($value);

            return $date === null ? null : ['start' => $date->format('Y-m-01'), 'end' => $date->format('Y-m-t')];
        }
        $date = self::date($value);
        if ($date === null) {
            return null;
        }
        if ($type === 'daily') {
            return ['start' => $date->format('Y-m-d'), 'end' => $date->format('Y-m-d')];
        }
        // PHP weekday: 6 = Saturday. Days back to the Saturday on or before the date.
        $start = $date->modify('-'.(((int) $date->format('w') + 1) % 7).' days');

        return ['start' => $start->format('Y-m-d'), 'end' => $start->modify('+6 days')->format('Y-m-d')];
    }

    /** A real calendar date not before MIN_DATE, or null. */
    public static function date(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || preg_match(self::DATE, $value, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || $value < self::MIN_DATE) {
            return null;
        }

        return new DateTimeImmutable($value, new DateTimeZone(self::TIMEZONE));
    }

    /** Today's Damascus date; a period may not start after it. */
    public static function today(?\DateTimeInterface $now = null): string
    {
        return DateTimeImmutable::createFromInterface($now ?? Date::now())->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d');
    }
}
