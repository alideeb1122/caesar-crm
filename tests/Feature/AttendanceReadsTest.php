<?php

namespace Tests\Feature;

use App\Attendance\AttendanceReads;
use Illuminate\Validation\ValidationException;
use Tests\Support\AttendanceTestCase;

class AttendanceReadsTest extends AttendanceTestCase
{
    public function test_day_totals_count_completed_regular_and_overtime_apart_and_open_work_as_zero(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-10-20 08:00:00');
        $first = $this->clockIn();
        $this->moveTo('2026-10-20 10:00:00');
        $this->clockOut($first);
        $second = $this->clockIn();
        $this->moveTo('2026-10-20 13:00:30');
        $this->clockOut($second);
        $overtime = $this->clockIn('overtime');
        $this->moveTo('2026-10-20 14:00:30');
        $this->clockOut($overtime);
        $open = $this->clockIn();

        $day = $this->day();
        $this->assertSame([18030, 3600, 28800, 10770, null, false, 1, 0], [$day['regular_seconds'], $day['overtime_seconds'], $day['required_regular_seconds'],
            $day['remaining_regular_seconds'], $day['regular_deficit_seconds'], $day['day_closed'], $day['open_sessions'], $day['pending_review_sessions']]);
        $this->assertSame([7200, 10830, 3600, 0], array_column($day['sessions'], 'approved_seconds'));
        // No movement or attempt reference leaves through a read.
        $this->assertSame(['id', 'user_id', 'department_id', 'work_date', 'session_type', 'status', 'opened_at_utc', 'closed_at_utc', 'auto_closed', 'version', 'approved_seconds',
            'adjusted', 'original_work_date', 'original_opened_at_utc', 'original_closed_at_utc', 'auto_closed_at_utc'],
            array_keys($day['sessions'][3]));
        $this->assertSame([false, $day['sessions'][3]['work_date'], $day['sessions'][3]['opened_at_utc'], null, null],
            array_values(array_intersect_key($day['sessions'][3], array_flip(['adjusted', 'original_work_date', 'original_opened_at_utc', 'original_closed_at_utc', 'auto_closed_at_utc']))));
        $this->assertSame([$open['session']['id'], null, 'open'], [$day['sessions'][3]['id'], $day['sessions'][3]['closed_at_utc'], $day['sessions'][3]['status']]);

        // After the day closes the open session still belongs to it; the deficit appears, then the late end completes the day.
        $this->moveTo('2026-10-21 07:00:00');
        $this->assertSame([true, null, 1], [($closed = $this->day())['day_closed'], $closed['regular_deficit_seconds'], $closed['open_sessions']]);
        $this->clockOut($open);
        $complete = $this->day();
        $this->assertSame([79200, 0, 0, 3600], [$complete['regular_seconds'], $complete['remaining_regular_seconds'], $complete['regular_deficit_seconds'], $complete['overtime_seconds']]);
        $staffId = $this->staff['id'];
        $this->assertSame($complete, app(AttendanceReads::class)->day($this->actors['hr']['session'], ['work_date' => '2026-10-20', 'user_id' => $staffId]));
        $this->assertSame($complete, app(AttendanceReads::class)->dayForOwner($this->session, ['work_date' => '2026-10-20', 'user_id' => (string) $staffId]));
        $this->assertSame(0, $this->day('2026-10-21')['regular_seconds']);
    }

    public function test_an_empty_closed_day_does_not_invent_eligibility_or_a_deficit(): void
    {
        $this->recorder();
        $this->moveTo('2026-10-23 10:00:00');
        $day = $this->day('2026-01-01');
        $this->assertSame([true, false, null, null, null, []], [$day['day_closed'], $day['requirement_known'],
            $day['required_regular_seconds'], $day['remaining_regular_seconds'], $day['regular_deficit_seconds'], $day['sessions']]);
        foreach ([$this->staff['id'], 99999999] as $userId) {
            $owner = app(AttendanceReads::class)->dayForOwner($this->session, ['work_date' => '2026-01-01', 'user_id' => $userId]);
            unset($owner['user_id']);
            $own = $day;
            unset($own['user_id']);
            $this->assertSame($own, $owner);
        }
    }

    public function test_recorder_status_reports_the_open_session_and_its_24_hour_boundary_without_closing_it(): void
    {
        $this->recorder();
        $this->moveTo('2026-10-22 09:00:00');
        $this->assertSame(['server_time_utc' => $this->utc('2026-10-22 09:00:00'), 'work_date' => '2026-10-22', 'open' => null, 'last_movement_at_utc' => null,
            'overtime_allowed' => false], app(AttendanceReads::class)->current($this->staffSession));
        $started = $this->clockIn();
        $this->moveTo('2026-10-23 10:00:00');
        $current = app(AttendanceReads::class)->current($this->staffSession);
        $this->assertSame([$started['session']['id'], $this->utc('2026-10-23 09:00:00'), $this->utc('2026-10-22 09:00:00'), '2026-10-23'],
            [$current['open']['id'], $current['open']['auto_close_at_utc'], $current['last_movement_at_utc'], $current['work_date']]);
        $this->assertSame('open', $this->database->table('attendance_sessions')->value('status'));
    }

    public function test_session_lists_are_validated_bounded_and_paged_newest_first(): void
    {
        $this->recorder();
        $this->moveTo('2026-10-25 09:00:00');
        $ids = [];
        for ($i = 0; $i < 51; $i++) {
            $started = $this->clockIn();
            $this->tick(10);
            $this->clockOut($started);
            $ids[] = $started['session']['id'];
        }
        $reads = app(AttendanceReads::class);
        $first = $reads->sessions($this->staffSession, ['from' => '2026-10-25', 'to' => '2026-10-25']);
        $last = $reads->sessions($this->staffSession, ['from' => '2026-10-01', 'to' => '2026-10-31', 'page' => '2']);
        $this->assertSame([50, true, array_slice(array_reverse($ids), 0, 50)], [count($first['rows']), $first['has_more'], array_column($first['rows'], 'id')]);
        $this->assertSame([[$ids[0]], false, 2], [array_column($last['rows'], 'id'), $last['has_more'], $last['page']]);
        $this->assertSame([], $reads->sessions($this->staffSession, ['from' => '2026-10-26', 'to' => '2026-10-26'])['rows']);

        foreach ([[], ['from' => '2026-10-25'], ['from' => '2026-10-26', 'to' => '2026-10-25'], ['from' => '2026-10-01', 'to' => '2026-11-01'],
            ['from' => '2026-02-30', 'to' => '2026-03-01'], ['from' => '2026-10-25 ', 'to' => '2026-10-25'], ['from' => '2026-10-25', 'to' => '2026-10-25', 'page' => 0],
            ['from' => '2026-10-25', 'to' => '2026-10-25', 'page' => '1x'], ['from' => '2026-10-25', 'to' => '2026-10-25', 'page' => 1001],
            ['from' => '2026-10-25', 'to' => '2026-10-25', 'user_id' => '-1'], ['from' => '2026-10-25', 'to' => '2026-10-25', 'status' => 'open']] as $query) {
            $this->refused('range_invalid', fn () => $reads->sessions($this->staffSession, $query));
        }
        $this->refused('range_invalid', fn () => $reads->day($this->staffSession, ['work_date' => '9999-12-31']));

        // Framework validation and authorization texts are translated in both locales with the same keys.
        $this->assertSame(array_keys(require lang_path('ar/attendance.php')), array_keys(require lang_path('en/attendance.php')));
        app()->setLocale('en');
        try {
            $reads->sessions($this->staffSession, []);
            $this->fail('An invalid range must be refused.');
        } catch (ValidationException $error) {
            $this->assertSame(['attendance' => ['Choose valid work dates spanning at most 31 days and a valid page.']], $error->errors());
        }
    }

    private function day(string $workDate = '2026-10-20'): array
    {
        return app(AttendanceReads::class)->day($this->staffSession, ['work_date' => $workDate]);
    }
}
