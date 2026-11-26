<?php

namespace App\Attendance;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * ATT6-DATA: the format-neutral data of one manual attendance export, for the upcoming file renderers. One export is one
 * AttendanceReads::capture: one authorized transaction and one read instant, so every row, figure, status and name comes from
 * one snapshot of the current state (not a closed D-221 settlement) and is exactly what the screen reads show at that instant.
 * The daily export streams the whole report cohort (AttendanceDailyReport) in keyset batches, never the screen's page; the
 * month is one person's month read (31 days at most). Null figures stay unknown; nothing here adds a rule or a figure.
 */
final class AttendanceExportData
{
    /** People read per cohort batch, and identifiers per name lookup (AttendanceScreens' bound). */
    public const BATCH = 100;

    /** Work dates of one company workbook at most: a month, or a custom period of the same length across a month boundary. */
    public const WORKBOOK_DAYS = 31;

    public function __construct(
        private readonly AttendanceReads $reads,
        private readonly AttendanceDailyReport $report,
        private readonly AttendanceScreens $screens,
    ) {}

    /**
     * Streams every daily report row to $row(array $day, array $names), in the report's order, and returns the metadata.
     * $row is trusted internal code (a renderer), never request input. It runs inside the held capture transaction, so it must
     * not write, start another attendance read or keep a reference beyond the export; each call gets its own plain arrays,
     * and only one batch is held at a time. An Employee has no daily report.
     *
     * @param  callable(array, array{user: ?array, departments: array<int, array>}): void  $row
     * @return array{kind: 'daily', work_date: string, reader: string, department_id: ?int, read_at_utc: string, rows: int}
     */
    public function daily(Session $session, bool $asOwner, string $workDate, callable $row): array
    {
        return $this->dailyWith(fn (callable $read): mixed => $this->reads->capture($session, $asOwner, $read), $workDate, $row);
    }

    /** daily() for an ATT6 export request under its claim (AttendanceReads::captureForRequest), never a browser session. */
    public function dailyForRequest(int $requestId, string $token, string $workDate, callable $row): array
    {
        return $this->dailyWith(fn (callable $read): mixed => $this->reads->captureForRequest($requestId, $token, $read), $workDate, $row);
    }

    /** month() for an ATT6 export request under its claim. */
    public function monthForRequest(int $requestId, string $token, string $month, ?int $userId): array
    {
        return $this->monthWith(fn (callable $read): mixed => $this->reads->captureForRequest($requestId, $token, $read), $month, $userId);
    }

    /** @param callable(callable): mixed $capture one AttendanceReads capture entry */
    private function dailyWith(callable $capture, string $workDate, callable $row): array
    {
        try {
            WorkDate::bounds($workDate);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['attendance' => [__('attendance.range_invalid')]]);
        }

        return $capture(function (object $viewer, string $now, callable $day) use ($workDate, $row): array {
            if ($viewer->role === 'employee') {
                throw new AuthorizationException(__('attendance.forbidden'));
            }
            $count = $this->cohort($viewer, $now, $day, $workDate, $row);

            return ['kind' => 'daily', 'work_date' => $workDate, 'reader' => $viewer->role,
                'department_id' => $viewer->role === 'department_head' ? $viewer->department_id : null, 'read_at_utc' => $now, 'rows' => $count]
                + (isset($viewer->exporter) ? ['exporter' => $viewer->exporter] : []);
        });
    }

    /**
     * HR-ATT-WORKBOOK: the daily report rows of every work date from $start to $end inclusive (at most WORKBOOK_DAYS dates), in
     * date then report order, streamed to $row(array $day, array $names) exactly as daily() streams one date, all in one capture
     * at one read instant. Dates after the read instant's work date have not started and are not read. HR and the Owner only:
     * the company workbook is not a head's or an Employee's.
     *
     * @param  callable(array, array{user: ?array, departments: array<int, array>}): void  $row
     * @return array{kind: 'workbook', start: string, end: string, through_work_date: ?string, reader: string, department_id: null, read_at_utc: string, rows: int}
     */
    public function workbook(Session $session, bool $asOwner, string $start, string $end, callable $row): array
    {
        try {
            WorkDate::bounds($start);
            WorkDate::bounds($end);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['attendance' => [__('attendance.range_invalid')]]);
        }
        $days = (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->format('%r%a');
        if ($days < 0 || $days >= self::WORKBOOK_DAYS) {
            throw ValidationException::withMessages(['attendance' => [__('attendance.range_invalid')]]);
        }

        return $this->reads->capture($session, $asOwner, function (object $viewer, string $now, callable $day) use ($start, $end, $row): array {
            if (! in_array($viewer->role, ['hr', 'owner'], true)) {
                throw new AuthorizationException(__('attendance.forbidden'));
            }
            $today = WorkDate::of(new DateTimeImmutable($now, new DateTimeZone('UTC')));
            $count = 0;
            $through = null;
            for ($date = new DateTimeImmutable($start); $date->format('Y-m-d') <= $end && $date->format('Y-m-d') <= $today; $date = $date->modify('+1 day')) {
                $through = $date->format('Y-m-d');
                $count += $this->cohort($viewer, $now, $day, $through, $row);
            }

            return ['kind' => 'workbook', 'start' => $start, 'end' => $end, 'through_work_date' => $through, 'reader' => $viewer->role,
                'department_id' => null, 'read_at_utc' => $now, 'rows' => $count];
        });
    }

    /**
     * The whole daily report cohort of one date, in keyset batches, to $row; returns the row count. The daily screen's own name
     * lookup per batch: the batch's people and the departments its rows show, on this date.
     */
    private function cohort(object $viewer, string $now, callable $day, string $workDate, callable $row): int
    {
        $count = 0;
        $after = null;
        do {
            $batch = $this->report->cohortAfter($viewer, $workDate, $now, $after, self::BATCH);
            $days = array_map(fn (array $person): array => $day($workDate, $person[1]), $batch);
            $shown = array_map(fn (array $read): array => array_values(array_unique([...array_column($read['sessions'], 'department_id'),
                ...($read['proven_department_id'] === null ? [] : [$read['proven_department_id']])])), $days);
            $departments = array_values(array_unique(array_merge([], ...$shown)));
            $names = ['users' => [], 'departments' => []];
            foreach (array_chunk($departments, self::BATCH) ?: [[]] as $index => $chunk) {
                $found = $this->screens->namesFor($viewer, false, $index === 0 ? array_column($batch, 1) : [], $chunk, [$workDate], $now);
                $names['users'] += $found['users'];
                $names['departments'] += $found['departments'];
            }
            foreach ($days as $index => $read) {
                $row($read, $this->names($names, $read['user_id'], $shown[$index]));
                $count++;
            }
            $after = $batch === [] ? null : end($batch);
        } while (count($batch) === self::BATCH);

        return $count;
    }

    /**
     * One person's month read and the names the month screen may show for it. $userId null reads the reader's own month, the
     * only month an Employee has; HR and the Owner name the person, a head a person of its department or itself.
     *
     * @return array{kind: 'monthly', month: string, user_id: int, reader: string, department_id: ?int, read_at_utc: string,
     *     data: array, names: array{user: ?array, departments: array<int, array>}}
     */
    public function month(Session $session, bool $asOwner, string $month, ?int $userId): array
    {
        return $this->monthWith(fn (callable $read): mixed => $this->reads->capture($session, $asOwner, $read), $month, $userId);
    }

    /** @param callable(callable): mixed $capture one AttendanceReads capture entry */
    private function monthWith(callable $capture, string $month, ?int $userId): array
    {
        return $capture(function (object $viewer, string $now, callable $day, callable $read) use ($month, $userId): array {
            $data = $read($month, $userId);
            $proven = array_values(array_filter($data['days'], fn (array $date): bool => $date['proven_department_id'] !== null));
            $departments = array_values(array_unique(array_column($proven, 'proven_department_id')));
            $names = $this->screens->namesFor($viewer, $data['user_id'] === $viewer->id, [$data['user_id']], $departments, array_column($proven, 'work_date'), $now);

            return ['kind' => 'monthly', 'month' => $data['month'], 'user_id' => $data['user_id'], 'reader' => $viewer->role,
                'department_id' => $viewer->role === 'department_head' ? $viewer->department_id : null, 'read_at_utc' => $now,
                'data' => $data, 'names' => $this->names($names, $data['user_id'], $departments)]
                + (isset($viewer->exporter) ? ['exporter' => $viewer->exporter] : []);
        });
    }

    /** @return array{user: ?array, departments: array<int, array>} the names of one row, as plain arrays */
    private function names(array $names, int $userId, array $departmentIds): array
    {
        $departments = [];
        foreach ($departmentIds as $id) {
            if (isset($names['departments'][$id])) {
                $departments[$id] = (array) $names['departments'][$id];
            }
        }

        return ['user' => isset($names['users'][$userId]) ? (array) $names['users'][$userId] : null, 'departments' => $departments];
    }
}
