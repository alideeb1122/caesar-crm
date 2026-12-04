<?php

namespace Tests\Feature;

use Tests\Support\AttendanceTestCase;

class AttendanceExceptionHttpTest extends AttendanceTestCase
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
        }
        parent::tearDown();
    }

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
        return array_replace(['idempotency_key' => $this->key(), 'scope' => 'company', 'exception_type' => 'official_holiday',
            'start_work_date' => '2026-11-02', 'end_work_date' => '2026-11-03', 'reason' => 'Approved <b>holiday</b>'], $changes);
    }

    public function test_hr_creates_and_cancels_an_exception_and_old_tab_replay_keeps_one_audited_record(): void
    {
        $this->hrHttp();
        $url = '/staff/attendance/hr/exceptions?lang=en&from=2026-11-01&to=2026-11-30';
        $this->httpRequest($url)->assertOk()->assertSee(__('attendance_exceptions.title', [], 'en'))->assertSee('name="idempotency_key"', false);
        $form = $this->form();
        $this->httpRequest('/staff/attendance/hr/exceptions/create?lang=en', $form)->assertStatus(303);
        $this->httpRequest('/staff/attendance/hr/exceptions/create?lang=en', $form)->assertStatus(303);
        $this->assertSame(1, $this->database->table('attendance_calendar_exceptions')->count());
        $page = $this->httpRequest($url)->assertOk()->assertSee(e($form['reason']), false)->assertDontSee($form['reason'], false);
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $id = (int) $this->database->table('attendance_calendar_exceptions')->value('id');
        $cancel = ['idempotency_key' => $this->key(), 'id' => (string) $id, 'reason' => 'Cancelled by HR'];
        $this->httpRequest('/staff/attendance/hr/exceptions/cancel?lang=en', $cancel)->assertStatus(303);
        $this->httpRequest('/staff/attendance/hr/exceptions/cancel?lang=en', $cancel)->assertStatus(303);
        $this->httpRequest($url)->assertOk()->assertSee(__('attendance_exceptions.cancelled', [], 'en'))->assertSee($cancel['reason']);
        $this->assertSame(2, $this->database->table('audit_events')->where('subject_type', 'attendance_exception')->count());
        $this->assertSame(0, $this->database->table('attendance_events')->count());
        $this->httpRequest('/staff/attendance/hr/exceptions?lang=en&from[]=bad')->assertStatus(422);
    }

    public function test_lost_create_answer_is_checked_or_retried_under_the_original_key(): void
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
        $this->httpRequest('/staff/attendance/hr/exceptions/create?lang=en', $form)->assertStatus(303);
        $this->assertIsArray($saved);
        $this->assertStringContainsString($form['idempotency_key'], implode('', $saved));
        foreach (['retry', 'check'] as $action) {
            foreach ($saved as $path => $contents) {
                file_put_contents($path, $contents);
            }
            $this->httpRequest('/staff/attendance/hr/exceptions?lang=en')->assertOk()->assertSee(__('attendance_hr_ui.pending_title', [], 'en'));
            $this->httpRequest('/staff/attendance/hr/pending?lang=en', ['idempotency_key' => $form['idempotency_key'], 'action' => $action])->assertStatus(303);
            $this->httpRequest('/staff/attendance/hr/exceptions?lang=en')->assertOk()->assertDontSee(__('attendance_hr_ui.pending_title', [], 'en'));
        }
        $this->assertSame(1, $this->database->table('attendance_calendar_exceptions')->count());
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'attendance.exception.create')->count());
    }

    public function test_person_picker_and_department_scope_keep_the_actual_targets_and_refuse_non_hr_writes(): void
    {
        $this->hrHttp();
        $url = '/staff/attendance/hr/exceptions?lang=en&scope=users&user='.$this->staff['id'];
        $this->httpRequest($url)->assertOk()->assertSee('name="user_ids[]" value="'.$this->staff['id'].'"', false);
        $this->httpRequest('/staff/attendance/hr/exceptions/create?lang=en', $this->form(['scope' => 'departments', 'department_ids' => [(string) $this->staff['department']]]))->assertStatus(303);
        $this->assertSame($this->staff['department'], (int) $this->database->table('attendance_exception_departments')->value('department_id'));
        $this->httpRequest('/staff/attendance/hr/exceptions?lang=en&scope=departments')->assertOk()->assertSee('name="department_ids[]"', false);
        $this->httpRequest('/staff/logout?lang=en', [])->assertRedirect(route('login', ['lang' => 'en']));
        $this->staffHttp($this->staff['account_code']);
        $this->httpRequest('/staff/attendance/hr/exceptions?lang=en')->assertForbidden();
        $this->httpRequest('/staff/attendance/hr/exceptions/create?lang=en', $this->form())->assertForbidden();
        $this->assertSame(1, $this->database->table('attendance_calendar_exceptions')->count());
    }

    public function test_invalid_create_preserves_department_choices_and_future_success_keeps_the_affected_row_visible(): void
    {
        $this->hrHttp();
        $form = $this->form(['scope' => 'departments', 'department_ids' => [(string) $this->staff['department']],
            'start_work_date' => '2027-02-01', 'end_work_date' => 'invalid']);
        $rejected = $this->httpRequest('/staff/attendance/hr/exceptions/create?lang=en', $form)->assertStatus(303);
        $page = $this->httpRequest($rejected->headers->get('Location'))->assertOk();
        $this->assertSame(1, preg_match('/name="department_ids\[\]" value="'.$this->staff['department'].'"[^>]*checked/', $page->getContent()));
        $this->assertSame(0, $this->database->table('attendance_calendar_exceptions')->count());
        $form['end_work_date'] = '2027-02-02';
        $accepted = $this->httpRequest('/staff/attendance/hr/exceptions/create?lang=en', $form)->assertStatus(303);
        $this->assertStringContainsString('from=2027-02-01', $accepted->headers->get('Location'));
        $this->httpRequest($accepted->headers->get('Location'))->assertOk()->assertSee('2027-02-01')->assertSee(e($form['reason']), false);
    }
}
