<?php

namespace Tests\Feature;

use App\Attendance\AttendanceExceptions;
use App\Attendance\AttendanceReminders;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Tests\Support\AttendanceTestCase;

/** Missing clock-in reminders over real accounts, clock commands, HR settings and exceptions (D-121, D-138, D-172, D-272). */
class AttendanceRemindersTest extends AttendanceTestCase
{
    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('attendance_exception_users')->delete();
            $this->database->table('attendance_exception_departments')->delete();
            $this->database->table('attendance_calendar_exceptions')->delete();
        }
        parent::tearDown();
    }

    public function test_one_default_noon_reminder_per_day_only_for_people_required_to_record_now(): void
    {
        $this->recorder();
        $hrDepartment = $this->department('HR');
        $this->member('hr', 'hr', $hrDepartment);
        $this->member('hr_employee', 'employee', $hrDepartment);
        $this->member('working', 'employee', $this->staff['department']);
        $this->moveTo('2026-11-03 09:00:00');
        $this->clockIn('regular', 'working');

        $this->moveTo('2026-11-03 11:59:00');
        $this->assertSame(['sent' => 0, 'skipped' => 0, 'failed' => 0, 'reference' => null], $this->deliver());
        $this->moveTo('2026-11-03 12:00:00');
        // The employee and the Employee inside HR; never the HR role, the Owner or someone who already clocked in.
        $this->assertSame(2, $this->deliver()['sent']);
        $this->assertSame([$this->staff['id'], $this->actors['hr_employee']['id']], $this->recipients());
        $alert = $this->database->table('attendance_missing_checkin_alerts')->where('user_id', $this->staff['id'])->sole();
        $this->assertSame(['2026-11-03', null, $this->utc('2026-11-03 12:00:00'), $this->staff['department']],
            [$alert->work_date, $alert->reminder_setting_id, $alert->due_at_utc, (int) $alert->department_id]);
        $inbox = $this->database->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
            ->where('e.attendance_missing_checkin_id', $alert->id)->sole(['n.recipient_user_id', 'n.title_key', 'n.target_path', 'e.state', 'e.attendance_user_id']);
        $this->assertSame([$this->staff['id'], 'attendance_notices.missing_checkin', '/staff/attendance', 'open', $this->staff['id']],
            [(int) $inbox->recipient_user_id, $inbox->title_key, $inbox->target_path, $inbox->state, (int) $inbox->attendance_user_id]);

        // Later runs, the command itself and a clock-in afterwards never add a second reminder for the day.
        $this->tick(60);
        $this->assertSame(0, Artisan::call('attendance:missing-checkin', ['--limit' => '25']));
        $this->clockIn();
        $this->assertSame(0, $this->deliver()['sent']);
        $this->assertSame(2, $this->database->table('attendance_missing_checkin_alerts')->count());
        $this->assertSame(2, $this->database->table('notification_events')->where('kind', 'attendance_missing_checkin')->count());
    }

    public function test_an_active_exception_for_the_current_department_or_person_suppresses_the_reminder(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->member('other', 'employee', $other = $this->department('OTHER'));
        $this->moveTo('2026-11-03 08:00:00');
        app(AttendanceExceptions::class)->create($this->actors['hr']['session'], $this->key(), ['exception_type' => 'emergency', 'scope' => 'departments',
            'start_work_date' => '2026-11-03', 'end_work_date' => '2026-11-03', 'reason' => 'ظرف طارئ موثق للقسم', 'department_ids' => [$this->staff['department']]]);
        $this->moveTo('2026-11-03 12:30:00');
        $this->assertSame(1, $this->deliver()['sent']);
        $this->assertSame([$this->actors['other']['id']], $this->recipients());
        $this->assertSame($other, (int) $this->database->table('attendance_missing_checkin_alerts')->value('department_id'));
    }

    public function test_hr_dated_versions_apply_forward_only_and_an_early_time_ends_the_work_day(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-11-03 10:00:00');
        $reminders = app(AttendanceReminders::class);
        $hr = $this->actors['hr']['session'];
        $input = ['user_id' => $this->staff['id'], 'effective_from' => '2026-11-03', 'enabled' => true, 'time' => '03:00', 'reason' => 'وردية ليلية موثقة'];
        $first = $reminders->set($hr, $key = $this->key(), $input);
        $this->assertSame(['id' => $first['id'], 'replayed' => true], $reminders->set($hr, $key, $input));
        $this->assertSame(['id' => $first['id'], 'replayed' => true], $reminders->attempt($hr, $key));
        $this->refusedWith('idempotency_conflict', fn () => $reminders->set($hr, $key, ['time' => '04:00'] + $input));
        // D-138: a work date that already started is never reinterpreted.
        $this->assertReminderRefused(fn () => $reminders->set($hr, $this->key(), ['effective_from' => '2026-11-02'] + $input));
        $this->forbidden(fn () => $reminders->set($this->actors['staff']['session'], $this->key(), ['effective_from' => '2026-11-04'] + $input));
        $this->forbidden(fn () => $reminders->forHr($this->actors['staff']['session'], ['user_id' => $this->staff['id']]));

        // D-272: 03:00 belongs to the end of work date 2026-11-03, on the next civil date.
        $this->moveTo('2026-11-03 23:00:00');
        $this->assertSame(0, $this->deliver()['sent']);
        $this->moveTo('2026-11-04 03:00:00');
        $this->assertSame(1, $this->deliver()['sent']);
        $alert = $this->database->table('attendance_missing_checkin_alerts')->sole();
        $this->assertSame(['2026-11-03', $first['id'], $this->utc('2026-11-04 03:00:00')], [$alert->work_date, (int) $alert->reminder_setting_id, $alert->due_at_utc]);

        // A disabled version from the next work date on stops reminders without touching the sent one.
        $reminders->set($hr, $this->key(), ['effective_from' => '2026-11-04', 'enabled' => false, 'time' => null] + $input);
        $this->moveTo('2026-11-05 05:00:00');
        $this->assertSame(0, $this->deliver()['sent']);
        $read = $reminders->forHr($hr, ['user_id' => (string) $this->staff['id']]);
        $this->assertSame(['2026-11-04', ['id' => $read['versions'][0]['id'], 'enabled' => false, 'time' => null]], [$read['work_date'], $read['current']]);
        $this->assertSame([false, true], array_column($read['versions'], 'enabled'));
        $this->assertSame(1, $this->database->table('attendance_missing_checkin_alerts')->count());
        $this->assertSame(2, $this->database->table('audit_events')->where('event_type', 'attendance.reminder_setting_changed')->count());
    }

    public function test_a_full_batch_of_exempt_people_never_starves_a_later_eligible_person(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->member('exempt', 'employee', $this->staff['department']);
        $this->member('later', 'employee', $this->department('LATER'));
        $this->assertLessThan($this->actors['later']['id'], max($this->staff['id'], $this->actors['exempt']['id']));
        $this->moveTo('2026-11-03 08:00:00');
        app(AttendanceExceptions::class)->create($this->actors['hr']['session'], $this->key(), ['exception_type' => 'emergency', 'scope' => 'departments',
            'start_work_date' => '2026-11-03', 'end_work_date' => '2026-11-03', 'reason' => 'ظرف طارئ موثق للقسم', 'department_ids' => [$this->staff['department']]]);
        $this->moveTo('2026-11-03 12:30:00');

        // A limit of 2 equals the two exempt, lower IDs; they no longer take the places, and nothing fake is written for them.
        $this->assertSame(['sent' => 1, 'skipped' => 0, 'failed' => 0, 'reference' => null], app(AttendanceReminders::class)->deliverDue(2));
        $this->assertSame([$this->actors['later']['id']], $this->recipients());
        $this->assertSame(['sent' => 0, 'skipped' => 0, 'failed' => 0, 'reference' => null], app(AttendanceReminders::class)->deliverDue(2));
        $this->assertSame(1, $this->database->table('notification_events')->where('kind', 'attendance_missing_checkin')->count());
    }

    public function test_an_open_session_from_the_previous_work_date_suppresses_the_reminder_until_it_ends(): void
    {
        $this->recorder();
        $this->moveTo('2026-11-03 22:00:00');
        $night = $this->clockIn();
        $this->moveTo('2026-11-04 12:30:00');
        // Work date 2026-11-04 has no session of its own, but the 11-03 session is still open: no reminder.
        $this->assertSame(0, $this->deliver()['sent']);
        $this->clockOut($night);
        $this->assertSame('2026-11-03', $this->database->table('attendance_sessions')->where('user_id', $this->staff['id'])->value('effective_work_date'));
        // Once it really ended, the person is evaluated again for 11-04 and gets exactly one reminder.
        $this->tick(60);
        $this->assertSame(1, $this->deliver()['sent']);
        $this->assertSame('2026-11-04', $this->database->table('attendance_missing_checkin_alerts')->where('user_id', $this->staff['id'])->value('work_date'));
        $this->tick(60);
        $this->assertSame(0, $this->deliver()['sent']);
    }

    /** Damascus is UTC+03:00 in 2026; the offset comes from the timezone database. */
    public function test_the_due_instant_follows_the_06_00_boundary(): void
    {
        $this->assertSame('2026-11-01 03:00:00.000000', AttendanceReminders::dueAt('2026-11-01', '06:00'));
        $this->assertSame('2026-11-02 02:59:00.000000', AttendanceReminders::dueAt('2026-11-01', '05:59'));
        // D-272: midnight of the 2nd's work date is the end of that day, 2026-11-03 00:00 Damascus.
        $this->assertSame('2026-11-02 21:00:00.000000', AttendanceReminders::dueAt('2026-11-02', '00:00'));
    }

    private function deliver(): array
    {
        return app(AttendanceReminders::class)->deliverDue(25);
    }

    private function recipients(): array
    {
        return $this->database->table('attendance_missing_checkin_alerts')->orderBy('user_id')->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
    }

    private function refusedWith(string $message, callable $action): void
    {
        try {
            $action();
            $this->fail('The reminder command must be refused.');
        } catch (ValidationException $error) {
            $this->assertContains(__('attendance.'.$message), array_merge(...array_values($error->errors())));
        }
    }

    private function assertReminderRefused(callable $action): void
    {
        try {
            $action();
            $this->fail('The reminder command must be refused.');
        } catch (ValidationException $error) {
            $this->assertSame(['attendance_reminder'], array_keys($error->errors()));
        } catch (AuthorizationException) {
            $this->fail('HR is allowed; only the date is refused.');
        }
    }
}
