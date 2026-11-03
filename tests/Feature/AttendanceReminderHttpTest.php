<?php

namespace Tests\Feature;

use Tests\Support\AttendanceTestCase;

/** HR reminder settings over real routes, staff logins, CSRF and MariaDB; nothing in the domain is mocked. */
class AttendanceReminderHttpTest extends AttendanceTestCase
{
    private function staffHttp(string $code): void
    {
        $this->enableHttp();
        $this->httpRequest('/login?lang=en')->assertOk();
        $this->httpRequest('/login?lang=en', ['account_code' => $code, 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'en']));
    }

    private function hrHttp(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-11-02 10:00:00');
        $this->staffHttp($this->actors['hr']['code']);
    }

    private function form(array $changes = []): array
    {
        return array_replace(['idempotency_key' => $this->key(), 'user_id' => (string) $this->staff['id'], 'effective_from' => '2026-11-02',
            'enabled' => '1', 'time' => '03:00', 'reason' => 'Night <b>shift</b> agreed'], $changes);
    }

    private function url(): string
    {
        return route('staff.attendance-hr.reminders', ['lang' => 'en', 'user' => $this->staff['id']]);
    }

    public function test_hr_saves_dated_versions_once_and_sees_the_escaped_history(): void
    {
        $this->hrHttp();
        $this->httpRequest('/staff/attendance/hr/reminders?lang=en')->assertOk()->assertSee(__('attendance_reminders.pick_person', [], 'en'));
        $page = $this->httpRequest($this->url())->assertOk()->assertSee('data-reminder-current="enabled"', false)
            ->assertSee(__('attendance_reminders.default', [], 'en'))->assertSee('min="2026-11-02"', false);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));

        $form = $this->form();
        $this->httpRequest('/staff/attendance/hr/reminders/set?lang=en', $form)->assertStatus(303)->assertRedirect($this->url());
        $this->httpRequest('/staff/attendance/hr/reminders/set?lang=en', $form)->assertStatus(303);
        $this->httpRequest($this->url())->assertOk()->assertSee(__('attendance_ui.replayed', [], 'en'));
        $this->assertSame(1, $this->database->table('attendance_reminder_settings')->count());
        $this->httpRequest($this->url())->assertOk()->assertSee(e($form['reason']), false)->assertDontSee($form['reason'], false)
            ->assertSee(__('attendance_reminders.at', ['time' => '03:00'], 'en'));

        // A disabled version ignores any submitted time; the same key with another payload is refused, never applied.
        $this->httpRequest('/staff/attendance/hr/reminders/set?lang=en', $this->form(['enabled' => '0', 'effective_from' => '2026-11-03', 'time' => '09:99']))->assertStatus(303);
        $this->assertSame([1, null], [(int) $this->database->table('attendance_reminder_settings')->where('enabled', 0)->count(),
            $this->database->table('attendance_reminder_settings')->where('enabled', 0)->value('local_reminder_time')]);
        $this->httpRequest('/staff/attendance/hr/reminders/set?lang=en', ['time' => '04:00'] + $form)->assertStatus(303);
        $this->httpRequest($this->url())->assertSee(__('attendance.idempotency_conflict', [], 'en'));
        $this->assertSame(2, $this->database->table('attendance_reminder_settings')->count());
        $this->assertSame(2, $this->database->table('audit_events')->where('event_type', 'attendance.reminder_setting_changed')->count());
    }

    public function test_invalid_input_and_past_dates_return_with_the_same_key_and_store_nothing(): void
    {
        $this->hrHttp();
        foreach ([['enabled' => 'maybe'], ['effective_from' => '2026-11-01'], ['time' => '24:00'], ['reason' => '   ']] as $changes) {
            $form = $this->form($changes);
            $back = $this->httpRequest('/staff/attendance/hr/reminders/set?lang=en', $form)->assertStatus(303)->headers->get('Location');
            $this->httpRequest($back)->assertSee(__('attendance_ui.check_fields', [], 'en'));
        }
        $this->assertSame(0, $this->database->table('attendance_reminder_settings')->count());
        $this->httpRequest('/staff/attendance/hr/reminders?lang=en&user[]=1')->assertStatus(422);
        $this->httpRequest('/staff/attendance/hr/reminders/set?lang=en', $this->form() + ['_token' => 'invalid'])->assertStatus(419);
    }

    public function test_lost_answer_is_checked_or_retried_under_the_original_key(): void
    {
        $this->hrHttp();
        $form = $this->form();
        $saved = null;
        $this->database->beforeExecuting(function (string $query) use (&$saved): void {
            if ($saved === null && str_starts_with($query, 'insert into `command_attempts`')) {
                $saved = [];
                foreach (glob($this->sessionDirectory.'/*') ?: [] as $path) {
                    $saved[$path] = file_get_contents($path);
                }
            }
        });
        $this->httpRequest('/staff/attendance/hr/reminders/set?lang=en', $form)->assertStatus(303);
        $this->assertIsArray($saved);
        foreach (['retry', 'check'] as $action) {
            foreach ($saved as $path => $contents) {
                file_put_contents($path, $contents);
            }
            $this->httpRequest($this->url())->assertOk()->assertSee(__('attendance_hr_ui.pending_title', [], 'en'))->assertDontSee('reminders/set', false);
            $this->httpRequest('/staff/attendance/hr/pending?lang=en', ['idempotency_key' => $form['idempotency_key'], 'action' => $action])
                ->assertStatus(303)->assertRedirect($this->url());
            $this->httpRequest($this->url())->assertOk()->assertDontSee(__('attendance_hr_ui.pending_title', [], 'en'));
        }
        $this->assertSame(1, $this->database->table('attendance_reminder_settings')->count());
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'attendance.reminder.set')->count());
    }

    public function test_only_the_current_hr_role_reads_or_writes_and_the_owner_has_no_route(): void
    {
        $this->hrHttp();
        $this->httpRequest('/staff/attendance/hr?lang=en')->assertOk()->assertSee(e(route('staff.attendance-hr.reminders', ['lang' => 'en'])), false);
        $this->httpRequest('/staff/logout?lang=en', [])->assertRedirect(route('login', ['lang' => 'en']));
        $this->staffHttp($this->staff['account_code']);
        $this->httpRequest($this->url())->assertForbidden();
        $this->httpRequest('/staff/attendance/hr/reminders/set?lang=en', $this->form())->assertForbidden();
        $this->assertSame(0, $this->database->table('attendance_reminder_settings')->count());
        $this->httpRequest('/staff/logout?lang=en', [])->assertRedirect(route('login', ['lang' => 'en']));
        $this->signInHttp();
        $this->httpRequest('/owner/attendance/hr/reminders?lang=en')->assertNotFound();
    }
}
