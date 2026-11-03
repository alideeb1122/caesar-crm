<?php

namespace Tests\Feature;

use App\Attendance\AttendanceExceptions;
use App\Attendance\AttendanceReads;
use Illuminate\Validation\ValidationException;
use Tests\Support\AttendanceTestCase;

/** The D-122 monthly summary over real clock commands and an HR exception; empty days never become absence. */
class AttendanceMonthTest extends AttendanceTestCase
{
    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('attendance_calendar_exceptions')->delete();
        }
        parent::tearDown();
    }

    public function test_month_counts_recorded_days_by_status_and_keeps_unrecorded_days_unknown(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->worked('2026-10-01 08:00:00', '2026-10-01 17:00:00');
        $this->worked('2026-10-02 08:00:00', '2026-10-02 12:00:00');
        app(AttendanceExceptions::class)->create($this->actors['hr']['session'], $this->key(), ['exception_type' => 'official_holiday', 'scope' => 'company',
            'start_work_date' => '2026-10-04', 'end_work_date' => '2026-10-04', 'reason' => 'عطلة رسمية']);
        $this->worked('2026-10-04 09:00:00', '2026-10-04 10:00:00');
        $this->moveTo('2026-10-05 10:00:00');

        $reads = app(AttendanceReads::class);
        $month = $reads->month($this->actors['staff']['session'], ['month' => '2026-10']);
        $this->assertSame(['complete' => 1, 'deficit' => 1, 'no_registration' => 0, 'pending' => 0, 'exempt' => 1, 'partial_view' => 0, 'no_visible_record' => 2], $month['days_by_status']);
        // ATT5: the unknown closed day keeps the complete totals null; the settled subtotals and recorded hours stay exact.
        $this->assertSame([50400, 0, 57600, 14400, null, null, 2, 0, '2026-10-05'], [$month['regular_seconds'], $month['overtime_seconds'],
            $month['known_required_regular_seconds'], $month['known_regular_deficit_seconds'], $month['required_regular_seconds'], $month['regular_deficit_seconds'],
            $month['required_days'], $month['not_recorded_days'], $month['through_work_date']]);
        $this->assertSame([4, 3, 1], [$month['closed_days'], $month['known_days'], $month['unknown_days']]);
        $this->assertSame(['complete', 'deficit', 'no_visible_record', 'exempt', 'no_visible_record'], array_column($month['days'], 'status'));
        $this->assertSame([0, 14400, null, 0, null], array_column($month['days'], 'regular_deficit_seconds'));

        // HR and the Owner read the same month of that person; an employee never reads another person.
        $this->assertSame($month, $reads->month($this->actors['hr']['session'], ['month' => '2026-10', 'user_id' => $this->staff['id']]));
        $this->assertSame($month, $reads->monthForOwner($this->session, ['month' => '2026-10', 'user_id' => (string) $this->staff['id']]));
        $this->forbidden(fn () => $reads->month($this->actors['staff']['session'], ['month' => '2026-10', 'user_id' => $this->actors['hr']['id']]));
        $this->forbidden(fn () => $reads->month($this->actors['hr']['session'], ['month' => '2026-10']));
        foreach ([['month' => '2026-13'], ['month' => '2026-1'], ['month' => '2026-10', 'extra' => 1], []] as $query) {
            try {
                $reads->month($this->actors['staff']['session'], $query);
                $this->fail('An invalid month query must be refused.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([[], null], [($future = $reads->month($this->actors['staff']['session'], ['month' => '2026-11']))['days'], $future['through_work_date']]);
    }

    private function worked(string $from, string $to): void
    {
        $this->moveTo($from);
        $started = $this->clockIn();
        $this->moveTo($to);
        $this->clockOut($started);
    }
}
