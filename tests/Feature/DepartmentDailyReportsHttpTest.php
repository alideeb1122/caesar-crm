<?php

namespace Tests\Feature;

use App\DepartmentReports\DepartmentReportDocument;
use App\DepartmentReports\DepartmentReportFiles;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Tests\Support\AttendanceTestCase;
use ZipArchive;

/**
 * DEPARTMENT-DAILY-REPORTS over real routes, logins, CSRF and MariaDB with synthetic accounts and rows only, at 10:00
 * Damascus on 2026-11-01. VISA: two requests created today, one of them issued today, one created yesterday and issued
 * today, and another department's request that never counts. HR: a night shift still open from yesterday's work date and a
 * morning shift. OPS has no figures at all. Mail goes to a scripted SMTP server (no network, no real mail).
 */
class DepartmentDailyReportsHttpTest extends AttendanceTestCase
{
    private DailyReportSmtpStream $smtp;

    private EsmtpTransport $transport;

    private ?string $httpUser = null;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(Route::has('staff.daily-report.store'));
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('mail.from', ['address' => 'crm-sender@example.test', 'name' => 'Caesar CRM']);
        $this->smtp = new DailyReportSmtpStream;
        $this->smtp->setTimeout(30);
        $this->transport = new EsmtpTransport('127.0.0.1', 2525, false, null, null, $this->smtp);
        Mail::mailer('smtp')->setSymfonyTransport($this->transport);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $files = app(DepartmentReportFiles::class);
            foreach ($this->database->table('department_daily_reports')->get(['docx_key', 'xlsx_key']) as $row) {
                foreach (['docx' => $row->docx_key, 'xlsx' => $row->xlsx_key] as $kind => $key) {
                    if ($key !== null) {
                        $files->discard($files->path($key, $kind));
                    }
                }
            }
            $this->database->table('report_copies')->delete();
            $this->database->table('report_recipients')->delete();
            $this->database->table('department_daily_reports')->delete();
            $this->database->table('visa_state_transitions')->delete();
            $this->database->table('visa_requests')->delete();
            $this->database->table('command_attempts')->where('command_type', 'visa_request.create')->delete();
        }
        if (isset($this->transport)) {
            $this->transport->stop();
        }
        parent::tearDown();
    }

    /** The day described above; nobody is signed in over HTTP yet. */
    private function day(): void
    {
        $this->recorder('department_head');
        $visa = $this->actors['staff']['department'];
        $this->database->table('departments')->where('id', $visa)->update(['name_ar' => 'قسم الفيزا الاصطناعي', 'name_en' => 'Synthetic Visa', 'display_order' => 1]);
        $this->member('employee', 'employee', $visa);
        $this->member('hr', 'hr', $this->department('HR'));
        $this->member('hr2', 'hr', $this->actors['hr']['department']);
        $this->member('ops', 'department_head', $this->department('OPS'));
        $this->database->table('departments')->where('id', $this->actors['hr']['department'])->update(['name_ar' => 'الموارد البشرية', 'name_en' => 'Human Resources', 'display_order' => 2]);
        $this->database->table('departments')->where('id', $this->actors['ops']['department'])->update(['name_ar' => 'قسم التشغيل', 'name_en' => 'Operations', 'display_order' => 3]);
        foreach (['staff' => 'رئيسة الفيزا', 'employee' => 'موظف الفيزا', 'hr' => 'موظفة الموارد', 'hr2' => 'زميل الموارد', 'ops' => 'رئيس التشغيل'] as $actor => $name) {
            $this->database->table('users')->where('id', $this->actors[$actor]['id'])->update(['display_name_ar' => $name, 'display_name_en' => $name.' EN']);
        }
        $this->moveTo('2026-10-31 23:00:00');
        $this->clockIn('regular', 'employee');
        $this->moveTo('2026-11-01 08:00:00');
        $morning = $this->clockIn('regular', 'ops');
        $this->moveTo('2026-11-01 09:00:00');
        $this->clockOut($morning, 'ops');
        $first = $this->visa('2026-11-01 08:10:00', $visa);
        $this->visa('2026-11-01 08:40:00', $visa);
        $yesterday = $this->visa('2026-10-31 16:00:00', $visa);
        $this->visa('2026-11-01 08:20:00', $this->actors['ops']['department']);
        $this->issued($first, '2026-11-01 09:10:00');
        $this->issued($yesterday, '2026-11-01 09:30:00');
        $this->moveTo('2026-11-01 10:00:00');
        $this->httpUser = null;
    }

    public function test_heads_and_hr_get_the_permanent_entry_and_nobody_else_reaches_it(): void
    {
        $this->day();
        foreach (['staff', 'hr', 'ops'] as $writer) {
            $this->http($writer);
            $home = $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee('data-daily-report-nav', false)->assertSee('data-daily-report-entry="none"', false)
                ->assertSee(__('department_reports.menu', [], 'ar'));
            $this->assertStringContainsString(route('staff.daily-report.index', ['lang' => 'ar']), $home->getContent());
            $this->httpRequest('/staff/daily-report?lang=ar')->assertOk()->assertSee('data-daily-report-form', false)
                ->assertSee(__('department_reports.fields.title', [], 'ar'))->assertSee(__('department_reports.fields.summary', [], 'ar'))
                ->assertSee(__('department_reports.fields.obstacles', [], 'ar'))->assertSee(__('department_reports.fields.facts', [], 'ar'))
                ->assertSee(__('department_reports.actions.send', [], 'ar'))->assertSee('2026-11-01');
        }
        $this->http('staff');
        $this->httpRequest('/staff/daily-report?lang=ar')->assertSee('value="التقرير اليومي — قسم الفيزا الاصطناعي — 2026-11-01"', false)->assertSee('رئيسة الفيزا');

        $this->http('employee');
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee('data-daily-report-nav', false)->assertDontSee('data-daily-report-entry', false);
        $this->httpRequest('/staff/daily-report?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/daily-report', ['lang' => 'ar', 'action' => 'save', 'title' => 'x', 'summary' => 'y', 'lock_version' => '0'])->assertForbidden();
        $this->assertSame(0, $this->database->table('department_daily_reports')->count());
    }

    public function test_a_draft_is_private_versioned_and_the_preview_shows_only_server_figures(): void
    {
        $this->day();
        $this->http('staff');
        // Posted numbers, departments or users are not fields of the form and change nothing.
        $this->httpRequest('/staff/daily-report', ['lang' => 'ar', 'action' => 'save', 'title' => 'تقرير الفيزا', 'summary' => 'أنجزنا الطلبات.', 'obstacles' => '',
            'lock_version' => '0', 'department_id' => (string) $this->actors['ops']['department'], 'visa_created' => '99', 'created_by_user_id' => (string) $this->actors['ops']['id']])
            ->assertRedirect(route('staff.daily-report.index', ['lang' => 'ar']));
        $draft = $this->database->table('department_daily_reports')->sole();
        $this->assertSame(['draft', 1, $this->actors['staff']['department'], $this->actors['staff']['id'], '2026-11-01', null],
            [$draft->status, (int) $draft->lock_version, (int) $draft->department_id, (int) $draft->created_by_user_id, $draft->report_date, $draft->obstacles_text]);
        $this->assertSame(0, $this->smtp->count());

        // A colleague's stale form (opened at version 0) is refused and never overwrites the saved text.
        $this->httpRequest('/staff/daily-report', ['lang' => 'ar', 'action' => 'save', 'title' => 'نسخة قديمة', 'summary' => 'نص قديم', 'lock_version' => '0'])
            ->assertRedirect(route('staff.daily-report.index', ['lang' => 'ar']));
        $this->httpRequest('/staff/daily-report?lang=ar')->assertSee(__('department_reports.refused.stale', [], 'ar'))->assertSee('value="نسخة قديمة"', false);
        $this->assertSame(['تقرير الفيزا', 1], [$this->database->table('department_daily_reports')->value('title'), (int) $this->database->table('department_daily_reports')->value('lock_version')]);

        $preview = $this->httpRequest('/staff/daily-report/preview?lang=ar')->assertOk()->assertSee('تقرير الفيزا')->assertSee('أنجزنا الطلبات.');
        $html = $preview->getContent();
        $this->assertStringContainsString('data-report-count="visa_created">2<', $html, 'Two created today in this department only; yesterday\'s and OPS\'s are not.');
        $this->assertStringContainsString('data-report-count="visa_issued">2<', $html, 'Issued today, whatever day each was created.');
        $this->assertStringContainsString('name="lock_version" value="1"', $html);
        $this->assertSame(1, substr_count($html, 'VIS-'.(700000 + 3)), 'Yesterday\'s request appears only as issued today.');
        $this->assertStringNotContainsString('زبون-سري-اصطناعي', $html, 'No customer name in the report.');

        // Drafts never reach the Owner or another department.
        $this->http('owner');
        $owner = $this->httpRequest('/owner/department-reports?lang=ar')->assertOk()->assertDontSee('تقرير الفيزا')->getContent();
        $this->assertStringContainsString('data-owner-report-department="'.$this->departmentCode('staff').'" data-owner-report-state="missing"', $owner);
        $this->http('ops');
        $this->httpRequest('/staff/daily-report?lang=ar')->assertOk()->assertDontSee('تقرير الفيزا');
        $this->httpRequest('/staff/daily-report/'.$draft->id.'?lang=ar')->assertNotFound();
    }

    public function test_sending_freezes_both_files_mails_the_owner_once_and_a_repeat_creates_nothing(): void
    {
        $this->day();
        $this->http('staff');
        $this->httpRequest('/staff/daily-report', ['lang' => 'ar', 'action' => 'save', 'title' => 'تقرير الفيزا', 'summary' => 'أنجزنا الطلبات.', 'obstacles' => 'تأخر مورد.', 'lock_version' => '0']);
        $this->httpRequest('/staff/daily-report/send', ['lang' => 'ar', 'lock_version' => '1'])->assertRedirect(route('staff.daily-report.index', ['lang' => 'ar']));
        $report = $this->database->table('department_daily_reports')->sole();
        $owner = $this->database->table('users')->where('account_code', $this->credentials['account_code'])->sole();
        $this->assertSame(['submitted', 'delivered', 1, (int) $owner->id, $this->actors['staff']['id']],
            [$report->status, $report->delivery_state, (int) $report->delivery_attempts, (int) $report->recipient_user_id, (int) $report->submitted_by_user_id]);
        $this->assertSame($this->utc('2026-11-01 10:00:00'), $report->submitted_at);
        $payload = json_decode($report->payload_json, true);
        $this->assertSame(hash('sha256', $report->payload_json), $report->payload_sha256);
        $this->assertSame(['visa_created' => 2, 'visa_issued' => 2], $payload['facts']['counts']);
        $this->assertSame(['تقرير الفيزا', 'أنجزنا الطلبات.', 'تأخر مورد.', 'رئيسة الفيزا', 'قسم الفيزا الاصطناعي'],
            [$payload['title'], $payload['summary'], $payload['obstacles'], $payload['submitter']['name_ar'], $payload['department']['name_ar']]);
        $this->assertNotNull($report->xlsx_key, 'Detail rows exist, so the spreadsheet does.');

        // One message to the Owner's verified address with exactly the two stored files.
        $this->assertSame(1, $this->smtp->count());
        [$recipient, $message] = $this->smtp->accepted[0];
        $this->assertSame($owner->recovery_email, $recipient);
        $attachments = $this->attachments($message);
        $this->assertSame([DepartmentReportDocument::MIME, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], array_keys($attachments));
        $this->assertSame($report->docx_sha256, hash('sha256', $attachments[DepartmentReportDocument::MIME]));
        $this->assertSame($report->xlsx_sha256, hash('sha256', $attachments['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']));
        $this->assertStringContainsString(route('owner.department-reports.show', ['id' => $report->id, 'lang' => 'ar']), quoted_printable_decode($message));
        $this->assertStringNotContainsString('زبون-سري-اصطناعي', quoted_printable_decode($message));

        $page = $this->httpRequest('/staff/daily-report?lang=ar')->assertOk()->assertSee('data-report-result="delivered"', false)->assertSee('data-daily-report-sent', false)
            ->assertDontSee('data-daily-report-form', false);
        $page->assertSee(route('staff.daily-report.file', ['id' => $report->id, 'kind' => 'docx', 'lang' => 'ar']), false);

        // A double click, the preview's form again or an edit: no second report, no second mail, no change.
        $this->httpRequest('/staff/daily-report/send', ['lang' => 'ar', 'lock_version' => '1'])->assertRedirect();
        $this->httpRequest('/staff/daily-report?lang=ar')->assertSee(__('department_reports.result.replayed', [], 'ar'));
        $this->httpRequest('/staff/daily-report', ['lang' => 'ar', 'action' => 'save', 'title' => 'تعديل', 'summary' => 'تعديل', 'lock_version' => '2'])->assertRedirect();
        $this->httpRequest('/staff/daily-report?lang=ar')->assertSee(__('department_reports.refused.already_sent', [], 'ar'));
        $this->assertSame(1, $this->database->table('department_daily_reports')->count());
        $this->assertSame(1, $this->smtp->count());
        $this->assertSame($report->payload_json, $this->database->table('department_daily_reports')->value('payload_json'));

        // Later rows never change the frozen files; the writer and the Owner download the same bytes that were mailed.
        $this->visa('2026-11-01 10:30:00', $this->actors['staff']['department']);
        $docx = $this->httpRequest('/staff/daily-report/'.$report->id.'/files/docx?lang=ar')->assertOk()->assertHeader('Content-Type', DepartmentReportDocument::MIME);
        $this->assertSame($report->docx_sha256, hash('sha256', $docx->streamedContent()));
        $this->http('owner');
        $index = $this->httpRequest('/owner/department-reports?lang=ar')->assertOk()->assertSee('تقرير الفيزا')->assertSee('رئيسة الفيزا')->getContent();
        $this->assertStringContainsString('data-owner-report-state="sent"', $index);
        $this->assertStringContainsString('data-owner-report-department="HR" data-owner-report-state="missing"', $index);
        $this->assertStringContainsString('data-owner-report-department="OPS" data-owner-report-state="missing"', $index);
        $this->httpRequest('/owner/department-reports/'.$report->id.'?lang=en')->assertOk()->assertSee('أنجزنا الطلبات.')->assertSee('data-report-delivery="delivered"', false);
        $xlsx = $this->httpRequest('/owner/department-reports/'.$report->id.'/files/xlsx?lang=ar')->assertOk();
        $this->assertSame($report->xlsx_sha256, hash('sha256', $xlsx->streamedContent()));
        $sheets = $this->sheets($xlsx->streamedContent());
        $this->assertCount(3, $sheets);
        $this->assertCount(3, array_values($sheets)[1], 'Header and the two requests created today.');
        $this->assertSame(405, $this->httpRequest('/owner/department-reports', ['lang' => 'ar'])->getStatusCode());

        // Another department's writer and an employee are refused like an unknown report.
        $this->http('ops');
        $this->httpRequest('/staff/daily-report/'.$report->id.'/files/docx?lang=ar')->assertNotFound();
        $this->http('employee');
        $this->httpRequest('/staff/daily-report/'.$report->id.'/files/docx?lang=ar')->assertNotFound();
    }

    public function test_a_failed_mail_keeps_the_report_and_only_a_deliberate_retry_sends_the_same_files(): void
    {
        $this->day();
        $this->http('staff');
        $this->smtp->replies['.'] = "554 5.7.1 rejected\r\n";
        $this->httpRequest('/staff/daily-report', ['lang' => 'ar', 'action' => 'send', 'title' => 'تقرير الفيزا', 'summary' => 'أنجزنا الطلبات.', 'lock_version' => '0'])->assertRedirect();
        $report = $this->database->table('department_daily_reports')->sole();
        $this->assertSame(['submitted', 'failed', 'smtp_rejected', 1], [$report->status, $report->delivery_state, $report->delivery_error, (int) $report->delivery_attempts]);
        $this->httpRequest('/staff/daily-report?lang=ar')->assertSee('data-report-result="failed"', false)->assertSee('data-report-retry', false);

        unset($this->smtp->replies['.']);
        $this->httpRequest('/staff/daily-report/'.$report->id.'/retry', ['lang' => 'ar'])->assertRedirect();
        $retried = $this->database->table('department_daily_reports')->sole();
        $this->assertSame(['delivered', null, 2], [$retried->delivery_state, $retried->delivery_error, (int) $retried->delivery_attempts]);
        $this->assertSame([$report->payload_json, $report->docx_key, $report->docx_sha256, $report->xlsx_key], [$retried->payload_json, $retried->docx_key, $retried->docx_sha256, $retried->xlsx_key]);
        $this->assertSame(1, $this->smtp->count());
        $this->assertSame($report->docx_sha256, hash('sha256', $this->attachments($this->smtp->accepted[0][1])[DepartmentReportDocument::MIME]));

        // Delivered, and an uncertain claim left past its lease, are never sent again.
        $this->httpRequest('/staff/daily-report/'.$report->id.'/retry', ['lang' => 'ar'])->assertRedirect();
        $this->httpRequest('/staff/daily-report?lang=ar')->assertSee(__('department_reports.refused.not_retryable', [], 'ar'));
        $this->database->table('department_daily_reports')->where('id', $report->id)->update(['delivery_state' => 'sending', 'completed_at' => null,
            'attempted_at' => $this->utc('2026-11-01 10:00:00')]);
        $this->tick(400);
        $this->httpRequest('/staff/daily-report?lang=ar')->assertSee('data-report-delivery="unknown"', false)->assertDontSee('data-report-retry', false);
        $this->httpRequest('/staff/daily-report/'.$report->id.'/retry', ['lang' => 'ar'])->assertRedirect();
        $this->assertSame(1, $this->smtp->count());
        $this->assertSame('sending', $this->database->table('department_daily_reports')->value('delivery_state'));
    }

    public function test_additional_recipients_get_private_copies_and_a_retry_sends_only_the_one_that_failed(): void
    {
        $this->day();
        $owner = $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('recovery_email');
        $page = '/owner/report-recipients';
        $this->http('owner');
        $this->httpRequest($page.'?lang=ar')->assertOk()->assertSee('data-report-recipients-empty', false)->assertSee($owner);
        foreach (['First@Copies.test', 'second@copies.test', 'third@copies.test', 'first@copies.test'] as $address) {
            $this->httpRequest($page, ['lang' => 'ar', 'email' => $address])->assertStatus(303)->assertSessionHasNoErrors();
        }
        foreach (['', 'not-an-address', "a@copies.test\r\nBcc: b@copies.test", strtoupper($owner)] as $address) {
            $this->httpRequest($page, ['lang' => 'ar', 'email' => $address])->assertStatus(303)->assertSessionHasErrors('email');
        }
        $ids = $this->database->table('report_recipients')->orderBy('id')->pluck('id', 'email_address')->all();
        $this->assertSame(['first@copies.test', 'second@copies.test', 'third@copies.test'], array_keys($ids), 'Repeats and refused addresses add no row.');
        $this->httpRequest($page.'/'.$ids['third@copies.test'].'/disable', ['lang' => 'ar'])->assertStatus(303);
        $this->httpRequest($page.'/'.$ids['third@copies.test'].'/disable', ['lang' => 'ar'])->assertStatus(303);
        $this->httpRequest($page.'/999999/remove', ['lang' => 'ar'])->assertNotFound();
        $this->httpRequest($page.'?lang=en')->assertOk()->assertSee('data-report-recipient-status="disabled"', false);
        $this->assertSame(['report_recipient.added' => 3, 'report_recipient.disabled' => 1], $this->database->table('audit_events')->where('event_type', 'like', 'report_recipient.%')
            ->groupBy('event_type')->orderBy('event_type')->selectRaw('event_type, COUNT(*) AS total')->pluck('total', 'event_type')->map(fn ($total): int => (int) $total)->all());
        $this->assertSame(0, $this->smtp->count(), 'Managing the list sends nothing.');
        // An address that became the Owner's own is never mailed twice.
        $this->database->table('report_recipients')->insert(['email_address' => strtolower($owner), 'status' => 'active', 'created_by_user_id' => $this->actors['staff']['id'],
            'updated_by_user_id' => $this->actors['staff']['id'], 'created_at' => $this->utc('2026-11-01 09:00:00'), 'updated_at' => $this->utc('2026-11-01 09:00:00')]);

        $this->http('staff');
        $this->httpRequest($page.'?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        // The owner guard rejects the request but preserves the authenticated staff session.
        $this->httpRequest('/login?lang=ar')->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->smtp->replies['.'] = fn (DailyReportSmtpStream $smtp): string => $smtp->recipient() === 'second@copies.test' ? "554 5.7.1 rejected\r\n" : "250 Ok: queued\r\n";
        $this->httpRequest('/staff/daily-report', ['lang' => 'ar', 'action' => 'send', 'title' => 'تقرير الفيزا', 'summary' => 'أنجزنا الطلبات.', 'lock_version' => '0'])->assertRedirect();
        $report = $this->database->table('department_daily_reports')->sole();
        $this->assertSame(['delivered', 1], [$report->delivery_state, (int) $report->delivery_attempts], 'A refused copy never touches the Owner\'s outcome.');
        $this->assertSame([[(int) $ids['first@copies.test'], 'delivered', null], [(int) $ids['second@copies.test'], 'failed', 'smtp_rejected']], $this->database->table('report_copies')
            ->orderBy('id')->get()->map(fn (object $copy): array => [(int) $copy->recipient_id, $copy->delivery_state, $copy->delivery_error])->all());
        $this->assertSame([$owner, 'first@copies.test'], array_column($this->smtp->accepted, 0));
        $message = quoted_printable_decode($this->smtp->accepted[1][1]);
        $this->assertStringNotContainsString('second@copies.test', $message);
        $this->assertStringNotContainsString($owner, $message, 'Each message names its own recipient only.');
        $this->assertStringNotContainsString('/owner/department-reports/', $message, 'A copy has no link into the Owner\'s workspace.');
        $this->assertSame($report->docx_sha256, hash('sha256', $this->attachments($this->smtp->accepted[1][1])[DepartmentReportDocument::MIME]));
        $this->httpRequest('/staff/daily-report?lang=ar')->assertSee('data-report-copies="1/2"', false)->assertSee('data-report-retry', false)->assertDontSee('@copies.test');

        unset($this->smtp->replies['.']);
        $this->httpRequest('/staff/daily-report/'.$report->id.'/retry', ['lang' => 'ar'])->assertRedirect();
        $this->assertSame([$owner, 'first@copies.test', 'second@copies.test'], array_column($this->smtp->accepted, 0));
        $this->assertSame(1, (int) $this->database->table('department_daily_reports')->value('delivery_attempts'));
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'report_mail.retried')->count());
        $this->httpRequest('/staff/daily-report?lang=ar')->assertSee('data-report-copies="2/2"', false)->assertDontSee('data-report-retry', false);

        // Neither a delivered report nor a failed copy whose recipient was disabled meanwhile is sent again.
        $this->database->table('report_copies')->where('recipient_id', $ids['second@copies.test'])->update(['delivery_state' => 'failed', 'delivery_error' => 'smtp_rejected']);
        $this->database->table('report_recipients')->where('id', $ids['second@copies.test'])->update(['status' => 'disabled']);
        $this->httpRequest('/staff/daily-report/'.$report->id.'/retry', ['lang' => 'ar'])->assertRedirect();
        $this->assertSame(3, $this->smtp->count());
    }

    public function test_hr_reports_the_attendance_work_date_and_a_department_without_figures_sends_text_and_a_document_only(): void
    {
        $this->day();
        $this->http('hr');
        $this->httpRequest('/staff/daily-report', ['lang' => 'ar', 'action' => 'send', 'title' => 'تقرير الموارد', 'summary' => 'تابعنا الدوام.', 'lock_version' => '0'])->assertRedirect();
        $hr = $this->database->table('department_daily_reports')->sole();
        $facts = json_decode($hr->payload_json, true)['facts'];
        $this->assertSame(['hr', '2026-11-01'], [$facts['provider'], $facts['basis']['work_date']]);
        $this->assertSame(['people_today' => 1, 'closed_today' => 1, 'open_today' => 0, 'review_today' => 0, 'on_duty_now' => 1, 'open_from_earlier' => 1], $facts['counts']);
        $this->assertNotNull($hr->xlsx_key);
        $this->assertSame(0, $this->database->table('attendance_day_summaries')->count(), 'HR\'s own day summary and its mail are untouched.');

        // A second HR writer of the same department finds the day already sent: nothing new is created or mailed.
        $this->http('hr2');
        $this->httpRequest('/staff/daily-report?lang=ar')->assertSee('data-daily-report-sent', false)->assertSee('موظفة الموارد');
        $this->httpRequest('/staff/daily-report/send', ['lang' => 'ar', 'lock_version' => '1'])->assertRedirect();
        $this->assertSame(1, $this->database->table('department_daily_reports')->count());
        $this->assertSame(1, $this->smtp->count());

        $this->http('ops');
        $this->httpRequest('/staff/daily-report', ['lang' => 'ar', 'action' => 'preview', 'title' => 'تقرير التشغيل', 'summary' => 'أنجزنا الصيانة.', 'lock_version' => '0'])
            ->assertRedirect(route('staff.daily-report.preview', ['lang' => 'ar']));
        $this->httpRequest('/staff/daily-report/preview?lang=ar')->assertOk()->assertSee(__('department_reports.facts.none', [], 'ar'))->assertDontSee('data-report-count', false);
        $this->httpRequest('/staff/daily-report/send', ['lang' => 'ar', 'lock_version' => '1'])->assertRedirect();
        $ops = $this->database->table('department_daily_reports')->where('department_id', $this->actors['ops']['department'])->sole();
        $this->assertSame(['submitted', 'delivered', null, null], [$ops->status, $ops->delivery_state, $ops->xlsx_key, $ops->xlsx_sha256]);
        $this->assertSame([DepartmentReportDocument::MIME], array_keys($this->attachments($this->smtp->accepted[1][1])), 'No spreadsheet without detail rows.');

        $this->http('owner');
        $html = $this->httpRequest('/owner/department-reports?lang=ar&department=OPS')->assertOk()->getContent();
        $this->assertStringContainsString('data-owner-report-department="OPS" data-owner-report-state="sent"', $html);
        $this->assertStringNotContainsString('data-owner-report-department="HR"', $html);
        $this->httpRequest('/owner/department-reports/'.$ops->id.'/files/xlsx?lang=ar')->assertNotFound();
        $other = $this->httpRequest('/owner/department-reports?lang=ar&date=2026-10-31')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-owner-report-state="sent"', $other);
        $this->httpRequest('/owner/department-reports?lang=ar&date=2026-02-30')->assertOk()->assertSee('data-owner-reports-invalid', false);
    }

    public function test_an_empty_summary_is_saved_as_a_draft_but_never_sent(): void
    {
        $this->day();
        $this->http('staff');
        $this->httpRequest('/staff/daily-report', ['lang' => 'ar', 'action' => 'send', 'title' => 'تقرير', 'summary' => '   ', 'lock_version' => '0'])->assertRedirect();
        $this->assertSame(['draft', null], array_values((array) $this->database->table('department_daily_reports')->first(['status', 'summary_text'])));
        $this->httpRequest('/staff/daily-report?lang=ar')->assertSee(__('department_reports.validation.summary_required', [], 'ar'));
        $this->assertSame(0, $this->smtp->count());
        $this->assertSame([], glob(app(DepartmentReportFiles::class)->directory().DIRECTORY_SEPARATOR.'*.docx') ?: []);
    }

    private function departmentCode(string $actor): string
    {
        return (string) $this->database->table('departments')->where('id', $this->actors[$actor]['department'])->value('code');
    }

    /** A synthetic visa request (no catalog, no customer data of interest) created at a Damascus local time. */
    private function visa(string $local, int $department): int
    {
        $number = ++$this->sequence;
        $created = $this->utc($local);

        return (int) $this->database->table('visa_requests')->insertGetId([
            'public_id' => 'VIS-'.(700000 + $number), 'creator_user_id' => $this->actors['employee']['id'] ?? $this->actors['staff']['id'],
            'department_id' => $department, 'request_mode' => 'other', 'requires_transport_route_snapshot' => 0,
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'regular_customer', 'customer_name' => 'زبون-سري-اصطناعي', 'phone' => null,
            'submission_date' => '2026-10-31', 'status' => 'submitted', 'preparation_status' => 'ready', 'currency_code' => 'USD',
            'sale_amount' => '1.000', 'cost_amount' => '1.000', 'initial_notes' => 'ملاحظة', 'current_version' => 1, 'created_at' => $created, 'updated_at' => $created,
        ]);
    }

    /** The request's move to issued at a Damascus local time, under its own synthetic command. */
    private function issued(int $request, string $local): void
    {
        $at = $this->utc($local);
        $command = $this->database->table('command_attempts')->insertGetId([
            'actor_user_id' => $this->actors['staff']['id'], 'command_type' => 'visa_request.create', 'scope_key' => 'new',
            'idempotency_key' => sprintf('Daily-%016d', $request), 'payload_hash' => hash('sha256', 'daily'.$request), 'state' => 'processing',
            'result_kind' => null, 'result_id' => null, 'created_at' => $at, 'completed_at' => null,
        ]);
        $this->database->table('visa_state_transitions')->insert(['visa_request_id' => $request, 'from_status' => 'submitted', 'to_status' => 'issued',
            'event_type' => 'review_issued', 'actor_user_id' => $this->actors['staff']['id'], 'actor_role_snapshot' => 'department_head', 'occurred_at' => $at, 'command_id' => $command]);
        $this->database->table('visa_requests')->where('id', $request)->update(['status' => 'issued']);
    }

    /** @return array<string, string> decoded attachment bytes by content type, from one raw MIME message */
    private function attachments(string $message): array
    {
        $found = [];
        foreach (preg_split('/\r\n--[^\r\n]+\r\n/', $message) as $part) {
            if (preg_match('/Content-Type: ([^;\r\n]+);?.*?Content-Disposition: attachment.*?\r\n\r\n(.*)\z/s', $part, $match) === 1) {
                // Base64 never holds '-': whatever follows the first one is a closing boundary.
                $found[trim($match[1])] = base64_decode((string) preg_replace('/\s+/', '', explode('--', $match[2])[0]));
            }
        }

        return $found;
    }

    /** Signs one account in over HTTP, signing the previous one out first. */
    private function http(string $actor): void
    {
        if ($this->httpUser === $actor) {
            return;
        }
        $this->enableHttp();
        if ($this->httpUser !== null) {
            $area = $this->httpUser === 'owner' ? 'owner' : 'staff';
            $this->httpRequest('/login?lang=ar')->assertRedirect(route($area.'.home', ['lang' => 'ar']));
            $this->httpRequest('/'.$area.'/logout', ['lang' => 'ar'])->assertRedirect(route('login', ['lang' => 'ar']));
        }
        $this->httpUser = $actor;
        $this->httpRequest('/login?lang=ar')->assertOk();
        if ($actor === 'owner') {
            $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password, 'remember' => '0'])
                ->assertRedirect(route('owner.home', ['lang' => 'ar']));

            return;
        }
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->actors[$actor]['code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    /** @return array<string, list<list<mixed>>> */
    private function sheets(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'crm-daily-');
        file_put_contents($path, $bytes);
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $zip->close();
            $reader = new Reader;
            $reader->open($path);
            $sheets = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $sheets[$sheet->getName()][] = $row->toArray();
                }
            }
            $reader->close();

            return $sheets;
        } finally {
            unlink($path);
        }
    }
}

/** Scripted SMTP server behind the real Symfony transport, after HrSummarySmtpStream: no network and no real mail. */
class DailyReportSmtpStream extends AbstractStream
{
    private float $timeout = 0;

    /** @var array<string, string|Closure|null> */
    public array $replies = [];

    /** @var list<array{0: string, 1: string}> */
    public array $accepted = [];

    private string $recipient = '';

    private array $queue = [];

    private string $data = '';

    public function count(): int
    {
        return count($this->accepted);
    }

    public function recipient(): string
    {
        return $this->recipient;
    }

    public function setTimeout(float $timeout): static
    {
        $this->timeout = $timeout;

        return $this;
    }

    public function getTimeout(): float
    {
        return $this->timeout;
    }

    public function disableTls(): static
    {
        return $this;
    }

    public function isTLS(): bool
    {
        return false;
    }

    public function setHost(string $host): static
    {
        return $this;
    }

    public function setPort(int $port): static
    {
        return $this;
    }

    public function initialize(): void
    {
        $this->queue = ["220 daily.test ESMTP\r\n"];
    }

    public function write(string $bytes, bool $debug = true): void
    {
        if (DB::connection('mariadb')->transactionLevel() !== 0) {
            throw new RuntimeException('SMTP inside transaction is forbidden.');
        }
        if (! $debug) {
            $this->data .= $bytes;

            return;
        }
        $verb = $bytes === "\r\n.\r\n" ? '.' : strtoupper((string) strtok(trim($bytes), ' :'));
        if ($verb === 'RCPT' && preg_match('/<([^>]+)>/', $bytes, $match) === 1) {
            $this->recipient = $match[1];
        }
        $default = ['EHLO' => "250-daily.test\r\n250 OK\r\n", 'DATA' => "354 go\r\n", '.' => "250 Ok: queued\r\n", 'QUIT' => "221 bye\r\n"][$verb] ?? "250 OK\r\n";
        $reply = array_key_exists($verb, $this->replies) ? $this->replies[$verb] : $default;
        $reply = $reply instanceof Closure ? $reply($this) : $reply;
        if ($verb === '.') {
            if (is_string($reply) && str_starts_with($reply, '250')) {
                $this->accepted[] = [$this->recipient, preg_replace('/(?:\A|(?<=\r\n))\./', '', $this->data)];
            }
            $this->data = '';
        }
        foreach ($reply === null ? [] : explode("\r\n", rtrim($reply, "\r\n")) as $line) {
            $this->queue[] = $line."\r\n";
        }
    }

    public function readLine(): string
    {
        if ($this->queue === []) {
            throw new TransportException('Connection timed out.');
        }

        return array_shift($this->queue);
    }

    public function flush(): void {}

    public function terminate(): void
    {
        $this->queue = [];
        $this->data = '';
    }

    protected function getReadConnectionDescription(): string
    {
        return 'daily.test';
    }
}
