<?php

namespace Tests\Feature;

use App\Attendance\AttendanceDailyReport;
use App\Attendance\AttendanceExceptions;
use App\Attendance\AttendanceReads;
use App\Attendance\AttendanceScreens;
use App\Identity\EligibilityHistory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\AttendanceTestCase;

/**
 * ATT5-READ over real lifecycle commands and the explicit activation: an empty closed day is "no registration" only when one
 * tracked state covers the whole 06:00–06:00 Damascus window; pre-activation, intraday and untracked-tail days stay unknown.
 */
class AttendanceEligibilityReadTest extends AttendanceTestCase
{
    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('attendance_calendar_exceptions')->delete();
            $this->database->table('attendance_user_eligibility_changes')->delete();
            $this->database->table('attendance_department_status_changes')->delete();
            $this->database->table('attendance_eligibility_activation')->update(['activated_at' => null, 'audit_event_id' => null]);
        }
        parent::tearDown();
    }

    public function test_empty_closed_days_need_whole_day_proof_and_keep_unknown_otherwise(): void
    {
        $this->timeline();
        $reads = app(AttendanceReads::class);
        $month = $reads->month($this->actors['staff']['session'], ['month' => '2026-10']);

        // 1st ends exactly at the activation (unknown); the 2nd starts exactly at it (proven); the 6th is still open.
        $this->assertSame(['no_visible_record', 'no_registration', 'no_registration', 'complete', 'exempt', 'no_visible_record'], array_column($month['days'], 'status'));
        $this->assertSame([null, 28800, 28800, 0, 0, null], array_column($month['days'], 'regular_deficit_seconds'));
        // Proof and exemption are distinct: the holiday keeps its proven department (worked days carry their sessions' own).
        $proven = $this->staff['department'];
        $this->assertSame([null, $proven, $proven, null, $proven, null], array_column($month['days'], 'proven_department_id'));
        $this->assertSame(['complete' => 1, 'deficit' => 0, 'no_registration' => 2, 'pending' => 0, 'exempt' => 1, 'partial_view' => 0, 'no_visible_record' => 2], $month['days_by_status']);
        $this->assertSame([5, 4, 1, 3, 2, 86400, 57600, null, null, 32400], [$month['closed_days'], $month['known_days'], $month['unknown_days'], $month['required_days'],
            $month['not_recorded_days'], $month['known_required_regular_seconds'], $month['known_regular_deficit_seconds'], $month['required_regular_seconds'],
            $month['regular_deficit_seconds'], $month['regular_seconds']]);
        $this->assertSame($month, $reads->month($this->actors['hr']['session'], ['month' => '2026-10', 'user_id' => $this->staff['id']]));
        $this->assertSame($month, $reads->monthForOwner($this->session, ['month' => '2026-10', 'user_id' => $this->staff['id']]));

        $day = $reads->day($this->actors['staff']['session'], ['work_date' => '2026-10-03']);
        $this->assertSame([true, 28800, false, 0, 0, 28800, []], [$day['requirement_known'], $day['required_regular_seconds'], $day['day_exempt'],
            $day['regular_seconds'], $day['overtime_seconds'], $day['regular_deficit_seconds'], $day['sessions']]);

        // An account created mid-day: that day stays unknown, the next whole day is proven, the exemption applies.
        $late = fn (string $date): string => $reads->day($this->actors['hr']['session'], ['work_date' => $date, 'user_id' => $this->actors['late']['id']])['status'];
        $this->assertSame(['no_visible_record', 'no_registration', 'exempt'], [$late('2026-10-03'), $late('2026-10-04'), $late('2026-10-05')]);
        // A genuine audit of the right type about another person, or a snapshot row off the activation instant, proves nothing.
        $activated = fn (string $actor): int => (int) $this->database->table('audit_events')->where('event_type', 'user.activated')->where('subject_id', $this->actors[$actor]['id'])->value('id');
        $own = $this->database->table('attendance_user_eligibility_changes')->where('user_id', $this->actors['late']['id'])->where('source', 'account_activated');
        (clone $own)->update(['source_audit_event_id' => $activated('lead')]);
        $this->assertSame('no_visible_record', $late('2026-10-04'));
        (clone $own)->update(['source_audit_event_id' => $activated('late')]);
        $this->assertSame('no_registration', $late('2026-10-04'));
        // An untracked change of the live account: its open-ended tail is no longer extrapolated.
        $this->database->table('users')->where('id', $this->actors['late']['id'])->update(['current_department_id' => $this->actors['head']['department']]);
        $this->assertSame(['no_visible_record', 'no_visible_record'], [$late('2026-10-04'), $late('2026-10-05')]);

        // An untracked department change, then a row whose audit event is not its own command's: both unknown.
        $head = fn (): string => $reads->day($this->actors['hr']['session'], ['work_date' => '2026-10-03', 'user_id' => $this->actors['head']['id']])['status'];
        $this->assertSame('no_registration', $head());
        $this->database->table('departments')->where('id', $this->actors['head']['department'])->update(['status' => 'inactive']);
        $this->assertSame('no_visible_record', $head());
        $this->database->table('departments')->where('id', $this->actors['head']['department'])->update(['status' => 'active']);
        $this->assertSame('no_registration', $head());
        $snapshot = $this->database->table('attendance_user_eligibility_changes')->where('user_id', $this->actors['head']['id'])->where('source', 'activation_snapshot');
        $at = (clone $snapshot)->value('effective_at');
        (clone $snapshot)->update(['effective_at' => $this->utc('2026-10-02 06:00:01')]);
        $this->assertSame('no_visible_record', $head());
        (clone $snapshot)->update(['effective_at' => $at]);
        $this->assertSame('no_registration', $head());
        $created = (int) $this->database->table('audit_events')->where('event_type', 'user.created')->where('subject_id', $this->actors['late']['id'])->value('id');
        $this->database->table('attendance_user_eligibility_changes')->where('user_id', $this->actors['head']['id'])->update(['source_audit_event_id' => $created]);
        $this->assertSame('no_visible_record', $head());
    }

    public function test_head_reports_and_names_stay_inside_the_proven_historical_department(): void
    {
        $this->timeline();
        $reports = app(AttendanceDailyReport::class);
        $reads = app(AttendanceReads::class);
        $screens = app(AttendanceScreens::class);
        $statuses = fn (array $report): array => array_column(array_map(fn (array $day): array => [$day['user_id'], $day['status']], $report['days']), 1, 0);

        // The staff department's head sees the proven empty day of its member; the intraday account is not listed.
        $lead = $statuses($reports->forStaff($this->actors['lead']['session'], ['work_date' => '2026-10-03']));
        $this->assertSame('no_registration', $lead[$this->staff['id']]);
        $this->assertArrayNotHasKey($this->actors['late']['id'], $lead);
        $names = $screens->names($this->actors['lead']['session'], false, false, [$this->staff['id']], [$this->staff['department']], '2026-10-03');
        $this->assertSame([$this->staff['id']], array_keys($names['users']));
        $this->assertSame([$this->staff['department']], array_keys($names['departments']));
        // A person without any session is named only through a date proving them in scope; choices stay session-based.
        $late = $this->actors['late']['id'];
        $this->assertSame([], $screens->names($this->actors['lead']['session'], false, false, [$late], [])['users']);
        $this->assertSame([], $screens->names($this->actors['lead']['session'], false, false, [$late], [], '2026-10-03')['users']);
        $this->assertSame([$late], array_keys($screens->names($this->actors['lead']['session'], false, false, [$late], [], '2026-10-04')['users']));
        $choices = array_map(fn (object $row): int => (int) $row->id, $screens->choices($this->actors['lead']['session'], false, ''));
        $this->assertContains($this->staff['id'], $choices);
        $this->assertNotContains($late, $choices);
        // A report period adds exactly the people proven required on its closed dates, in the head's department only.
        $ids = fn (array $rows): array => array_map(fn (object $row): int => (int) $row->id, $rows);
        $this->assertContains($late, $ids($screens->choices($this->actors['lead']['session'], false, '', ['2026-10-03', '2026-10-04'])));
        $this->assertNotContains($late, $ids($screens->choices($this->actors['lead']['session'], false, '', ['2026-10-03'])));
        $this->assertNotContains($late, $ids($screens->choices($this->actors['lead']['session'], false, '', ['2026-10-06'])));
        $cross = $ids($screens->choices($this->actors['head']['session'], false, '', ['2026-10-03', '2026-10-04']));
        $this->assertSame([[], [$this->actors['head']['id']]], [array_values(array_intersect($cross, [$this->staff['id'], $late])), array_values(array_intersect($cross, [$this->actors['head']['id']]))]);
        // An Employee has no person choices and names only itself, whatever the date.
        $this->forbidden(fn () => $screens->choices($this->actors['staff']['session'], false, '', ['2026-10-04']));
        $this->assertSame([], $screens->names($this->actors['staff']['session'], false, false, [$late], [], '2026-10-04')['users']);
        // A department-only view of a worked day stays partial, never a full-day deficit.
        $this->assertSame('partial_view', $reads->day($this->actors['lead']['session'], ['work_date' => '2026-10-04', 'user_id' => $this->staff['id']])['status']);

        // Another department's head: no listing, no requirement and no name for the staff member.
        $other = $statuses($reports->forStaff($this->actors['head']['session'], ['work_date' => '2026-10-03']));
        $this->assertArrayNotHasKey($this->staff['id'], $other);
        $this->assertSame('no_registration', $other[$this->actors['head']['id']]);
        $cross = $reads->day($this->actors['head']['session'], ['work_date' => '2026-10-03', 'user_id' => $this->staff['id']]);
        $this->assertSame(['no_visible_record', null, null], [$cross['status'], $cross['required_regular_seconds'], $cross['regular_deficit_seconds']]);
        $this->assertSame([], $screens->names($this->actors['head']['session'], false, false, [$this->staff['id']], [$this->staff['department']], '2026-10-03')['users']);

        // HR and the Owner list everyone proven; the current, unclosed day lists nobody without a session.
        $hr = $statuses($reports->forStaff($this->actors['hr']['session'], ['work_date' => '2026-10-03']));
        $this->assertSame('no_registration', $hr[$this->staff['id']]);
        $this->assertArrayNotHasKey($this->actors['hr']['id'], $hr);
        $this->assertSame($hr, $statuses($reports->forOwner($this->session, ['work_date' => '2026-10-03'])));
        $this->assertSame([], $reports->forOwner($this->session, ['work_date' => '2026-10-06'])['days']);

        // A revoked head reads nothing.
        $this->database->table('users')->where('id', $this->actors['lead']['id'])->update(['current_role_id' => $this->database->table('roles')->where('key', 'employee')->value('id')]);
        foreach ([fn () => $reports->forStaff($this->actors['lead']['session'], ['work_date' => '2026-10-03']),
            fn () => $screens->choices($this->actors['lead']['session'], false, '', ['2026-10-04'])] as $read) {
            try {
                $read();
                $this->fail('A revoked head must read nothing.');
            } catch (AuthorizationException|ValidationException) {
                // Forbidden, or the changed account's login ended; either way nothing is returned.
            }
        }
    }

    /** The actual Owner screens: a never-registered employee is choosable for the month, listed, linked and named. */
    public function test_owner_screens_reach_a_person_who_never_registered(): void
    {
        $this->timeline();
        $late = $this->actors['late'];
        $this->signInHttp();
        $items = fn (string $query): array => array_column($this->httpRequest('/owner/attendance/options?lang=en&q='.$late['code'].$query)->assertOk()->json('items'), 'id');
        $this->assertSame([], $items(''));
        $this->assertSame([$late['id']], $items('&month=2026-10'));
        $this->assertSame([], $items('&work_date=2026-10-03'));
        $this->assertSame([$late['id']], $items('&work_date=2026-10-04'));
        $this->assertSame([], $items('&month=2026-13'));

        $this->httpRequest('/owner/attendance/month?lang=en&month=2026-10&user='.$late['id'])->assertOk()
            ->assertSee('data-attendance-month="ready"', false)->assertSee('data-month-day="no_registration"', false)
            ->assertSee('data-month-total="required">'.__('attendance_ui.undetermined', [], 'en').'<', false)->assertSee($late['code'])
            ->assertSee('/owner/attendance/options?lang=en&amp;month=2026-10', false);
        $this->httpRequest('/owner/attendance/report?lang=ar&work_date=2026-10-04')->assertOk()
            ->assertSee('data-report-person="'.$late['id'].'" data-report-status="no_registration"', false)->assertSee($late['code']);
        $this->httpRequest('/owner/attendance/day?lang=en&work_date=2026-10-04&user='.$late['id'])->assertOk()
            ->assertSee($late['code'])->assertSee(__('attendance_ui.duration', ['hours' => 8, 'minutes' => '00'], 'en'));
    }

    /**
     * Accounts before the activation at exactly 2026-10-02 06:00, one account created mid-day on the 3rd, nine hours worked
     * on the 4th, a company holiday on the 5th; "now" is the 6th at 10:00.
     */
    private function timeline(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->member('lead', 'department_head', $this->staff['department']);
        $this->member('head', 'department_head', $this->department('OPS'));
        $this->moveTo('2026-10-02 06:00:00');
        $this->assertTrue(app(EligibilityHistory::class)->activate()['activated']);
        $this->moveTo('2026-10-03 10:00:00');
        $this->member('late', 'employee', $this->staff['department']);
        $this->moveTo('2026-10-04 08:00:00');
        $started = $this->clockIn();
        $this->moveTo('2026-10-04 17:00:00');
        $this->clockOut($started);
        app(AttendanceExceptions::class)->create($this->actors['hr']['session'], $this->key(), ['exception_type' => 'official_holiday', 'scope' => 'company',
            'start_work_date' => '2026-10-05', 'end_work_date' => '2026-10-05', 'reason' => 'عطلة رسمية']);
        $this->moveTo('2026-10-06 10:00:00');
    }
}
