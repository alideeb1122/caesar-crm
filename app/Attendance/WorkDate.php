<?php

namespace App\Attendance;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * D-118: a work date runs from 06:00 Damascus local time until 06:00 of the next civil day. It only attributes a server
 * instant to a day for grouping and reports; it never permits or forbids starting work. The offset comes from the timezone
 * database, not a fixed +03:00, so historical days keep their own local boundary.
 */
final class WorkDate
{
    public const TIMEZONE = 'Asia/Damascus';

    private const BOUNDARY_HOUR = 6;

    /** The work date (Y-m-d) of a server instant; a session keeps the date of its start even after crossing 06:00. */
    public static function of(DateTimeImmutable $instant): string
    {
        $local = $instant->setTimezone(new DateTimeZone(self::TIMEZONE));
        $civil = new DateTimeImmutable($local->format('Y-m-d'), new DateTimeZone('UTC'));

        return ((int) $local->format('G') < self::BOUNDARY_HOUR ? $civil->modify('-1 day') : $civil)->format('Y-m-d');
    }

    /**
     * The half-open UTC window [start, end) of a work date.
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
     */
    public static function bounds(string $workDate): array
    {
        $date = preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $workDate) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $workDate, new DateTimeZone('UTC')) : false;
        // The next local boundary must also fit MariaDB's four-digit DATETIME year.
        if ($date === false || $date->format('Y-m-d') !== $workDate || $workDate === '9999-12-31') {
            throw new InvalidArgumentException('Invalid work date.');
        }

        return [self::boundary($date), self::boundary($date->modify('+1 day'))];
    }

    private static function boundary(DateTimeImmutable $civil): DateTimeImmutable
    {
        return DateTimeImmutable::createFromFormat('!Y-m-d G', $civil->format('Y-m-d').' '.self::BOUNDARY_HOUR, new DateTimeZone(self::TIMEZONE))
            ->setTimezone(new DateTimeZone('UTC'));
    }
}
