<?php

namespace Tests\Feature;

use App\Argo\ArgoFiles;
use App\Argo\ArgoMailServer;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Support\ArgoImapFake;
use Tests\Support\ArgoSmtpFake;
use Tests\Support\AttendanceTestCase;

/**
 * CRM-V5-22 internal Argo reports over real routes, logins, CSRF and MariaDB with synthetic accounts only. RESERVATIONS has
 * two heads and two employees; VISA's head ("staff") and HR are outsiders. The company mail server is a scripted SMTP and
 * IMAP pair behind ArgoMailServer: no network, no real mailbox and no real mail.
 */
class ArgoReportsHttpTest extends AttendanceTestCase
{
    private const SECRET = 'mailbox-secret-Passw0rd';

    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    private ArgoSmtpFake $smtp;

    private ?string $httpUser = null;

    private int $forms = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('argo.mail.enabled', true);
        $this->smtp = new ArgoSmtpFake;
        $imap = new ArgoImapFake;
        $imap->password = self::SECRET;
        $this->app->instance(ArgoMailServer::class, new ArgoMailServer(fn (string $protocol) => $protocol === 'smtp' ? $this->smtp : $imap));
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $files = app(ArgoFiles::class);
            foreach ([...$this->database->table('argo_report_attachments')->pluck('storage_key'), ...$this->database->table('argo_ticket_attachments')->pluck('storage_key'),
                ...$this->database->table('argo_ticket_deliveries')->whereNotNull('message_key')->pluck('message_key')] as $key) {
                $files->discard($key);
            }
            $events = $this->database->table('notification_events')->whereNotNull('argo_report_id')->pluck('id');
            $this->database->table('user_notifications')->whereIn('notification_event_id', $events)->delete();
            $this->database->table('notification_events')->whereIn('id', $events)->delete();
            foreach (['argo_report_messages', 'argo_report_attachments', 'argo_reports', 'argo_reminder_days', 'argo_ticket_deliveries', 'argo_ticket_attachments', 'argo_tickets',
                'argo_recipients', 'argo_mailboxes'] as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->table('command_attempts')->where('command_type', 'like', 'argo_recipient.%')->delete();
        }
        parent::tearDown();
    }

    private function team(): void
    {
        $this->recorder('department_head');
        $reservations = $this->department('RESERVATIONS');
        $this->member('head', 'department_head', $reservations);
        $this->member('head2', 'department_head', $reservations);
        $this->member('employee', 'employee', $reservations);
        $this->member('other', 'employee', $reservations);
        $this->member('hr', 'hr', $this->department('HR'));
        $this->database->table('users')->where('id', $this->actors['head']['id'])->update(['recovery_email' => 'head@caesar-road.com', 'display_name_en' => 'Reservations Head']);
        $this->moveTo('2026-12-21 10:00:00');
        $this->httpUser = null;
    }

    private function submit(string $title = 'تعذر حفظ الحجز', array $files = [], ?string $key = null): TestResponse
    {
        return $this->httpRequest('/staff/argo-reports', ['lang' => 'ar', 'idempotency_key' => $key ?? $this->formKey(), 'title' => $title, 'description' => "ما حدث\nخطوات التكرار"]
            + ($files === [] ? [] : ['attachments' => $files]));
    }

    private function respond(string $reference, string $kind, string $body, ?string $key = null): TestResponse
    {
        return $this->httpRequest('/staff/argo/reports/'.$reference.'/respond', ['lang' => 'ar', 'idempotency_key' => $key ?? $this->formKey(), 'kind' => $kind, 'body' => $body]);
    }

    private function row(string $reference): object
    {
        return $this->database->table('argo_reports')->where('reference', $reference)->sole();
    }

    private function dot(string $key): mixed
    {
        return $this->httpRequest('/staff/notifications/summary')->assertOk()->json($key);
    }

    private function formKey(): string
    {
        return sprintf('Argo-report-%016d', ++$this->forms);
    }

    public function test_only_reservations_employees_submit_and_only_the_departments_heads_handle(): void
    {
        $this->team();
        $this->http('employee');
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee(route('staff.argo-reports.index', ['lang' => 'ar']), false)
            ->assertDontSee('data-argo-nav', false)->assertDontSee('argo-reminder', false);
        $this->httpRequest('/staff/argo-reports?lang=ar')->assertOk()->assertSee('data-argo-report-form', false)->assertSee('data-argo-report-empty', false);
        $this->submit()->assertRedirect();
        $reference = $this->database->table('argo_reports')->value('reference');
        foreach (['/staff/argo', '/staff/argo/reports', '/staff/argo/reports/'.$reference, '/staff/argo/reports/'.$reference.'/escalate'] as $path) {
            $this->httpRequest($path.'?lang=ar')->assertForbidden()->assertSee('data-argo-forbidden', false);
        }
        $this->respond($reference, 'solution', 'حل من الموظف')->assertForbidden();

        $this->http('other');
        $this->httpRequest('/staff/argo-reports?lang=ar')->assertOk()->assertDontSee($reference);
        $this->httpRequest('/staff/argo-reports/'.$reference.'?lang=ar')->assertNotFound();

        foreach (['staff', 'hr'] as $outsider) {
            $this->http($outsider);
            $this->httpRequest('/staff/argo-reports?lang=ar')->assertForbidden();
            $this->httpRequest('/staff/argo/reports/'.$reference.'?lang=ar')->assertForbidden();
            $this->submit()->assertForbidden();
        }
        $this->http('head');
        $this->submit()->assertForbidden();
        $this->httpRequest('/staff/argo/reports?lang=ar')->assertOk()->assertSee('data-argo-tabs', false)->assertSee($reference);
        $this->assertSame(1, $this->database->table('argo_reports')->count());
        $this->assertSame('submitted', $this->row($reference)->status);
    }

    public function test_a_submission_is_saved_once_notifies_the_heads_and_sends_no_mail(): void
    {
        $this->team();
        $this->http('employee');
        $key = $this->formKey();
        $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('لقطة.pdf', self::PDF);
        $this->submit(files: [$file()], key: $key)->assertRedirect();
        $this->submit(files: [$file()], key: $key)->assertRedirect();
        $this->assertSame([1, 1], [$this->database->table('argo_reports')->count(), $this->database->table('argo_report_attachments')->count()]);
        $notices = $this->database->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')->where('e.kind', 'argo_report_submitted');
        $this->assertEqualsCanonicalizing([$this->actors['head']['id'], $this->actors['head2']['id']], (clone $notices)->pluck('n.recipient_user_id')->map(intval(...))->all());
        $this->assertStringNotContainsString('تعذر', (string) $notices->value('n.safe_summary'), 'The stored notice names the reference only.');
        $this->assertSame([], $this->smtp->accepted);

        $report = $this->database->table('argo_reports')->sole();
        $attachment = $this->database->table('argo_report_attachments')->value('id');
        $this->httpRequest('/staff/argo-reports/'.$report->reference.'/files/'.$attachment)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->http('other');
        $this->httpRequest('/staff/argo-reports/'.$report->reference.'/files/'.$attachment)->assertNotFound();
        $this->http('hr');
        $this->httpRequest('/staff/argo/reports/'.$report->reference.'/files/'.$attachment)->assertForbidden();
    }

    public function test_replies_reach_the_submitter_private_notes_never_do_and_the_dots_follow_the_real_work(): void
    {
        $this->team();
        $this->http('employee');
        $this->assertSame(0, $this->dot('argo_updates'));
        $this->submit()->assertRedirect();
        $reference = $this->database->table('argo_reports')->value('reference');
        $this->assertNull($this->dot('argo_reports'), 'An employee is never told about the heads\' queue.');

        $this->http('head');
        $this->assertSame(1, $this->dot('argo_reports'));
        $this->assertSame(1, $this->dot('unread_total'));
        $this->httpRequest('/staff/argo/reports?lang=ar')->assertOk();
        $this->assertSame(1, $this->dot('unread_total'), 'A list marks nothing read.');
        $this->httpRequest('/staff/argo/reports/'.$reference.'?lang=ar')->assertOk();
        $this->assertSame([0, 1], [$this->dot('unread_total'), $this->dot('argo_reports')], 'Reading clears the bell; the queue waits for an action.');
        $this->respond($reference, 'note', 'ملاحظة سرية للرؤساء')->assertRedirect();
        $this->assertSame(0, $this->dot('argo_reports'));

        $this->http('employee');
        $this->assertSame(0, $this->dot('argo_updates'), 'A private note is not announced.');
        $this->httpRequest('/staff/argo-reports/'.$reference.'?lang=ar')->assertOk()->assertDontSee('ملاحظة سرية')->assertSee('data-argo-report-status="under_review"', false);

        $this->http('head2');
        $key = $this->formKey();
        $this->respond($reference, 'reply', 'أعد المحاولة الآن', $key)->assertRedirect();
        $this->respond($reference, 'reply', 'أعد المحاولة الآن', $key)->assertRedirect();
        $this->respond($reference, 'solution', 'أُصلحت الصلاحية')->assertRedirect();
        $this->respond($reference, 'reply', 'بعد الإغلاق')->assertRedirect()->assertSessionHasErrors('body');
        $this->assertSame(['note', 'reply', 'solution'], $this->database->table('argo_report_messages')->orderBy('id')->pluck('kind')->all());
        $this->assertSame('resolved', $this->row($reference)->status);

        $this->http('employee');
        $this->assertSame([1, 2], [$this->dot('argo_updates'), $this->dot('unread_total')], 'One report with two unread updates.');
        $this->httpRequest('/staff/notifications?lang=ar')->assertOk()->assertSee('data-notification-type="argo_report"', false);
        $this->httpRequest('/staff/argo-reports/'.$reference.'?lang=ar')->assertOk()->assertSee('أعد المحاولة الآن')->assertSee('أُصلحت الصلاحية')->assertDontSee('ملاحظة سرية');
        $this->assertSame([0, 0], [$this->dot('argo_updates'), $this->dot('unread_total')]);
        $this->assertSame([], $this->smtp->accepted, 'Submitting, answering and resolving send no mail.');
        $this->assertSame(0, $this->database->table('argo_tickets')->count());
        $this->assertStringNotContainsString('سرية', (string) $this->database->table('audit_events')->where('subject_type', 'argo_report')->get()->toJson(JSON_UNESCAPED_UNICODE));
    }

    public function test_an_escalation_sends_only_the_reviewed_english_copy_and_chosen_files_once(): void
    {
        $this->team();
        $this->http('employee');
        $this->submit(files: [UploadedFile::fake()->createWithContent('جواز.pdf', self::PDF), UploadedFile::fake()->createWithContent('private.pdf', self::PDF.'%2')])->assertRedirect();
        $reference = $this->database->table('argo_reports')->value('reference');
        [$chosen] = $this->database->table('argo_report_attachments')->orderBy('position')->pluck('id')->all();

        $this->http('head');
        $this->httpRequest('/staff/argo/recipients', ['lang' => 'ar', 'idempotency_key' => $this->formKey(), 'email' => 'dev@argo.example'])->assertRedirect();
        $this->httpRequest('/staff/argo/mailbox', ['lang' => 'ar', 'mailbox_password' => self::SECRET])->assertRedirect();
        $this->respond($reference, 'note', 'ملاحظة سرية')->assertRedirect();
        $this->httpRequest('/staff/argo/reports/'.$reference.'/escalate?lang=ar')->assertOk()->assertSee('data-argo-escalate-form', false);
        $this->assertSame([], $this->smtp->accepted, 'The review page sends nothing.');

        $path = '/staff/argo/reports/'.$reference.'/escalate';
        $english = ['lang' => 'ar', 'title' => 'Booking cannot be saved', 'description' => 'The save button fails.', 'attachments' => [(string) $chosen], 'reviewed' => '1'];
        $this->httpRequest($path, ['title' => 'تعذر الحفظ'] + $english)->assertRedirect()->assertSessionHasErrors('title');
        $this->httpRequest($path, ['description' => 'Fails عند الحفظ'] + $english)->assertRedirect()->assertSessionHasErrors('description');
        $this->httpRequest($path, array_diff_key($english, ['reviewed' => 1]))->assertRedirect()->assertSessionHasErrors('reviewed');
        $this->httpRequest($path, ['attachments' => ['999999']] + $english)->assertRedirect()->assertSessionHasErrors('attachments');
        $this->assertSame([0, []], [$this->database->table('argo_tickets')->count(), $this->smtp->accepted]);

        $this->httpRequest($path, $english)->assertRedirect();
        $this->httpRequest($path, $english)->assertRedirect();
        $ticket = $this->database->table('argo_tickets')->sole();
        $delivery = $this->database->table('argo_ticket_deliveries')->sole();
        $this->assertSame(['escalated', (int) $ticket->id], [$this->row($reference)->status, (int) $this->row($reference)->ticket_id]);
        $this->assertCount(1, $this->smtp->accepted, 'A repeated escalation returns the ticket and sends nothing.');
        $this->assertSame(1, $this->database->table('argo_ticket_attachments')->where('ticket_id', $ticket->id)->count());
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', (string) $this->database->table('argo_ticket_attachments')->value('original_name'));
        $message = (string) file_get_contents(app(ArgoFiles::class)->verified($delivery->message_key, $delivery->message_sha256, (int) $delivery->message_size));
        $this->assertEnglishMessage($message);
        $this->assertStringNotContainsString('private.pdf', $message);

        $this->http('employee');
        $this->assertSame(1, $this->dot('argo_updates'));
        $this->httpRequest('/staff/argo-reports/'.$reference.'?lang=ar')->assertOk()->assertSee('data-argo-report-status="escalated"', false)->assertDontSee($ticket->reference);
    }

    /** Signs one account in over HTTP, signing the previous one out first. */
    private function assertEnglishMessage(string $message): void
    {
        // MIME boundaries may contain "=AB". Decoding the entire wire message as quoted-printable corrupts them.
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $message);
        foreach (explode("\r\n", $message) as $line) {
            if (str_contains($line, '=?')) {
                $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', mb_decode_mimeheader($line));
            }
        }
        foreach (['plain', 'html'] as $type) {
            $pattern = "/^Content-Type: text\/$type; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n(.*?)\r\n--[^\r\n]+/msi";
            $this->assertSame(1, preg_match_all($pattern, $message, $parts), "Expected one text/$type body.");
            $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', quoted_printable_decode($parts[1][0]));
        }
    }

    private function http(string $actor): void
    {
        if ($this->httpUser === $actor) {
            return;
        }
        $this->enableHttp();
        if ($this->httpUser !== null) {
            $this->httpRequest('/login?lang=ar')->assertRedirect(route('staff.home', ['lang' => 'ar']));
            $this->httpRequest('/staff/logout', ['lang' => 'ar'])->assertRedirect(route('login', ['lang' => 'ar']));
        }
        $this->httpUser = $actor;
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->actors[$actor]['code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }
}
