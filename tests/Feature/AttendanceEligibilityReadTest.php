<?php

namespace Tests\Feature;

use App\Attendance\AttendanceCorrections;
use App\Attendance\AttendanceDailyReport;
use App\Attendance\AttendanceEligibility;
use App\Attendance\AttendanceExceptions;
use App\Attendance\AttendanceMissingRegistrations;
use App\Attendance\AttendanceReads;
use App\Attendance\AttendanceScreens;
use App\Dashboards\DashboardPeriod;
use App\Dashboards\ExecutiveSummary;
use App\Identity\EligibilityHistory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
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
            foreach (['attendance_exception_users', 'attendance_exception_departments', 'attendance_calendar_exceptions'] as $table) {
                $this->database->table($table)->delete();
            }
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

    /** The executive no_registration figure is the department aggregate of the authorized day reads, never more. */
    public function test_executive_missing_registrations_are_the_proven_subset_of_the_day_reads(): void
    {
        $this->timeline();
        $reads = app(AttendanceReads::class);
        $summary = app(ExecutiveSummary::class);
        $visa = $this->staff['department'];
        $ops = $this->actors['head']['department'];
        $period = ['period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-06'];
        $owner = fn (array $query = []): array => $summary->forOwner($this->session, $period + $query)['attendance']['no_registration'];
        $figures = fn (array $read): array => [$read['current']['proven_person_days'], $read['current']['known_not_recorded_days']];
        // The Owner's day reads of every recorder over the period, counted by the department proving each no_registration day.
        $days = function () use ($reads): array {
            $missing = [];
            foreach (['staff', 'lead', 'late', 'head'] as $name) {
                foreach (['01', '02', '03', '04', '05', '06'] as $day) {
                    $read = $reads->dayForOwner($this->session, ['work_date' => '2026-10-'.$day, 'user_id' => $this->actors[$name]['id']]);
                    if ($read['status'] === 'no_registration') {
                        $missing[$read['proven_department_id']] = ($missing[$read['proven_department_id']] ?? 0) + 1;
                    }
                }
            }

            return $missing;
        };
        $agree = function (array $visaFigures, array $opsFigures) use ($owner, $figures, $summary, $days, $period, $visa, $ops): void {
            $this->assertSame([$visaFigures, $opsFigures], [$figures($owner(['department' => 'VISA'])), $figures($owner(['department' => 'OPS']))]);
            $this->assertSame($visaFigures, $figures($summary->forHead($this->actors['lead']['session'], $period)['attendance']['no_registration']));
            $all = $figures($owner());
            $this->assertSame($visaFigures[0] + $opsFigures[0], $all[0]);
            $this->assertSame(array_filter([$visa => $visaFigures[1], $ops => $opsFigures[1]]), $days());
            $this->assertSame(array_sum($days()), (int) $all[1]);
        };

        // The 1st ends at the activation and the 6th is open: neither counts. Staff worked the 4th, the 5th is a company holiday,
        // the late account is proven from the 4th only; days before the activation give the comparison no cohort at all.
        $agree([10, 6], [4, 3]);
        $read = $owner();
        $this->assertSame(['proven_subset', 'closed_whole_day_proof', ['proven_person_days' => 0, 'known_not_recorded_days' => null]],
            [$read['scope'], $read['basis'], $read['comparison']]);
        $this->assertSame([0, null], $figures($owner(['department' => 'HR'])));
        // A known cohort that all worked or was exempt reads zero; the open day is no cohort, so null.
        $today = $summary->forOwner($this->session, ['period' => 'today'])['attendance']['no_registration'];
        $this->assertSame([['proven_person_days' => 0, 'known_not_recorded_days' => null], ['proven_person_days' => 4, 'known_not_recorded_days' => 0]],
            [$today['current'], $today['comparison']]);

        // Department and person exemptions apply to the proven department or person; a cancelled one no longer does.
        $exceptions = app(AttendanceExceptions::class);
        $holiday = $exceptions->create($this->actors['hr']['session'], $this->key(), ['exception_type' => 'emergency', 'scope' => 'departments',
            'department_ids' => [$visa], 'start_work_date' => '2026-10-03', 'end_work_date' => '2026-10-03', 'reason' => 'طارئ']);
        $exceptions->create($this->actors['hr']['session'], $this->key(), ['exception_type' => 'emergency', 'scope' => 'users',
            'user_ids' => [$this->actors['head']['id']], 'start_work_date' => '2026-10-02', 'end_work_date' => '2026-10-02', 'reason' => 'إجازة']);
        $agree([10, 4], [4, 2]);
        $exceptions->cancel($this->actors['hr']['session'], $this->key(), ['id' => $holiday['id'], 'reason' => 'إلغاء']);
        $agree([10, 6], [4, 2]);

        // HR's attested session for the VISA head in another department makes that proven day not empty, and adds nothing to
        // that department's cohort; voiding it keeps the day recorded.
        $corrections = app(AttendanceCorrections::class);
        $added = $corrections->addSession($this->actors['hr']['session'], $this->key(), ['user_id' => $this->actors['lead']['id'], 'department_id' => $ops,
            'type' => 'regular', 'start_at_utc' => $this->utc('2026-10-03 08:00'), 'end_at_utc' => $this->utc('2026-10-03 16:00'),
            'eligible_attestation' => true, 'reason' => 'إقرار بفترة عمل منسية في قسم آخر']);
        $agree([10, 5], [4, 2]);
        $voided = $corrections->voidSession($this->actors['hr']['session'], $this->key(), ['session_id' => $added['session']['id'],
            'version' => $added['session']['version'], 'reason' => 'إلغاء احتساب الفترة مع حفظ تاريخها']);
        $this->assertSame('voided', $voided['session']['status']);
        $agree([10, 5], [4, 2]);
        // An untracked live change ends the late account's proof: unknown, not absent, in either department.
        $this->database->table('users')->where('id', $this->actors['late']['id'])->update(['current_department_id' => $ops]);
        $agree([8, 4], [4, 2]);
        $this->database->table('departments')->where('id', $ops)->update(['status' => 'inactive']);
        $agree([8, 4], [0, null]);
    }

    /** One query for the longest dashboard period, the very rows of the per-date read, and no run beyond the bound. */
    public function test_missing_registrations_read_a_bounded_run_in_one_query(): void
    {
        $this->timeline();
        $now = $this->database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $eligibility = app(AttendanceEligibility::class);
        $ids = $this->database->table('departments')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        $batched = $eligibility->requiredBetween('2026-09-30', '2026-10-06', $now)->get()
            ->map(fn (object $row): string => $row->work_date.':'.$row->user_id.':'.$row->department_id)->sort()->values()->all();
        $daily = [];
        foreach (['09-30', '10-01', '10-02', '10-03', '10-04', '10-05', '10-06'] as $date) {
            foreach ($eligibility->required('2026-'.$date, $now)->get() as $row) {
                $daily[] = '2026-'.$date.':'.$row->user_id.':'.$row->department_id;
            }
        }
        sort($daily);
        $this->assertCount(14, $daily);
        $this->assertSame($daily, $batched);

        $this->assertSame(DashboardPeriod::MAX_DAYS, AttendanceEligibility::MAX_DAYS);
        $this->database->flushQueryLog();
        $this->database->enableQueryLog();
        $year = app(AttendanceMissingRegistrations::class)->forDepartments($ids, '2025-10-06', '2026-10-06', $now);
        $this->assertCount(1, $this->database->getQueryLog());
        $this->database->disableQueryLog();
        $this->assertSame(['proven_person_days' => 14, 'known_not_recorded_days' => 9], $year);

        $this->expectException(InvalidArgumentException::class);
        $eligibility->requiredBetween('2025-10-05', '2026-10-06', $now);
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
