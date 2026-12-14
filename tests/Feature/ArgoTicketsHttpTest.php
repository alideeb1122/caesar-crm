<?php

namespace Tests\Feature;

use App\Argo\ArgoFiles;
use App\Argo\ArgoMailServer;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\ArgoImapFake;
use Tests\Support\ArgoSmtpFake;
use Tests\Support\AttendanceTestCase;

/**
 * ARGO-INCIDENT-TICKETS over real routes, logins, CSRF and MariaDB with synthetic accounts only. RESERVATIONS has two heads
 * with corporate emails, a third head without one and an employee; VISA's head ("staff") and HR are outsiders. The company
 * mail server is a scripted SMTP and IMAP pair behind ArgoMailServer: no network, no real mailbox and no real mail.
 */
class ArgoTicketsHttpTest extends AttendanceTestCase
{
    private const SECRET = 'mailbox-secret-Passw0rd';

    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    private ArgoSmtpFake $smtp;

    private ArgoImapFake $imap;

    private ?string $httpUser = null;

    private int $forms = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(Route::has('staff.argo.store'));
        config()->set('argo.mail.enabled', true);
        $this->smtp = new ArgoSmtpFake;
        $this->imap = new ArgoImapFake;
        $this->imap->password = self::SECRET;
        $this->app->instance(ArgoMailServer::class, new ArgoMailServer(fn (string $protocol) => $protocol === 'smtp' ? $this->smtp : $this->imap));
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $files = app(ArgoFiles::class);
            foreach ([...$this->database->table('argo_ticket_attachments')->pluck('storage_key'), ...$this->database->table('argo_ticket_deliveries')->whereNotNull('message_key')->pluck('message_key')] as $key) {
                $files->discard($key);
            }
            foreach (['argo_reminder_days', 'argo_ticket_deliveries', 'argo_ticket_attachments', 'argo_tickets', 'argo_recipients', 'argo_mailboxes', 'finance_routes'] as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->table('command_attempts')->where('command_type', 'like', 'argo_recipient.%')->orWhere('command_type', 'like', 'finance_route.%')->delete();
        }
        parent::tearDown();
    }

    /** RESERVATIONS heads and outsiders at 10:00 Damascus on 2026-12-01; nobody is signed in over HTTP yet. */
    private function team(): void
    {
        $this->recorder('department_head');
        $reservations = $this->department('RESERVATIONS');
        $this->member('head', 'department_head', $reservations);
        $this->member('head2', 'department_head', $reservations);
        $this->member('plain', 'department_head', $reservations);
        $this->member('employee', 'employee', $reservations);
        $this->member('hr', 'hr', $this->department('HR'));
        foreach (['head' => ['head@caesar-road.com', 'رئيس الحجوزات'], 'head2' => ['second.head@caesar-road.com', 'رئيسة الحجوزات']] as $actor => [$email, $name]) {
            $this->database->table('users')->where('id', $this->actors[$actor]['id'])->update(['recovery_email' => $email, 'display_name_ar' => $name, 'display_name_en' => $name.' EN']);
        }
        $this->moveTo('2026-12-01 10:00:00');
        $this->httpUser = null;
    }

    /** One Argo recipient for the department and $actor's mailbox connected, over HTTP. */
    private function ready(string $actor = 'head'): void
    {
        $this->http($actor);
        if (! $this->database->table('argo_recipients')->whereNull('effective_until')->exists()) {
            $this->httpRequest('/staff/argo/recipients', ['lang' => 'ar', 'idempotency_key' => $this->formKey(), 'email' => 'dev@argo.example'])
                ->assertRedirect(route('staff.argo.settings', ['lang' => 'ar']));
        }
        $this->httpRequest('/staff/argo/mailbox', ['lang' => 'ar', 'mailbox_password' => self::SECRET])->assertRedirect(route('staff.argo.settings', ['lang' => 'ar']));
        $this->assertTrue($this->database->table('argo_mailboxes')->where('user_id', $this->actors[$actor]['id'])->exists());
    }

    private function report(string $title, array $files = [], ?string $key = null): TestResponse
    {
        return $this->httpRequest('/staff/argo', ['lang' => 'ar', 'idempotency_key' => $key ?? $this->formKey(), 'title' => $title, 'description' => "ما حدث\nخطوات التكرار"]
            + ($files === [] ? [] : ['attachments' => $files]));
    }

    private function ticket(string $title): object
    {
        return $this->database->table('argo_tickets as t')->join('argo_ticket_deliveries as d', 'd.ticket_id', '=', 't.id')->where('t.title', $title)->sole();
    }

    private function formKey(): string
    {
        return sprintf('Argo-form-%016d', ++$this->forms);
    }

    private function storedMessage(object $delivery): string
    {
        return (string) file_get_contents(app(ArgoFiles::class)->verified($delivery->message_key, $delivery->message_sha256, (int) $delivery->message_size));
    }

    public function test_only_active_reservations_heads_reach_argo_and_see_its_menu(): void
    {
        $this->team();
        $this->http('head');
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee('data-argo-nav', false)->assertSee('name="argo-reminder"', false)->assertDontSee('workspace-theme-argo', false);
        $this->httpRequest('/staff/argo?lang=ar')->assertOk()->assertSee('workspace-theme-argo', false)->assertSee('data-argo-empty', false);
        $this->httpRequest('/staff/argo/settings?lang=en')->assertOk()->assertSee('workspace-theme-argo', false)->assertSee('data-argo-mailbox="none"', false);
        $this->httpRequest('/staff/argo/create?lang=ar')->assertOk()->assertSee('data-argo-reason="mailbox_missing"', false)->assertSee('data-argo-reason="no_recipients"', false);

        foreach (['employee', 'staff', 'hr'] as $actor) {
            $this->http($actor);
            $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee('data-argo-nav', false)->assertDontSee('argo-reminder', false);
            foreach (['/staff/argo?lang=ar', '/staff/argo/create?lang=ar', '/staff/argo/settings?lang=ar'] as $path) {
                $this->httpRequest($path)->assertForbidden()->assertSee('data-argo-forbidden', false)->assertDontSee('workspace-theme-argo', false);
            }
            $this->httpRequest('/staff/argo/reminder?lang=ar', [])->assertForbidden();
            $this->httpRequest('/staff/argo/recipients', ['lang' => 'ar', 'idempotency_key' => $this->formKey(), 'email' => 'x@argo.example'])->assertForbidden();
            $this->httpRequest('/staff/argo/mailbox', ['lang' => 'ar', 'mailbox_password' => self::SECRET])->assertForbidden();
            $this->httpRequest('/staff/argo', ['lang' => 'ar', 'idempotency_key' => $this->formKey(), 'title' => 'x', 'description' => 'y'])->assertForbidden();
        }
        // A transfer out of RESERVATIONS ends access at the next request.
        $this->transfer('head2', $this->actors['staff']['department']);
        $this->http('head2');
        $this->httpRequest('/staff/argo?lang=ar')->assertForbidden();

        $this->http('owner');
        $this->assertStringNotContainsString('staff/argo', $this->httpRequest('/owner?lang=ar')->assertOk()->getContent());
        $this->httpRequest('/staff/argo?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        foreach (['argo_recipients', 'argo_mailboxes', 'argo_tickets', 'argo_reminder_days'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->assertSame([0, []], [$this->smtp->sessions, $this->imap->commands]);
    }

    public function test_argo_recipients_are_shared_by_the_heads_and_independent_of_finance(): void
    {
        $this->team();
        $this->http('head');
        $key = $this->formKey();
        $this->httpRequest('/staff/argo/recipients', ['lang' => 'ar', 'idempotency_key' => $key, 'email' => ' Dev@Argo.Example '])->assertRedirect(route('staff.argo.settings', ['lang' => 'ar']));
        $row = $this->database->table('argo_recipients')->sole();
        $this->assertSame(['dev@argo.example', $this->actors['head']['department'], $this->actors['head']['id'], null],
            [$row->email_address, (int) $row->department_id, (int) $row->created_by_user_id, $row->effective_until]);
        // The same form again replays; another form for the same address or an unsafe address is refused.
        $this->httpRequest('/staff/argo/recipients', ['lang' => 'ar', 'idempotency_key' => $key, 'email' => 'dev@argo.example'])->assertRedirect();
        $this->httpRequest('/staff/argo/settings?lang=ar')->assertSee(__('argo.recipients.done.replayed', [], 'ar'));
        $this->httpRequest('/staff/argo/recipients', ['lang' => 'ar', 'idempotency_key' => $this->formKey(), 'email' => 'dev@argo.example'])->assertRedirect();
        $this->httpRequest('/staff/argo/settings?lang=ar')->assertSee(__('argo.recipients.duplicate', [], 'ar'));
        $this->httpRequest('/staff/argo/recipients', ['lang' => 'ar', 'idempotency_key' => $this->formKey(), 'email' => "x@argo.example\r\nBcc: y@evil.test"])->assertRedirect();
        $this->assertSame(1, $this->database->table('argo_recipients')->count());

        // Finance recipients of the same department are a separate setting in both directions.
        $this->httpRequest('/staff/finance/recipients?lang=ar')->assertOk()->assertDontSee('dev@argo.example');
        $this->httpRequest('/staff/finance/recipients', ['lang' => 'ar', 'idempotency_key' => $this->formKey(), 'event_type' => 'request', 'email' => 'finance@example.test'])->assertRedirect();
        $this->assertSame(1, $this->database->table('finance_routes')->count());
        $this->httpRequest('/staff/argo/settings?lang=ar')->assertSee('dev@argo.example')->assertDontSee('finance@example.test');

        $this->http('head2');
        $this->httpRequest('/staff/argo/settings?lang=ar')->assertOk()->assertSee('data-argo-recipient="dev@argo.example"', false);
        $this->httpRequest('/staff/argo/recipients/'.$row->id.'/end', ['lang' => 'ar', 'idempotency_key' => $this->formKey()])->assertRedirect();
        $ended = $this->database->table('argo_recipients')->sole();
        $this->assertNotNull($ended->effective_until);
        $this->assertSame($this->actors['head2']['id'], (int) $ended->ended_by_user_id);
        $this->assertNull($this->database->table('finance_routes')->value('effective_until'), 'Ending an Argo address leaves finance untouched.');
        $this->assertSame(['argo_recipient.added', 'argo_recipient.ended'], $this->database->table('audit_events')->where('subject_type', 'argo_recipient')->orderBy('id')->pluck('event_type')->all());
    }

    public function test_a_mailbox_is_checked_against_the_server_as_the_verified_email_and_only_its_ciphertext_is_kept(): void
    {
        $this->team();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });
        $connect = fn (string $password): TestResponse => $this->httpRequest('/staff/argo/mailbox', ['lang' => 'ar', 'mailbox_password' => $password])
            ->assertRedirect(route('staff.argo.settings', ['lang' => 'ar']));

        config()->set('argo.mail.enabled', false);
        $this->http('head');
        $connect(self::SECRET);
        $this->httpRequest('/staff/argo/settings?lang=ar')->assertSee(__('argo.mailbox.disabled', [], 'ar'));
        config()->set('argo.mail.enabled', true);

        $this->http('plain');
        $connect(self::SECRET);
        $this->httpRequest('/staff/argo/settings?lang=ar')->assertSee(__('argo.mailbox.identity_missing', ['domain' => 'caesar-road.com'], 'ar'));
        $this->assertSame([], $this->imap->commands, 'No server is contacted without a corporate identity.');

        $this->http('head');
        $connect('a wrong password');
        $this->httpRequest('/staff/argo/settings?lang=ar')->assertSee(__('argo.mailbox.check_failed.imap_login_failed', [], 'ar'));
        $this->imap->list = ['* LIST (\\HasNoChildren) "." "INBOX.Sent"'];
        $connect(self::SECRET);
        $this->httpRequest('/staff/argo/settings?lang=ar')->assertSee(__('argo.mailbox.check_failed.sent_folder_unknown', [], 'ar'));
        $this->imap->list = ['* LIST (\\HasNoChildren \\Sent) "." "INBOX.Sent"'];
        $this->smtp->replies['AUTH'] = "535 5.7.8 Authentication failed\r\n";
        $connect(self::SECRET);
        $this->httpRequest('/staff/argo/settings?lang=ar')->assertSee(__('argo.mailbox.check_failed.smtp_unavailable', [], 'ar'));
        unset($this->smtp->replies['AUTH']);
        $this->assertSame(0, $this->database->table('argo_mailboxes')->count());

        $connect(self::SECRET);
        $row = $this->database->table('argo_mailboxes')->sole();
        $this->assertSame([$this->actors['head']['id'], 'head@caesar-road.com'], [(int) $row->user_id, $row->email_address]);
        $this->assertStringNotContainsString(self::SECRET, $row->secret_encrypted);
        $this->assertSame(self::SECRET, Crypt::decryptString($row->secret_encrypted));
        $this->assertSame('head@caesar-road.com', end($this->imap->logins), 'The username is the full verified corporate email.');
        $this->assertSame('head@caesar-road.com', end($this->smtp->logins));
        $this->assertSame([], $this->smtp->accepted, 'Connecting sends nothing.');
        $this->httpRequest('/staff/argo/settings?lang=ar')->assertOk()->assertSee('data-argo-mailbox="usable"', false)->assertDontSee(self::SECRET);

        foreach (glob($this->sessionDirectory.'/*') ?: [] as $file) {
            $this->assertStringNotContainsString(self::SECRET, (string) file_get_contents($file));
        }
        foreach ($logged as $line) {
            $this->assertStringNotContainsString(self::SECRET, $line);
        }
        foreach ($this->database->table('audit_events')->where('subject_type', 'argo_mailbox')->get() as $audit) {
            $this->assertStringNotContainsString(self::SECRET, (string) $audit->before_json.$audit->after_json);
        }
        $this->assertStringNotContainsString(self::SECRET, implode('', $this->imap->logged));

        $this->httpRequest('/staff/argo/mailbox/disconnect', ['lang' => 'ar'])->assertRedirect();
        $this->assertSame(0, $this->database->table('argo_mailboxes')->count());
        $this->assertSame(['argo_mailbox.connected', 'argo_mailbox.disconnected'], $this->database->table('audit_events')->where('subject_type', 'argo_mailbox')->orderBy('id')->pluck('event_type')->all());
    }

    public function test_a_ticket_is_sent_from_the_heads_own_mailbox_to_argo_only_and_filed_once_in_sent(): void
    {
        $this->team();
        $this->ready('head');
        $this->httpRequest('/staff/finance/recipients', ['lang' => 'ar', 'idempotency_key' => $this->formKey(), 'event_type' => 'request', 'email' => 'finance@example.test'])->assertRedirect();
        $key = $this->formKey();
        $files = [UploadedFile::fake()->image('شاشة الخطأ.png', 8, 8), UploadedFile::fake()->createWithContent('log.pdf', self::PDF)];
        $this->report('تعطل شاشة الحجز', $files, $key)->assertRedirect();
        $ticket = $this->ticket('تعطل شاشة الحجز');
        $this->assertSame(['open', $this->actors['head']['id'], $this->actors['head']['department']], [$ticket->status, (int) $ticket->submitted_by_user_id, (int) $ticket->department_id]);
        $this->assertMatchesRegularExpression('/\AARG-[A-HJ-NP-Z2-9]{8}\z/', $ticket->reference);
        $this->assertSame(['accepted', null, 1, 'saved', null, 1], [$ticket->smtp_state, $ticket->smtp_error, (int) $ticket->smtp_attempts, $ticket->copy_state, $ticket->copy_error, (int) $ticket->copy_attempts]);
        $this->assertSame(['head@caesar-road.com', ['dev@argo.example']], [$ticket->sender_email, json_decode($ticket->recipients_json, true)]);

        // One SMTP message, from the head's mailbox to the Argo address only, never the finance recipient.
        $this->assertCount(1, $this->smtp->accepted);
        $sent = $this->smtp->accepted[0];
        $this->assertSame(['head@caesar-road.com', ['dev@argo.example']], [$sent['from'], $sent['recipients']]);
        $this->assertSame('head@caesar-road.com', end($this->smtp->logins));
        // The exact bytes sent are the bytes stored and the bytes filed, seen, in the Sent folder.
        $stored = $this->storedMessage($ticket);
        $this->assertSame($stored, $sent['data']);
        $this->assertSame([$stored], $this->imap->sent);
        $this->assertSame(['\\Seen'], $this->imap->flags);
        $this->assertStringContainsString('Message-ID: <'.$ticket->message_id.'>', $stored);
        $this->assertStringContainsString('head@caesar-road.com', $stored);
        $this->assertStringNotContainsString('finance@example.test', $stored);
        foreach ($this->database->table('argo_ticket_attachments')->where('ticket_id', $ticket->ticket_id)->orderBy('position')->get() as $file) {
            $this->assertStringContainsString(chunk_split(base64_encode((string) file_get_contents(app(ArgoFiles::class)->verified($file->storage_key, $file->sha256, (int) $file->size_bytes))), 76, "\r\n"), $stored);
        }
        $this->assertSame(['image/png', 'application/pdf'], $this->database->table('argo_ticket_attachments')->orderBy('position')->pluck('mime_type')->all());

        // The same form again: no second ticket, mail or copy.
        $this->report('تعطل شاشة الحجز', [], $key)->assertRedirect(route('staff.argo.show', ['reference' => $ticket->reference, 'lang' => 'ar']));
        $this->assertSame([1, 1, 1], [$this->database->table('argo_tickets')->count(), count($this->smtp->accepted), count($this->imap->sent)]);

        $this->httpRequest('/staff/argo/'.$ticket->reference.'?lang=ar')->assertOk()->assertSee('data-argo-outcome="smtp" data-state="accepted"', false)
            ->assertSee('data-argo-outcome="copy" data-state="saved"', false)->assertDontSee('data-argo-resend', false)->assertDontSee('data-argo-save-copy', false);
        $this->http('head2');
        $this->httpRequest('/staff/argo?lang=ar')->assertOk()->assertSee($ticket->reference)->assertSee('رئيس الحجوزات')->assertSee('2026-12-01 10:00')
            ->assertSee('data-argo-status="open"', false);
    }

    public function test_smtp_outcomes_are_truthful_and_only_a_certain_failure_is_sent_again(): void
    {
        $this->team();
        $this->ready('head');
        $this->smtp->replies['.'] = "554 5.7.1 rejected\r\n";
        $this->report('رسالة مرفوضة')->assertRedirect();
        $refused = $this->ticket('رسالة مرفوضة');
        $this->assertSame(['failed', 'smtp_rejected', 1, null], [$refused->smtp_state, $refused->smtp_error, (int) $refused->smtp_attempts, $refused->copy_state]);
        $this->assertSame([], $this->imap->sent, 'Nothing was accepted, so nothing is filed as sent.');
        $this->httpRequest('/staff/argo/'.$refused->reference.'?lang=ar')->assertSee('data-argo-resend', false);

        // Only the sender retries, from their own mailbox.
        $this->http('head2');
        $this->httpRequest('/staff/argo/'.$refused->reference.'?lang=ar')->assertDontSee('data-argo-resend', false)->assertSee('data-argo-only-sender', false);
        $this->httpRequest('/staff/argo/'.$refused->reference.'/resend', ['lang' => 'ar'])->assertRedirect();
        $this->assertSame(1, (int) $this->ticket('رسالة مرفوضة')->smtp_attempts);

        $this->http('head');
        unset($this->smtp->replies['.']);
        $this->httpRequest('/staff/argo/'.$refused->reference.'/resend', ['lang' => 'ar'])->assertRedirect();
        $resent = $this->ticket('رسالة مرفوضة');
        $this->assertSame(['accepted', 2, 'saved'], [$resent->smtp_state, (int) $resent->smtp_attempts, $resent->copy_state]);
        $this->assertSame([1, 1], [count($this->smtp->accepted), count($this->imap->sent)]);
        $this->httpRequest('/staff/argo/'.$refused->reference.'/resend', ['lang' => 'ar'])->assertRedirect();
        $this->httpRequest('/staff/argo/'.$refused->reference.'?lang=ar')->assertSee(__('argo.refused.not_resendable', [], 'ar'));
        $this->assertSame([1, 2], [count($this->smtp->accepted), (int) $this->ticket('رسالة مرفوضة')->smtp_attempts]);

        // The connection ends after the message: it may have been sent, so it is never sent again and has no Sent copy.
        $this->smtp->replies['.'] = null;
        $this->report('نتيجة غير محسومة')->assertRedirect();
        $uncertain = $this->ticket('نتيجة غير محسومة');
        $this->assertSame(['unknown', 'smtp_outcome_unknown', null], [$uncertain->smtp_state, $uncertain->smtp_error, $uncertain->copy_state]);
        $sessions = $this->smtp->sessions;
        $this->httpRequest('/staff/argo/'.$uncertain->reference.'/resend', ['lang' => 'ar'])->assertRedirect();
        $this->assertSame([$sessions, 1, 1], [$this->smtp->sessions, (int) $this->ticket('نتيجة غير محسومة')->smtp_attempts, count($this->imap->sent)]);
        $this->httpRequest('/staff/argo/'.$uncertain->reference.'?lang=ar')->assertSee('data-argo-outcome="smtp" data-state="unknown"', false)->assertDontSee('data-argo-resend', false);

        // A claim left in flight past the lease reads as unknown and is never claimed again.
        unset($this->smtp->replies['.']);
        $this->database->table('argo_ticket_deliveries')->where('ticket_id', $uncertain->ticket_id)->update(['smtp_state' => 'sending', 'smtp_error' => null, 'smtp_completed_at' => null,
            'smtp_attempted_at' => $this->utc('2026-12-01 10:00:00')]);
        $this->tick(400);
        $this->httpRequest('/staff/argo/'.$uncertain->reference.'?lang=ar')->assertSee('data-argo-outcome="smtp" data-state="unknown"', false);
        $this->httpRequest('/staff/argo/'.$uncertain->reference.'/resend', ['lang' => 'ar'])->assertRedirect();
        $this->assertSame(['sending', $sessions], [$this->ticket('نتيجة غير محسومة')->smtp_state, $this->smtp->sessions]);
    }

    public function test_a_sent_copy_failure_after_acceptance_is_retried_without_sending_again(): void
    {
        $this->team();
        $this->ready('head');
        $this->imap->append = 'refuse';
        $this->report('نسخة مرفوضة')->assertRedirect();
        $refused = $this->ticket('نسخة مرفوضة');
        $this->assertSame(['accepted', 'failed', 'append_refused', 1], [$refused->smtp_state, $refused->copy_state, $refused->copy_error, (int) $refused->copy_attempts]);
        $this->httpRequest('/staff/argo/'.$refused->reference.'?lang=ar')->assertSee('data-argo-save-copy', false)->assertDontSee('data-argo-resend', false);

        $this->imap->append = null;
        $this->httpRequest('/staff/argo/'.$refused->reference.'/sent-copy', ['lang' => 'ar'])->assertRedirect();
        $saved = $this->ticket('نسخة مرفوضة');
        $this->assertSame(['accepted', 1, 'saved', 2], [$saved->smtp_state, (int) $saved->smtp_attempts, $saved->copy_state, (int) $saved->copy_attempts]);
        $this->assertSame([1, [$this->storedMessage($saved)]], [count($this->smtp->accepted), $this->imap->sent]);
        $this->httpRequest('/staff/argo/'.$refused->reference.'/sent-copy', ['lang' => 'ar'])->assertRedirect();
        $this->httpRequest('/staff/argo/'.$refused->reference.'?lang=ar')->assertSee(__('argo.refused.not_copyable', [], 'ar'));

        // The server filed the copy but the reply was lost: unknown; the retry finds it by Message-ID and files nothing twice.
        $this->imap->append = 'drop';
        $this->report('نسخة غير محسومة')->assertRedirect();
        $this->assertSame(['unknown', 'append_uncertain'], [$this->ticket('نسخة غير محسومة')->copy_state, $this->ticket('نسخة غير محسومة')->copy_error]);
        $this->imap->append = null;
        $appends = count(array_keys($this->imap->commands, 'APPEND', true));
        $this->httpRequest('/staff/argo/'.$this->ticket('نسخة غير محسومة')->reference.'/sent-copy', ['lang' => 'ar'])->assertRedirect();
        $this->assertSame(['saved', 2, $appends, 2], [$this->ticket('نسخة غير محسومة')->copy_state, count($this->imap->sent), count(array_keys($this->imap->commands, 'APPEND', true)), count($this->smtp->accepted)]);

        // No folder marked \Sent: the copy is refused, never filed by guessing a name.
        $this->imap->list = ['* LIST (\\HasNoChildren) "." "INBOX.Sent"'];
        $this->report('بلا مجلد مرسلة')->assertRedirect();
        $this->assertSame(['accepted', 'failed', 'sent_folder_unknown'], [$this->ticket('بلا مجلد مرسلة')->smtp_state, $this->ticket('بلا مجلد مرسلة')->copy_state, $this->ticket('بلا مجلد مرسلة')->copy_error]);
        $this->assertSame(2, count($this->imap->sent));

        // Only the sender saves their own copy.
        $this->http('head2');
        $this->httpRequest('/staff/argo/'.$this->ticket('بلا مجلد مرسلة')->reference.'/sent-copy', ['lang' => 'ar'])->assertRedirect();
        $this->assertSame(1, (int) $this->ticket('بلا مجلد مرسلة')->copy_attempts);
    }

    public function test_nothing_is_created_or_sent_unless_ready_and_a_later_change_fails_closed(): void
    {
        $this->team();
        $this->http('head');
        $directory = storage_path('app/argo-tickets-private');
        $before = glob($directory.'/*') ?: [];
        $this->report('غير جاهز', [UploadedFile::fake()->createWithContent('log.pdf', self::PDF)])->assertRedirect(route('staff.argo.create', ['lang' => 'ar']));
        $this->httpRequest('/staff/argo/create?lang=ar')->assertSee(__('argo.not_ready.mailbox_missing', [], 'ar'))->assertSee(__('argo.not_ready.no_recipients', [], 'ar'));
        $this->assertSame([0, $before], [$this->database->table('argo_tickets')->count(), glob($directory.'/*') ?: []]);

        $this->ready('head');
        $sessions = $this->smtp->sessions;
        config()->set('argo.mail.enabled', false);
        $this->report('معطل')->assertRedirect();
        $this->httpRequest('/staff/argo/create?lang=ar')->assertSee(__('argo.not_ready.transport_disabled', [], 'ar'));
        config()->set('argo.mail.enabled', true);
        $this->database->table('argo_mailboxes')->update(['email_address' => 'old.head@caesar-road.com']);
        $this->report('هوية متغيرة')->assertRedirect();
        $this->httpRequest('/staff/argo/create?lang=ar')->assertSee(__('argo.not_ready.identity_changed', [], 'ar'));
        $this->assertSame([0, $sessions], [$this->database->table('argo_tickets')->count(), $this->smtp->sessions], 'Refused before anything is stored or sent.');
        $this->database->table('argo_mailboxes')->update(['email_address' => 'head@caesar-road.com']);

        // A ticket whose first send certainly failed, then its mailbox or recipients go away: the retry fails closed.
        $this->smtp->replies['.'] = "451 4.3.0 try later\r\n";
        $this->report('فشل ثم تغيير')->assertRedirect();
        unset($this->smtp->replies['.']);
        $this->httpRequest('/staff/argo/mailbox/disconnect', ['lang' => 'ar'])->assertRedirect();
        $sessions = $this->smtp->sessions;
        $this->httpRequest('/staff/argo/'.$this->ticket('فشل ثم تغيير')->reference.'/resend', ['lang' => 'ar'])->assertRedirect();
        $this->assertSame(['failed', 'mailbox_missing', 2, $sessions], [$this->ticket('فشل ثم تغيير')->smtp_state, $this->ticket('فشل ثم تغيير')->smtp_error,
            (int) $this->ticket('فشل ثم تغيير')->smtp_attempts, $this->smtp->sessions]);
        $this->ready('head');
        $sessions = $this->smtp->sessions;
        $recipient = $this->database->table('argo_recipients')->whereNull('effective_until')->value('id');
        $this->httpRequest('/staff/argo/recipients/'.$recipient.'/end', ['lang' => 'ar', 'idempotency_key' => $this->formKey()])->assertRedirect();
        $this->httpRequest('/staff/argo/'.$this->ticket('فشل ثم تغيير')->reference.'/resend', ['lang' => 'ar'])->assertRedirect();
        $this->assertSame(['failed', 'no_recipients', $sessions], [$this->ticket('فشل ثم تغيير')->smtp_state, $this->ticket('فشل ثم تغيير')->smtp_error, $this->smtp->sessions]);
        $this->assertSame(0, count($this->smtp->accepted));
    }

    public function test_attachments_are_private_files_of_the_department_heads_only(): void
    {
        $this->team();
        $this->ready('head');
        $this->report('ملف خاص', [UploadedFile::fake()->createWithContent('سجل الخطأ.pdf', self::PDF)])->assertRedirect();
        $ticket = $this->ticket('ملف خاص');
        $file = $this->database->table('argo_ticket_attachments')->sole();
        $path = app(ArgoFiles::class)->path($file->storage_key);
        $this->assertStringStartsWith(storage_path('app'), $path);
        $this->assertStringNotContainsString(public_path(), $path);
        $url = '/staff/argo/'.$ticket->reference.'/files/'.$file->id.'?lang=ar';

        $this->http('head2');
        $download = $this->httpRequest($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));
        $this->assertSame(self::PDF, file_get_contents($download->baseResponse->getFile()->getPathname()));
        $this->httpRequest('/staff/argo/'.$ticket->reference.'/files/'.($file->id + 999).'?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/argo/ARG-ZZZZZZZZ/files/'.$file->id.'?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/argo/ARG-ZZZZZZZZ?lang=ar')->assertNotFound();

        foreach (['employee', 'staff'] as $actor) {
            $this->http($actor);
            $this->httpRequest($url)->assertForbidden();
            $this->httpRequest('/staff/argo/'.$ticket->reference.'?lang=ar')->assertForbidden();
        }
        file_put_contents($path, 'changed bytes');
        $this->http('head');
        $this->httpRequest($url)->assertNotFound();
    }

    public function test_status_is_set_by_hand_by_any_head_of_the_department_and_audited(): void
    {
        $this->team();
        $this->ready('head');
        $this->report('حالة البلاغ')->assertRedirect();
        $reference = $this->ticket('حالة البلاغ')->reference;
        $status = fn (string $value): TestResponse => $this->httpRequest('/staff/argo/'.$reference.'/status', ['lang' => 'ar', 'status' => $value])
            ->assertRedirect(route('staff.argo.show', ['reference' => $reference, 'lang' => 'ar']));

        $this->http('head2');
        $status('under_review');
        $row = $this->ticket('حالة البلاغ');
        $this->assertSame(['under_review', $this->actors['head2']['id'], null], [$row->status, (int) $row->status_changed_by_user_id, $row->closed_at]);
        $status('under_review');
        $this->httpRequest('/staff/argo/'.$reference.'?lang=ar')->assertSee(__('argo.status_already', [], 'ar'))->assertSee('رئيسة الحجوزات');
        $status('closed');
        $this->assertNotNull($this->ticket('حالة البلاغ')->closed_at);
        $status('resolved');
        $this->assertSame('closed', $this->ticket('حالة البلاغ')->status);
        $status('open');
        $this->assertSame(['open', null], [$this->ticket('حالة البلاغ')->status, $this->ticket('حالة البلاغ')->closed_at]);
        $this->assertSame(['argo_ticket.reported', 'argo_ticket.status_changed', 'argo_ticket.status_changed', 'argo_ticket.status_changed'],
            $this->database->table('audit_events')->where('subject_type', 'argo_ticket')->orderBy('id')->pluck('event_type')->all());
        $this->http('employee');
        $this->httpRequest('/staff/argo/'.$reference.'/status', ['lang' => 'ar', 'status' => 'closed'])->assertForbidden();
        $this->assertSame('open', $this->ticket('حالة البلاغ')->status);
    }

    public function test_the_follow_up_popup_comes_once_per_damascus_day_after_24_hours_and_never_for_closed_tickets(): void
    {
        $this->team();
        $this->ready('head');
        $this->report('البلاغ الأول')->assertRedirect();
        $this->moveTo('2026-12-01 12:00:00');
        $this->httpUser = null;
        $this->http('head');
        $this->report('البلاغ الثاني')->assertRedirect();
        $this->report('بلاغ مغلق')->assertRedirect();
        $closed = $this->ticket('بلاغ مغلق')->reference;
        $this->httpRequest('/staff/argo/'.$closed.'/status', ['lang' => 'ar', 'status' => 'closed'])->assertRedirect();
        [$first, $second] = [$this->ticket('البلاغ الأول')->reference, $this->ticket('البلاغ الثاني')->reference];
        $notifications = $this->database->table('user_notifications')->count();
        $mails = count($this->smtp->accepted);
        $popup = fn (): TestResponse => $this->httpRequest('/staff/argo/reminder?lang=ar', []);

        $this->moveTo('2026-12-02 09:59:00');
        $this->httpUser = null;
        $this->http('head');
        $popup()->assertNoContent();
        $this->assertSame(0, $this->database->table('argo_reminder_days')->count(), 'Before 24 hours nothing is due and the day stays open.');
        $this->tick(120);
        $html = (string) $popup()->assertOk()->json('html');
        $this->assertStringContainsString($first, $html);
        $this->assertStringNotContainsString($second, $html);
        $this->assertStringNotContainsString($closed, $html);
        $this->assertStringContainsString(route('staff.argo.show', ['reference' => $first, 'lang' => 'ar']), $html);
        $popup()->assertNoContent();
        $day = $this->database->table('argo_reminder_days')->sole();
        $this->assertSame([$this->actors['head']['id'], '2026-12-02', 1], [(int) $day->user_id, $day->reminder_date, (int) $day->ticket_count]);
        $this->assertSame(1, substr_count($this->httpRequest('/staff/argo?lang=ar')->getContent(), 'data-argo-overdue'));

        $this->http('head2');
        $this->assertStringContainsString($first, (string) $popup()->assertOk()->json('html'));
        $popup()->assertNoContent();
        $this->http('employee');
        $popup()->assertForbidden();

        // Still 2 December in Damascus at 23:59; past midnight there it is a new day with both tickets due.
        $this->moveTo('2026-12-02 23:59:00');
        $this->httpUser = null;
        $this->http('head');
        $popup()->assertNoContent();
        $this->tick(120);
        $html = (string) $popup()->assertOk()->json('html');
        $this->assertStringContainsString($first, $html);
        $this->assertStringContainsString($second, $html);
        $this->assertSame([2, '2026-12-03'], [(int) $this->database->table('argo_reminder_days')->where('user_id', $this->actors['head']['id'])->orderByDesc('reminder_date')->value('ticket_count'),
            $this->database->table('argo_reminder_days')->where('user_id', $this->actors['head']['id'])->max('reminder_date')]);
        $this->assertSame([$notifications, $mails], [$this->database->table('user_notifications')->count(), count($this->smtp->accepted)], 'Internal only: no notification row, no mail.');

        foreach ([$first, $second] as $reference) {
            $this->httpRequest('/staff/argo/'.$reference.'/status', ['lang' => 'ar', 'status' => 'closed'])->assertRedirect();
        }
        $this->moveTo('2026-12-04 10:00:00');
        $this->httpUser = null;
        $this->http('head');
        $popup()->assertNoContent();
        $this->assertSame(0, $this->database->table('argo_reminder_days')->where('reminder_date', '2026-12-04')->count());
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
}
