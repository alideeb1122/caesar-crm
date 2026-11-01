<?php

namespace App\Attendance;

use DateTimeImmutable;
use DateTimeZone;

/**
 * ATT2-HR screens: strict Damascus wall time <-> canonical UTC instant for the HR forms. A native datetime-local value
 * ("Y-m-d\TH:i" or "Y-m-d\TH:i:s") must name exactly one instant in the timezone database: a wall time skipped or repeated
 * by an offset change is refused instead of being shifted or guessed. The offset never comes from a fixed +03:00 or the device.
 */
final class AttendanceHrInput
{
    /** The canonical UTC instant ("Y-m-d H:i:s.000000") of a local wall time, or null when it is malformed, skipped or ambiguous. */
    public static function utc(mixed $local): ?string
    {
        if (! is_string($local) || preg_match('/\A([1-9][0-9]{3}-[0-9]{2}-[0-9]{2})T([0-9]{2}:[0-9]{2})(:[0-9]{2})?\z/', $local, $parts) !== 1) {
            return null;
        }
        $wall = $parts[1].' '.$parts[2].($parts[3] ?? ':00');
        $asUtc = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, new DateTimeZone('UTC'));
        if ($asUtc === false || $asUtc->format('Y-m-d H:i:s') !== $wall || $parts[1] >= '9999-12-31') {
            return null;
        }
        $zone = new DateTimeZone(WorkDate::TIMEZONE);
        $offsets = array_unique(array_column($zone->getTransitions($asUtc->getTimestamp() - 172800, $asUtc->getTimestamp() + 172800) ?: [], 'offset'));
        $matches = [];
        foreach ($offsets as $offset) {
            $candidate = $asUtc->modify((-$offset).' seconds');
            if ($candidate->setTimezone($zone)->format('Y-m-d H:i:s') === $wall) {
                $matches[$candidate->getTimestamp()] = $candidate;
            }
        }

        return count($matches) === 1 ? AttendanceIntervals::format(reset($matches)) : null;
    }

    /** A stored UTC instant as the Damascus wall time shown in a datetime-local field (whole seconds). */
    public static function local(?string $utc): string
    {
        return $utc === null ? '' : AttendanceIntervals::instant($utc)->setTimezone(new DateTimeZone(WorkDate::TIMEZONE))->format('Y-m-d\TH:i:s');
    }
}
