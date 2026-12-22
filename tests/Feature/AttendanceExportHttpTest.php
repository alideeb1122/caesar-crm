<?php

namespace Tests\Feature;

use App\Attendance\Exports\AttendanceExportWorker;
use Tests\Support\AttendanceExportTestCase;

/** ATT6-INTEGRATION export screens over real logins, real clock commands and MariaDB; nothing in the domain is mocked. */
class AttendanceExportHttpTest extends AttendanceExportTestCase
{
    private function staffHttp(string $code): void
    {
        $this->enableHttp();
        $this->httpRequest('/login?lang=en')->assertOk();
        $this->httpRequest('/login?lang=en', ['account_code' => $code, 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'en']));
    }

    private function switchTo(string $code): void
    {
        $this->httpRequest('/staff/logout?lang=en', [])->assertRedirect(route('login', ['lang' => 'en']));
        $this->staffHttp($code);
    }

    public function test_an_employee_exports_its_month_downloads_it_and_a_repeat_replays(): void
    {
        $this->worked('staff');
        $this->member('colleague', 'employee', $this->staff['department']);
        $this->staffHttp($this->staff['account_code']);
        $month = $this->httpRequest('/staff/attendance/month?lang=en&month=2026-10')->assertOk()->assertSee('id="attendance-export"', false)
            ->assertSee(e(route('staff.attendance.exports.store', ['lang' => 'en'])), false)->assertSee(__('attendance_exports.form_help', [], 'en'));
        preg_match('/name="idempotency_key" value="([A-Za-z0-9-]{16,64})"/', $month->getContent(), $key);
        $this->assertNotEmpty($key);

        // A refused submission returns to the report with its message and the same attempt key.
        $this->httpRequest('/staff/attendance/exports?lang=en', ['kind' => 'monthly', 'month' => '2026-10', 'idempotency_key' => $key[1], 'format' => 'docx'])
            ->assertRedirect(route('staff.attendance.month', ['lang' => 'en', 'month' => '2026-10']).'#attendance-export');
        $this->httpRequest('/staff/attendance/month?lang=en&month=2026-10')->assertOk()->assertSee(__('attendance_exports.input_invalid', [], 'en'))
            ->assertSee('value="'.$key[1].'"', false);
        $this->assertSame(0, $this->database->table('attendance_export_requests')->count());

        $post = ['kind' => 'monthly', 'month' => '2026-10', 'idempotency_key' => $key[1], 'format' => 'xlsx'];
        $this->httpRequest('/staff/attendance/exports?lang=en', $post)->assertStatus(303);
        $id = (int) $this->database->table('attendance_export_requests')->value('id');
        $this->httpRequest('/staff/attendance/exports/'.$id.'?lang=en')->assertOk()->assertSee(__('attendance_exports.ready_now', [], 'en'))
            ->assertSee('data-attendance-export="ready"', false)->assertSee(e(route('staff.attendance.exports.download', ['id' => $id, 'lang' => 'en'])), false);
        $download = $this->httpRequest('/staff/attendance/exports/'.$id.'/download?lang=en')->assertOk();
        $this->assertStringContainsString('attachment; filename=caesar-attendance-monthly-2026-10.xlsx', (string) $download->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $download->headers->get('Content-Type'));

        $this->httpRequest('/staff/attendance/exports?lang=en', $post)->assertRedirect(route('staff.attendance.exports.show', ['id' => $id, 'lang' => 'en']));
        $this->httpRequest('/staff/attendance/exports/'.$id.'?lang=en')->assertOk()->assertSee(__('attendance_exports.replayed', [], 'en'));
        $this->assertSame(1, $this->database->table('attendance_export_requests')->count());
        $this->httpRequest('/staff/attendance/exports?lang=en')->assertOk()->assertSee('data-export-id="'.$id.'" data-export-state="ready"', false);
        $this->httpRequest('/staff/notifications?lang=en')->assertOk()->assertSee(__('attendance_exports.notice_ready', [], 'en'))->assertSee(__('attendance_exports.open_request', [], 'en'))
            ->assertSee(e(route('staff.attendance.exports.show', ['id' => $id, 'lang' => 'en'])), false)->assertDontSee(__('attendance_notices.open', [], 'en'));
        // Daily reports are not an employee's: the screen and the request are both refused.
        $this->httpRequest('/staff/attendance/exports?lang=en', ['kind' => 'daily', 'work_date' => '2026-10-04', 'idempotency_key' => $this->key(), 'format' => 'xlsx'])->assertForbidden();

        $this->switchTo($this->actors['colleague']['code']);
        $this->httpRequest('/staff/attendance/exports/'.$id.'?lang=en')->assertNotFound();
        $this->httpRequest('/staff/attendance/exports/'.$id.'/download?lang=en')->assertNotFound();
        $this->httpRequest('/staff/attendance/exports/'.$id.'/retry?lang=en', [])->assertNotFound();
        $this->httpRequest('/staff/attendance/exports?lang=en')->assertOk()->assertSee('data-attendance-exports-empty', false);
    }

    public function test_a_failed_export_shows_its_reason_and_is_retried_once_per_click(): void
    {
        $this->worked('staff');
        $this->staffHttp($this->staff['account_code']);
        // A genuine refusal: less free memory than the PDF budget needs, so the guard fails the request instead of cutting it.
        $limit = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 25165824));
        try {
            $this->httpRequest('/staff/attendance/exports?lang=en', ['kind' => 'monthly', 'month' => '2026-10', 'idempotency_key' => $this->key(), 'format' => 'pdf'])->assertStatus(303);
        } finally {
            ini_set('memory_limit', $limit);
        }
        $id = (int) $this->database->table('attendance_export_requests')->value('id');
        $this->httpRequest('/staff/attendance/exports/'.$id.'?lang=en')->assertOk()->assertSee(__('attendance_exports.failed_now', [], 'en'))
            ->assertSee('data-export-failure="too_large_for_pdf"', false)->assertSee(__('attendance_exports.failures.too_large_for_pdf', [], 'en'))->assertSee(e(route('staff.attendance.exports.retry', ['id' => $id, 'lang' => 'en'])), false)
            ->assertDontSee('data-export-download', false);
        $this->httpRequest('/staff/attendance/exports/'.$id.'/download?lang=en')->assertRedirect(route('staff.attendance.exports.show', ['id' => $id, 'lang' => 'en']));
        $this->httpRequest('/staff/attendance/exports/'.$id.'/retry?lang=en', [])->assertRedirect(route('staff.attendance.exports.show', ['id' => $id, 'lang' => 'en']));
        $this->httpRequest('/staff/attendance/exports/'.$id.'?lang=en')->assertOk()->assertSee(__('attendance_exports.retried', [], 'en'))
            ->assertSee('data-attendance-export="queued"', false)->assertSee('data-export-refresh', false);
        $this->httpRequest('/staff/attendance/exports/'.$id.'/retry?lang=en', []);
        $this->httpRequest('/staff/attendance/exports/'.$id.'?lang=en')->assertSee(__('attendance_exports.already_queued', [], 'en'));
        $this->assertSame(1, (int) $this->database->table('attendance_export_requests')->where('id', $id)->value('retries'));
        $this->assertSame(1, app(AttendanceExportWorker::class)->work(5)['ready']);
    }

    public function test_a_department_head_can_export_its_own_month_without_an_explicit_person(): void
    {
        $this->recorder('department_head');
        $this->worked('staff');
        $this->staffHttp($this->actors['staff']['code']);
        $this->httpRequest('/staff/attendance/exports?lang=en', [
            'kind' => 'monthly', 'month' => '2026-10', 'format' => 'xlsx', 'idempotency_key' => $this->key(),
        ])->assertStatus(303);
        $export = $this->database->table('attendance_export_requests')->sole();
        $this->assertSame($this->actors['staff']['id'], (int) $export->subject_user_id);
        $this->assertSame('ready', $export->state);
    }

    public function test_the_owner_exports_from_the_report_and_its_bell_stays_calendar_only(): void
    {
        $this->worked('staff');
        $this->signInHttp();
        $report = $this->httpRequest('/owner/attendance/report?lang=en&work_date=2026-10-04')->assertOk()->assertSee('id="attendance-export"', false)
            ->assertSee(e(route('owner.attendance.exports.store', ['lang' => 'en'])), false);
        preg_match('/name="idempotency_key" value="([A-Za-z0-9-]{16,64})"/', $report->getContent(), $key);
        $this->httpRequest('/owner/attendance/exports?lang=en', ['kind' => 'daily', 'work_date' => '2026-10-04', 'idempotency_key' => $key[1], 'format' => 'pdf'])->assertStatus(303);
        $id = (int) $this->database->table('attendance_export_requests')->value('id');
        $this->httpRequest('/owner/attendance/exports/'.$id.'?lang=en')->assertOk()->assertSee('data-attendance-export="ready"', false)
            ->assertSee(__('attendance_exports.owner_note', [], 'en'));
        $this->assertSame('application/pdf', $this->httpRequest('/owner/attendance/exports/'.$id.'/download?lang=en')->assertOk()->headers->get('Content-Type'));
        $this->httpRequest('/owner/notifications/summary')->assertOk()->assertExactJson(['unread_calendar' => 0, 'argo_followups' => 0]);
        $this->assertSame(0, $this->database->table('notification_events')->whereNotNull('attendance_export_request_id')->count());
        // The staff route is not the Owner's.
        $this->httpRequest('/staff/attendance/exports/'.$id.'?lang=en')->assertRedirect();
    }
}
