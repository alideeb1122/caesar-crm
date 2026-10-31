<?php

namespace App\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

/** A local-date half-open feed window; 42 days covers the six rows of the purchased month view. */
final class CalendarRange
{
    public static function normalize(string $from, string $until): array
    {
        $start = self::date($from);
        $end = self::date($until);
        if ($end <= $start || $start->diff($end)->days > 42) {
            throw ValidationException::withMessages(['range' => [__('calendar.range_invalid')]]);
        }

        return ['from_date' => $from, 'until_date' => $until,
            'from_utc' => $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'until_utc' => $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
    }

    private static function date(string $date): DateTimeImmutable
    {
        $parsed = preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $date) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone(CalendarInput::TIMEZONE)) : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages(['range' => [__('calendar.range_invalid')]]);
        }

        return $parsed;
    }
}
