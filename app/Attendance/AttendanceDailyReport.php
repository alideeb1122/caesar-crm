<?php

namespace App\Attendance;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * D-122 daily report over several people, one page at a time. It lists people with a session visible to the reader on the
 * work date plus people AttendanceEligibility proves required on the whole closed date (a head: sessions recorded in, and
 * proof by, the head's current department; HR and the Owner: everyone), then reads each person through AttendanceReads::day,
 * which authorizes again, holds every figure and the status, so the report can never disagree with the day summary. Anyone
 * else is not listed and never reported absent. An Employee has the personal day summary instead.
 */
final class AttendanceDailyReport
{
    public const PAGE_SIZE = 25;

    public function __construct(
        private readonly AttendanceAccess $access,
        private readonly AttendanceReads $reads,
        private readonly AttendanceEligibility $eligibility,
    ) {}

    public function forStaff(Session $session, array $query): array
    {
        $query = $this->query($query);
        $page = $this->access->asStaffViewer($session, function (object $viewer) use ($query): array {
            if ($viewer->role === 'employee') {
                throw new AuthorizationException(__('attendance.forbidden'));
            }

            return $this->people($viewer, $query);
        });

        return $this->read($page, $query, fn (int $userId): array => $this->reads->day($session, ['work_date' => $query['work_date'], 'user_id' => $userId]));
    }

    public function forOwner(Session $session, array $query): array
    {
        $query = $this->query($query);
        $page = $this->access->asOwner($session, fn (object $viewer): array => $this->people($viewer, $query));

        return $this->read($page, $query, fn (int $userId): array => $this->reads->dayForOwner($session, ['work_date' => $query['work_date'], 'user_id' => $userId]));
    }

    /**
     * Internal export seam: the next $limit people of the report cohort after the keyset $after = [account_code, user_id], in
     * the report's order, for a viewer the caller authorized at $now inside the same transaction.
     *
     * @param  array{0: string, 1: int}|null  $after
     * @return list<array{0: string, 1: int}> [account_code, user_id]
     */
    public function cohortAfter(object $viewer, string $workDate, string $now, ?array $after, int $limit): array
    {
        $rows = $this->cohort($viewer, $workDate, $now);
        if ($after !== null) {
            $rows->where(fn (Builder $next) => $next->where('users.account_code', '>', $after[0])
                ->orWhere(fn (Builder $tie) => $tie->where('users.account_code', $after[0])->where('people.user_id', '>', $after[1])));
        }

        return $rows->limit($limit)->get(['users.account_code', 'people.user_id'])
            ->map(fn (object $row): array => [(string) $row->account_code, (int) $row->user_id])->all();
    }

    /** @return array{users: list<int>, has_more: bool} */
    private function people(object $viewer, array $query): array
    {
        $now = DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $rows = $this->cohort($viewer, $query['work_date'], $now)
            ->offset(($query['page'] - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE + 1)
            ->get(['people.user_id']);

        return ['users' => $rows->take(self::PAGE_SIZE)->map(fn (object $row): int => (int) $row->user_id)->all(), 'has_more' => $rows->count() > self::PAGE_SIZE];
    }

    /** Everyone with a visible session on the date or visibly proven required on it, in the report's order. */
    private function cohort(object $viewer, string $workDate, string $now): Builder
    {
        $database = DB::connection('mariadb');
        $sessions = $this->access->visible($database->table('attendance_sessions'), $viewer)
            ->where('attendance_sessions.effective_work_date', $workDate)->select('attendance_sessions.user_id');
        $required = $this->eligibility->visibleRequired($viewer, $workDate, $now)->select('c.user_id');

        return $database->query()->fromSub($sessions->union($required), 'people')
            ->join('users', 'users.id', '=', 'people.user_id')
            ->orderBy('users.account_code')->orderBy('people.user_id');
    }

    private function read(array $page, array $query, callable $day): array
    {
        return ['work_date' => $query['work_date'], 'page' => $query['page'], 'has_more' => $page['has_more'],
            'days' => array_map(fn (int $userId): array => $day($userId), $page['users'])];
    }

    private function query(array $query): array
    {
        $page = $query['page'] ?? '1';
        if (array_diff(array_keys($query), ['work_date', 'page']) !== [] || ! is_string($query['work_date'] ?? null)
            || ! is_string($page) || preg_match('/\A[1-9][0-9]{0,3}\z/', $page) !== 1 || (int) $page > 1000) {
            $this->invalid();
        }
        try {
            WorkDate::bounds($query['work_date']);
        } catch (InvalidArgumentException) {
            $this->invalid();
        }

        return ['work_date' => $query['work_date'], 'page' => (int) $page];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['attendance' => [__('attendance.range_invalid')]]);
    }
}
