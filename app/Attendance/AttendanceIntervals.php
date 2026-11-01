<?php

namespace App\Attendance;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The one reading of a session's effective interval, shared by the clock, the auto close, the reads and HR corrections.
 * Effective start, end and work date are the sessions table's stored generated columns over the original movement times
 * and the HR-sourced values (D-273). Intervals are half-open [start, end): adjacent sessions do not overlap, an open session
 * ends at infinity, and a voided one takes no time. The caller holds the user's row lock.
 */
final class AttendanceIntervals
{
    public const MAX_SECONDS = 86400;

    /** Whether a non-voided session of the user other than $except meets [start, end); a null end means still open. */
    public function overlaps(int $userId, string $start, ?string $end, ?int $except = null): bool
    {
        $sessions = DB::connection('mariadb')->table('attendance_sessions')->where('user_id', $userId)->where('status', '<>', 'voided')
            ->where(fn ($ending) => $ending->whereNull('effective_end_at_utc')->orWhere('effective_end_at_utc', '>', $start));
        if ($end !== null) {
            $sessions->where('effective_start_at_utc', '<', $end);
        }
        if ($except !== null) {
            $sessions->where('id', '<>', $except);
        }

        return $sessions->sharedLock()->exists();
    }

    /**
     * D-115/D-270/D-276: overtime starting at $start follows a completed regular session that ended by then, of the same
     * effective work date or ending inside it. Only the creation of new overtime is gated; voiding a regular later leaves
     * existing overtime untouched.
     */
    public function overtimeAllowed(int $userId, string $start): bool
    {
        $workDate = WorkDate::of(self::instant($start));
        [$from, $to] = array_map(fn (DateTimeImmutable $at): string => self::format($at), WorkDate::bounds($workDate));

        return DB::connection('mariadb')->table('attendance_sessions')->where('user_id', $userId)->where('session_type', 'regular')
            ->where('status', 'completed')->where('effective_end_at_utc', '<=', $start)
            ->where(fn ($day) => $day->where('effective_work_date', $workDate)
                ->orWhere(fn ($ended) => $ended->where('effective_end_at_utc', '>=', $from)->where('effective_end_at_utc', '<', $to)))
            ->sharedLock()->exists();
    }

    /** D-274: the user's open session whose effective start is at least 24 hours before $now, locked. */
    public function dueOpen(int $userId, string $now): ?object
    {
        return DB::connection('mariadb')->table('attendance_sessions')->where('user_id', $userId)->where('status', 'open')
            ->whereRaw('effective_start_at_utc <= CAST(? AS DATETIME(6)) - INTERVAL 24 HOUR', [$now])->lockForUpdate()->first();
    }

    public static function autoCloseAt(string $effectiveStart): string
    {
        return self::format(self::instant($effectiveStart)->modify('+24 hours'));
    }

    /** D-275: an end after the start and at most 24 hours later. */
    public static function withinCap(string $start, string $end): bool
    {
        return $end > $start && $end <= self::autoCloseAt($start);
    }

    /** Approved whole seconds, rounded down: only a completed session counts; open, pending and voided count zero. */
    public static function approvedSeconds(string $status, string $start, ?string $end): int
    {
        if ($status !== 'completed' || $end === null) {
            return 0;
        }
        if (! self::withinCap($start, $end)) {
            throw new RuntimeException('Attendance session interval is inconsistent.');
        }
        $from = self::instant($start);
        $to = self::instant($end);

        return $to->getTimestamp() - $from->getTimestamp() - ((int) $to->format('u') < (int) $from->format('u') ? 1 : 0);
    }

    public static function instant(string $value): DateTimeImmutable
    {
        return DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $value, new DateTimeZone('UTC'))
            ?: throw new RuntimeException('Attendance time is not a stored UTC instant.');
    }

    public static function format(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
