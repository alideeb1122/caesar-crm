<?php

namespace App\Attendance;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * HR-WORKSPACE: the company's attendance today, for the HR role only, read inside one AttendanceReads capture (one
 * REPEATABLE READ snapshot and one read instant), so the counts, the on-duty list and today's activity always agree.
 *
 * On duty means an open session at that instant, whatever its work date: a shift that crossed midnight or the 06:00 D-118
 * boundary is still on duty, under the department it was recorded in. Today's activity is every non-voided session of the
 * current work date, open or closed; an open session is never given an end. A session past its D-274 auto-close instant is
 * reported as overdue, as the reads do, until a command or the worker closes it. HR sees everyone (AttendanceAccess), so no
 * scope filter applies; every other role is refused before anything is read.
 */
final class AttendanceToday
{
    /** Sessions read per list at most; more marks the snapshot truncated instead of growing without bound. */
    public const MAX_SESSIONS = 1000;

    private const COLUMNS = ['s.id', 's.user_id', 's.department_id', 's.session_type', 's.status', 's.effective_work_date', 's.effective_start_at_utc',
        's.effective_end_at_utc', 's.auto_closed_at_utc', 'u.account_code', 'u.display_name_ar', 'u.display_name_en', 'd.name_ar as department_ar', 'd.name_en as department_en'];

    public function __construct(private readonly AttendanceReads $reads) {}

    /**
     * The snapshot for the current HR account. $then($snapshot, $viewer), when given, runs in the same authorized capture
     * transaction (the day summary stores the snapshot there) and its result is returned instead.
     */
    public function forHr(Session $session, ?callable $then = null): mixed
    {
        return $this->reads->capture($session, false, function (object $viewer, string $now) use ($then): mixed {
            if ($viewer->role !== 'hr') {
                throw new AuthorizationException(__('attendance.forbidden'));
            }
            $snapshot = $this->snapshot($now);

            return $then === null ? $snapshot : $then($snapshot, $viewer);
        });
    }

    /**
     * @return array{captured_at: string, work_date: string, counts: array<string, int>, on_duty: list<array>, today: list<array>, truncated: bool}
     */
    private function snapshot(string $now): array
    {
        $workDate = WorkDate::of(new DateTimeImmutable($now, new DateTimeZone('UTC')));
        $open = $this->sessions()->where('s.status', 'open')
            ->orderBy('d.display_order')->orderBy('d.id')->orderBy('s.effective_start_at_utc')->orderBy('s.id')
            ->limit(self::MAX_SESSIONS + 1)->get();
        $today = $this->sessions()->where('s.effective_work_date', $workDate)->whereIn('s.status', ['open', 'completed', 'pending_review'])
            ->orderBy('d.display_order')->orderBy('d.id')->orderBy('u.account_code')->orderBy('s.effective_start_at_utc')->orderBy('s.id')
            ->limit(self::MAX_SESSIONS + 1)->get();
        $truncated = $open->count() > self::MAX_SESSIONS || $today->count() > self::MAX_SESSIONS;
        $onDuty = $open->take(self::MAX_SESSIONS)->map(fn (object $row): array => $this->row($row, $now))->values()->all();
        $activity = $today->take(self::MAX_SESSIONS)->map(fn (object $row): array => $this->row($row, $now))->values()->all();
        $state = fn (string $value): int => count(array_filter($activity, fn (array $row): bool => $row['state'] === $value));

        return [
            'captured_at' => $now, 'work_date' => $workDate,
            'counts' => ['on_duty' => count($onDuty), 'people_today' => count(array_unique(array_column($activity, 'user_id'))),
                'open_today' => $state('open'), 'closed_today' => $state('closed'), 'review_today' => $state('review')],
            'on_duty' => $onDuty, 'today' => $activity, 'truncated' => $truncated,
        ];
    }

    /** A stored UTC instant as Damascus local time (Y-m-d H:i), for screens, files and mail. */
    public static function local(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(WorkDate::TIMEZONE))->format('Y-m-d H:i');
    }

    /** A row's display name in $locale, falling back to the other stored language. */
    public static function name(array $row, string $prefix, string $locale): string
    {
        $other = $locale === 'ar' ? 'en' : 'ar';

        return ($row[$prefix.'_'.$locale] ?? '') !== '' ? $row[$prefix.'_'.$locale] : (string) ($row[$prefix.'_'.$other] ?? '');
    }

    private function sessions(): Builder
    {
        return DB::connection('mariadb')->table('attendance_sessions as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->join('departments as d', 'd.id', '=', 's.department_id')->select(self::COLUMNS);
    }

    /** One session as plain values; an open session has no end, a pending one is closed automatically and awaits HR review. */
    private function row(object $row, string $now): array
    {
        $state = match ($row->status) {
            'open' => 'open',
            'pending_review' => 'review',
            default => 'closed',
        };

        return [
            'user_id' => (int) $row->user_id, 'account_code' => (string) $row->account_code, 'name_ar' => (string) $row->display_name_ar,
            'name_en' => (string) $row->display_name_en, 'department_id' => (int) $row->department_id, 'department_ar' => (string) $row->department_ar,
            'department_en' => (string) $row->department_en, 'type' => $row->session_type, 'work_date' => $row->effective_work_date,
            'start_utc' => $row->effective_start_at_utc, 'end_utc' => $state === 'open' ? null : $row->effective_end_at_utc, 'state' => $state,
            'auto_closed' => $row->auto_closed_at_utc !== null,
            'overdue' => $state === 'open' && AttendanceIntervals::autoCloseAt($row->effective_start_at_utc) <= $now,
        ];
    }
}
