<?php

namespace Tests\Feature;

use App\Finance\FinanceDelivery;
use App\Finance\FinanceRoutes;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Visa\VisaChangeRequests;
use App\Visa\VisaPendingUploads;
use App\Visa\VisaRequestCreation;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mime\Email;
use Symfony\Component\Process\Process;
use Tests\Support\LegacyVisaInitialApproval;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

/**
 * Real MariaDB financial worker. Notifications come from the real approval services with real private files; only the SMTP
 * server is replaced, by a scripted stream under the installed Symfony SMTP transport, so protocol handling stays real.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class FinanceDeliveryTest extends StaffSetupTestCase
{
    use LegacyVisaInitialApproval;

    private const CHILDREN = [
        'finance_delivery_attempts', 'finance_recipients', 'finance_notification_attachments', 'finance_notifications', 'finance_routes',
        'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_proposals', 'visa_change_requests',
        'visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
    ];

    private const CATALOG = ['visa_services', 'visa_types', 'visa_suppliers', 'visa_countries'];

    private string $files;

    private array $catalog = [];

    private array $employee;

    private int $keys = 0;

    private FinanceSmtpStream $smtp;

    private EsmtpTransport $transport;

    private float $clock;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([...self::CHILDREN, ...self::CATALOG] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-finance-delivery-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('mail.from', ['address' => 'crm-sender@example.test', 'name' => 'Caesar CRM']);
        config()->set('finance.mail_locale', 'ar');
        $this->smtp = new FinanceSmtpStream;
        $this->smtp->setTimeout(30);
        $this->transport = new EsmtpTransport('127.0.0.1', 2525, false, null, null, $this->smtp);
        Mail::mailer('smtp')->setSymfonyTransport($this->transport);

        $this->activeStaff('department_head');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->employee = $this->member('employee', 'employee@example.test');
        $times = ['created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')];
        $item = fn (string $ar, ?string $en, array $extra = []) => ['name_ar' => $ar, 'name_en' => $en, 'normalized_name' => $ar, 'status' => 'active', 'display_order' => 1] + $extra + $times;
        $this->catalog['country'] = $this->database->table('visa_countries')->insertGetId($item('الأردن', 'Jordan'));
        $this->catalog['type'] = $this->database->table('visa_types')->insertGetId($item('سياحية', 'Tourist', ['country_id' => $this->catalog['country']]));
        $this->catalog['supplier'] = $this->database->table('visa_suppliers')->insertGetId($item('مورد معتمد', 'Supplier'));
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            // Close before releasing this fixture, never later through GC inside another test's transaction.
            if (isset($this->transport)) {
                $this->transport->stop();
                $this->smtp->beforeAccept = null;
                $this->smtp->onHandshake = null;
                $this->smtp->replies = [];
            }
            $this->database->statement('SET timestamp = DEFAULT');
            $this->database->table('user_notifications')->delete();
            $this->database->table('notification_events')->delete();
            $this->database->table('finance_notifications')->update(['previous_notification_id' => null]);
            foreach ([...self::CHILDREN, ...self::CATALOG] as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->table('visa_request_sequences')->where('id', 1)->update(['next_value' => 1]);
        }
        Storage::forgetDisk(VisaPendingUploads::DISK);
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    private function member(string $role, string $email): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'موظف المالية', 'display_name_en' => 'Finance Clerk', 'recovery_email' => $email,
            'department_id' => $this->staff['department'], 'role' => $role, 'preferred_locale' => 'ar',
        ]);
        $id = (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id');
        $session = $this->store();
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], $handoff['temporary_password']);
        app(StaffFirstLogin::class)->changePassword($session, $handoff['temporary_password'], self::PASSWORD);
        $this->database->table('users')->where('id', $id)->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($session);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($session, $handoff['account_code'], self::PASSWORD, $this->device()));

        return ['id' => $id, 'session' => $session];
    }

    private function key(): string
    {
        return 'finance-key-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    /** @param  list<string>  $emails  approved_change recipients opened through the real settings service */
    private function routes(array $emails): void
    {
        foreach ($emails as $email) {
            app(FinanceRoutes::class)->add($this->staffSession, $this->key(), ['event_type' => 'approved_change', 'email' => $email]);
        }
    }

    /** A real request, made ready by the scanner stand-in, changed by the creator and approved by the head; the notification. */
    private function approved(): object
    {
        $uploads = [];
        foreach (['passport.png' => 'png', 'form.pdf' => 'pdf'] as $name => $type) {
            $path = $this->files.'/in/'.bin2hex(random_bytes(8));
            file_put_contents($path, VisaPendingUploadsTest::bytes($type));
            $uploads[] = new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
        }
        $publicId = app(VisaRequestCreation::class)->create($this->employee['session'], $this->key(), VisaRequestInputTest::valid([
            'country_id' => (string) $this->catalog['country'], 'visa_type_id' => (string) $this->catalog['type'],
            'supplier_id' => (string) $this->catalog['supplier'], 'passports' => ['n1234567', 'P 765 4321'],
        ]), $uploads)['public_id'];
        $requestId = (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
        $this->database->table('visa_requests')->where('id', $requestId)->update(['preparation_status' => 'ready']);
        $this->database->table('visa_attachments')->where('visa_request_id', $requestId)
            ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        // D-255 (V-BASIC2): the historical initial approval (legacy fixture) with a real request route comes first. Its request notice is delivered
        // by the real worker through the same SMTP boundary as an explicit baseline; the network double is then re-zeroed and
        // the connection closed, so every assertion below concerns only the approved_change notice under test.
        if (! $this->database->table('finance_routes')->where('event_type', 'request')->exists()) {
            app(FinanceRoutes::class)->add($this->staffSession, $this->key(), ['event_type' => 'request', 'email' => 'request-baseline@example.test']);
        }
        $this->legacyInitialApproval($this->staffSession, $publicId, $this->key(), 1);
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue(10), 'only the request notice baseline is sent');
        Mail::mailer('smtp')->getSymfonyTransport()->stop();
        [$this->smtp->accepted, $this->smtp->connections, $this->smtp->dataCount] = [[], 0, 0];
        $changes = app(VisaChangeRequests::class);
        $changes->propose($this->employee['session'], $publicId, $this->key(), [
            'expected_version' => 1, 'values' => ['status' => 'issued', 'customer_name' => 'عميل <b>معدل</b>'], 'employee_note' => 'صدرت اليوم',
        ]);
        $changes->claim($this->staffSession, $publicId, $this->key(), ['expected_proposal' => 1, 'expected_version' => 1]);
        $changes->accept($this->staffSession, $publicId, $this->key(), ['expected_proposal' => 1, 'expected_version' => 1]);
        $this->clock = (float) $this->database->selectOne('SELECT UNIX_TIMESTAMP(NOW(6)) AS t')->t;

        return $this->database->table('finance_notifications')->where('visa_request_id', $requestId)->where('event_type', 'approved_change')->first();
    }

    /** Moves the database clock of this connection; the worker reads only this clock. */
    private function atClock(int $seconds): void
    {
        $this->database->statement('SET timestamp = '.sprintf('%.6F', $this->clock + $seconds));
    }

    private function deliver(int $limit = 10): array
    {
        return app(FinanceDelivery::class)->deliverDue($limit);
    }

    /** Attempts of one notification only; the request notice baseline of the D-255 fixture has its own. */
    private function notificationAttempts(int $notification): Builder
    {
        return $this->database->table('finance_delivery_attempts as a')->join('finance_recipients as r', 'r.id', '=', 'a.finance_recipient_id')
            ->where('r.finance_notification_id', $notification);
    }

    /** @return array<string, list<array{0: int, 1: string, 2: ?string, 3: ?string}>> email => [number, trigger, result, code] */
    private function attempts(int $notification): array
    {
        $rows = $this->database->table('finance_delivery_attempts as a')->join('finance_recipients as r', 'r.id', '=', 'a.finance_recipient_id')
            ->where('r.finance_notification_id', $notification)->orderBy('r.email_snapshot')->orderBy('a.attempt_number')
            ->get(['r.email_snapshot', 'a.attempt_number', 'a.trigger_kind', 'a.result', 'a.safe_error_code']);
        $attempts = [];
        foreach ($rows as $row) {
            $attempts[$row->email_snapshot][] = [(int) $row->attempt_number, $row->trigger_kind, $row->result, $row->safe_error_code];
        }

        return $attempts;
    }

    /** @return array{0: string, 1: ?string, 2: array<string, string>} notification status, next attempt and recipient states */
    private function state(int $notification): array
    {
        $row = $this->database->table('finance_notifications')->where('id', $notification)->first();

        return [$row->status, $row->next_attempt_at, $this->database->table('finance_recipients')->where('finance_notification_id', $notification)
            ->orderBy('email_snapshot')->pluck('delivery_status', 'email_snapshot')->all()];
    }

    private function accepted(string $email): int
    {
        return count(array_filter($this->smtp->accepted, fn (array $message): bool => $message[0] === $email));
    }

    /**
     * The decoded body of the one MIME part with this text type, anchored at the headers Symfony Mime writes for a text
     * part and ending at the next boundary line.
     */
    private function part(string $raw, string $type): string
    {
        $pattern = '/^Content-Type: '.preg_quote($type, '/')."; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n(.*?)\r\n--[^\r\n]+/ms";
        $this->assertSame(1, preg_match_all($pattern, $raw, $parts), "exactly one $type part");

        return quoted_printable_decode($parts[1][0]);
    }

    public function test_delivers_frozen_content_and_verified_files_once_per_recipient_despite_later_edits(): void
    {
        $this->routes(['finance-b@example.test', 'finance-a@example.test']);
        $notification = $this->approved();
        $payload = json_decode($notification->payload_snapshot, true);
        $this->assertSame(['ar', 'Finance Clerk', 'موظف المالية'], [$payload['locale'], $payload['display']['creator']['en'], $payload['display']['creator']['ar']]);
        $this->assertSame($this->database->table('users')->where('id', $this->staff['id'])->value('display_name_ar'), $payload['display']['approver']['ar']);

        // Later edits to people, routes and the request never reach the already frozen notification.
        $this->database->table('users')->where('id', $this->employee['id'])->update(['display_name_ar' => 'اسم لاحق']);
        $this->routes(['late@example.test']);
        $this->database->table('visa_requests')->where('id', $notification->visa_request_id)->update(['customer_name' => 'تعديل لاحق']);
        $files = $this->database->table('finance_notification_attachments as s')->join('visa_attachments as a', 'a.id', '=', 's.visa_attachment_id')
            ->where('s.finance_notification_id', $notification->id)->orderBy('s.id')->get(['s.filename_snapshot', 'a.storage_key']);
        $this->assertCount(2, $files);

        $streams = count(get_resources('stream'));
        $this->artisan('finance:deliver-notifications', ['--limit' => 10])
            ->expectsOutput('{"delivered":2,"failed":0,"unknown":0}')->doesntExpectOutputToContain('@')->assertExitCode(0);
        $this->assertSame($streams, count(get_resources('stream')), 'every private spool and source handle is closed');

        $this->assertSame(['finance-a@example.test', 'finance-b@example.test'], array_column($this->smtp->accepted, 0));
        foreach ($this->smtp->accepted as [, $data]) {
            $flat = str_replace("\r\n", '', $data);
            foreach ($files as $file) {
                $this->assertStringContainsString($file->filename_snapshot, $data);
                $this->assertStringContainsString(base64_encode(Storage::disk(VisaPendingUploads::DISK)->get($file->storage_key)), $flat);
            }
            $this->assertStringNotContainsString('late@example.test', $data);
        }
        $html = $this->part($this->smtp->accepted[0][1], 'text/html');
        $text = $this->part($this->smtp->accepted[0][1], 'text/plain');
        $this->assertStringStartsWith('<!doctype html>', ltrim($html));
        $this->assertStringContainsString('عميل <b>معدل</b>', $text, 'the plain part carries the frozen value as text');
        $this->assertStringNotContainsString('تعديل لاحق', $text);
        $this->assertStringContainsString('موظف المالية', $html);
        $this->assertStringContainsString('عميل &lt;b&gt;معدل&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('اسم لاحق', $html);
        $this->assertStringNotContainsString('تعديل لاحق', $html);
        $this->assertStringNotContainsString('عميل <b>معدل</b>', $html);

        $this->assertSame(['delivered', null, ['finance-a@example.test' => 'delivered', 'finance-b@example.test' => 'delivered']], $this->state($notification->id));
        $this->assertNotNull($this->database->table('finance_notifications')->where('id', $notification->id)->value('delivered_at'));
        $this->assertSame(['finance-a@example.test' => [[1, 'automatic', 'delivered', null]], 'finance-b@example.test' => [[1, 'automatic', 'delivered', null]]],
            $this->attempts($notification->id));
        $this->atClock(3600);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertCount(2, $this->smtp->accepted);
    }

    public function test_confirmed_refusals_retry_after_two_and_ten_minutes_then_need_attention(): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $this->smtp->replies['RCPT'] = "550 5.1.1 mailbox unavailable\r\n";

        $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $this->deliver());
        [$status, $next] = $this->state($notification->id);
        $finished = $this->notificationAttempts($notification->id)->value('a.finished_at');
        $this->assertSame(['retry_wait', (new \DateTimeImmutable($finished))->modify('+120 seconds')->format('Y-m-d H:i:s.u')], [$status, $next]);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->atClock(119);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());

        $this->atClock(121);
        $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $this->deliver());
        $this->atClock(121 + 599);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->atClock(121 + 601);
        $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $this->deliver());
        $this->assertSame(['failed_attention', null, ['finance-a@example.test' => 'failed_attention']], $this->state($notification->id));
        $this->assertSame(['finance-a@example.test' => [[1, 'automatic', 'failed', 'smtp_rejected'], [2, 'automatic', 'failed', 'smtp_rejected'],
            [3, 'automatic', 'failed', 'smtp_rejected']]], $this->attempts($notification->id));

        unset($this->smtp->replies['RCPT']);
        $this->atClock(86400);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame([], $this->smtp->accepted);
    }

    public function test_handshake_failure_is_retried_but_an_unanswered_message_is_unknown_and_never_resent(): void
    {
        $this->routes(['finance-a@example.test', 'finance-b@example.test']);
        $notification = $this->approved();
        $this->smtp->maxConnections = 0;
        $this->assertSame(['delivered' => 0, 'failed' => 2, 'unknown' => 0], $this->deliver());
        $this->assertSame(['retry_wait', ['finance-a@example.test' => 'retry_wait', 'finance-b@example.test' => 'retry_wait']],
            array_values(array_diff_key($this->state($notification->id), [1 => true])));

        $this->smtp->maxConnections = PHP_INT_MAX;
        $this->smtp->replies['.'] = null;
        $this->atClock(121);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 2], $this->deliver());
        $this->assertSame(['unknown', null, ['finance-a@example.test' => 'unknown', 'finance-b@example.test' => 'unknown']], $this->state($notification->id));
        $this->assertSame([[1, 'automatic', 'failed', 'smtp_unavailable'], [2, 'automatic', 'unknown', 'smtp_outcome_unknown']],
            $this->attempts($notification->id)['finance-a@example.test']);
        $this->assertSame(2, $this->smtp->dataCount);

        unset($this->smtp->replies['.']);
        $this->atClock(86400);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame(2, $this->smtp->dataCount);
    }

    public function test_partial_delivery_stays_due_and_retries_only_the_refused_recipient(): void
    {
        $this->routes(['finance-a@example.test', 'finance-b@example.test']);
        $notification = $this->approved();
        $this->smtp->replies['RCPT'] = fn (FinanceSmtpStream $smtp): string => $smtp->recipient === 'finance-b@example.test' ? "451 4.3.0 try later\r\n" : "250 OK\r\n";

        $this->assertSame(['delivered' => 1, 'failed' => 1, 'unknown' => 0], $this->deliver());
        [$status, $next, $recipients] = $this->state($notification->id);
        $this->assertSame(['partial', ['finance-a@example.test' => 'delivered', 'finance-b@example.test' => 'retry_wait']], [$status, $recipients]);
        $this->assertNotNull($next);
        $this->assertNull($this->database->table('finance_notifications')->where('id', $notification->id)->value('delivered_at'));

        unset($this->smtp->replies['RCPT']);
        $this->atClock(121);
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame([1, 1], [$this->accepted('finance-a@example.test'), $this->accepted('finance-b@example.test')]);
        $this->assertSame('delivered', $this->state($notification->id)[0]);
    }

    public function test_batch_limit_counts_recipients_and_unknown_or_unsupported_rows_never_strand_others(): void
    {
        $this->routes(['finance-a@example.test', 'finance-b@example.test', 'finance-c@example.test']);
        $notification = $this->approved();
        // An older event type without a sender is never claimed and never consumes the batch.
        $other = $this->database->table('finance_notifications')->insertGetId([
            'visa_request_id' => $notification->visa_request_id, 'record_version' => 1, 'department_id' => $notification->department_id,
            'creator_user_id' => $notification->creator_user_id, 'event_type' => 'void', 'event_key' => 'visa_request:'.$notification->visa_request_id.':v1:void',
            'payload_snapshot' => '{"public_id":"x"}', 'status' => 'queued', 'created_at' => '2026-01-01 00:00:00', 'next_attempt_at' => '2026-01-01 00:00:00',
        ]);
        $this->database->table('finance_recipients')->insert(['finance_notification_id' => $other, 'email_snapshot' => 'old@example.test', 'delivery_status' => 'queued']);
        $this->smtp->replies['.'] = fn (FinanceSmtpStream $smtp): ?string => $smtp->recipient === 'finance-a@example.test' ? null : "250 Ok: queued as FIN\r\n";

        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 1], $this->deliver(1));
        $this->assertSame(['queued', ['finance-a@example.test' => 'unknown', 'finance-b@example.test' => 'queued', 'finance-c@example.test' => 'queued']],
            array_values(array_diff_key($this->state($notification->id), [1 => true])));
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $this->deliver(1));
        $this->assertSame('partial', $this->state($notification->id)[0]);
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $this->deliver(1));
        $this->assertSame(['unknown', null, ['finance-a@example.test' => 'unknown', 'finance-b@example.test' => 'delivered', 'finance-c@example.test' => 'delivered']],
            $this->state($notification->id));
        $this->assertSame(3, $this->notificationAttempts($notification->id)->count());
        $this->assertSame(['queued', 'queued'], [$this->database->table('finance_notifications')->where('id', $other)->value('status'),
            $this->database->table('finance_recipients')->where('finance_notification_id', $other)->value('delivery_status')]);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver(10));
    }

    /** A second worker started while the first is inside SMTP (same process, same connection) sees the open attempt. */
    public function test_worker_reentered_during_an_inflight_send_skips_the_open_attempt_and_expiry_beats_the_late_result(): void
    {
        $this->routes(['finance-a@example.test', 'finance-b@example.test']);
        $notification = $this->approved();
        $inner = null;
        $this->smtp->beforeAccept = function (FinanceSmtpStream $smtp) use (&$inner): void {
            if ($smtp->recipient === 'finance-a@example.test' && $inner === null) {
                $inner = $this->deliver();
            }
        };
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $inner, 'the second worker only progressed the other recipient');
        $this->assertSame([1, 1], [$this->accepted('finance-a@example.test'), $this->accepted('finance-b@example.test')]);
        $this->assertSame('delivered', $this->state($notification->id)[0]);

        $this->routes(['finance-c@example.test']);
        $second = $this->approved();
        $inner = null;
        $ran = false;
        $this->smtp->beforeAccept = function () use (&$inner, &$ran): void {
            if (! $ran) {
                $ran = true;
                $this->atClock(301);
                $inner = $this->deliver();
            }
        };
        // The server accepted a, but its lease ran out first: the second worker recorded unknown, delivered the others, and
        // the first worker's late result cannot rewrite it.
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 1], $this->deliver());
        $this->assertSame(['delivered' => 2, 'failed' => 0, 'unknown' => 1], $inner);
        $attempts = $this->attempts($second->id);
        $this->assertSame([[1, 'automatic', 'unknown', 'lease_expired']], $attempts['finance-a@example.test']);
        $this->assertSame([[1, 'automatic', 'delivered', null]], $attempts['finance-c@example.test']);
        $this->atClock(86400);
        $this->smtp->beforeAccept = null;
        $before = count($this->smtp->accepted);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame($before, count($this->smtp->accepted));
    }

    public function test_completion_after_lease_expiry_is_unknown_even_without_another_worker(): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $this->smtp->beforeAccept = fn () => $this->atClock(301);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 1], $this->deliver());
        $this->assertSame(['unknown', null, ['finance-a@example.test' => 'unknown']], $this->state($notification->id));
        $this->assertSame([[1, 'automatic', 'unknown', 'lease_expired']], $this->attempts($notification->id)['finance-a@example.test']);
    }

    public function test_file_checks_refuse_changed_missing_and_quarantined_bytes(): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $file = $this->database->table('finance_notification_attachments as s')->join('visa_attachments as a', 'a.id', '=', 's.visa_attachment_id')
            ->where('s.finance_notification_id', $notification->id)->orderBy('s.id')->first(['a.id', 'a.storage_key']);
        $disk = Storage::disk(VisaPendingUploads::DISK);
        $bytes = $disk->get($file->storage_key);

        $disk->put($file->storage_key, $bytes.'x');
        $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $this->deliver());
        $disk->delete($file->storage_key);
        $this->atClock(121);
        $this->deliver();
        $disk->put($file->storage_key, $bytes);
        $this->database->table('visa_attachments')->where('id', $file->id)->update(['scan_status' => 'quarantined']);
        $this->atClock(121 + 601);
        $this->deliver();
        $this->assertSame(['finance-a@example.test' => [[1, 'automatic', 'failed', 'attachment_mismatch'], [2, 'automatic', 'failed', 'attachment_missing'],
            [3, 'automatic', 'failed', 'attachment_unavailable']]], $this->attempts($notification->id));
        $this->assertSame(0, $this->smtp->connections, 'no SMTP session opens for an unsendable file');
        $this->assertSame('quarantined', $this->database->table('visa_attachments')->where('id', $file->id)->value('scan_status'));
    }

    public static function removedFiles(): array
    {
        return ['clean then removed keeps historical bytes' => [false], 'quarantined by a later scan then removed' => [true]];
    }

    /** D-194: a logically removed file keeps the bytes it had when available, unless a scan after that found a problem. */
    #[DataProvider('removedFiles')]
    public function test_logically_removed_file_is_sent_only_without_a_later_scan_finding(bool $laterScan): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $removed = $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notification->id)->orderBy('id')->value('visa_attachment_id');
        if ($laterScan) {
            $this->database->table('visa_attachments')->where('id', $removed)->update(['scan_status' => 'quarantined', 'scanned_at' => DB::raw('available_at + INTERVAL 1 SECOND')]);
        }
        $this->database->table('visa_attachments')->where('id', $removed)
            ->update(['scan_status' => 'removed', 'removed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'removed_by_user_id' => $this->staff['id']]);

        if ($laterScan) {
            $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $this->deliver());
            $this->assertSame([[1, 'automatic', 'failed', 'attachment_unavailable']], $this->attempts($notification->id)['finance-a@example.test']);
            $this->assertSame([0, []], [$this->smtp->connections, $this->smtp->accepted]);
        } else {
            $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $this->deliver());
            $this->assertSame(['delivered', null, ['finance-a@example.test' => 'delivered']], $this->state($notification->id));
            $this->assertSame(1, $this->accepted('finance-a@example.test'));
        }
        $this->assertSame('removed', $this->database->table('visa_attachments')->where('id', $removed)->value('scan_status'));
    }

    public function test_a_handshake_that_outlives_the_lease_never_starts_the_message(): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $this->smtp->onHandshake = fn () => $this->atClock(301);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 1], $this->deliver());
        $this->assertSame([0, []], [$this->smtp->dataCount, $this->smtp->accepted]);
        $this->assertSame([[1, 'automatic', 'unknown', 'lease_expired']], $this->attempts($notification->id)['finance-a@example.test']);
        $this->smtp->onHandshake = null;
        $this->atClock(86400);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
    }

    public function test_supersession_during_the_handshake_prevents_data_and_completion_never_revives_the_old_event(): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        // Future correction producers use the same persisted supersession contract. No correction service is invented here.
        $replacement = $this->database->table('finance_notifications')->insertGetId([
            'visa_request_id' => $notification->visa_request_id, 'record_version' => $notification->record_version,
            'department_id' => $notification->department_id, 'creator_user_id' => $notification->creator_user_id,
            'event_type' => 'administrative_correction', 'event_key' => 'correction-fixture:'.$notification->id,
            'payload_snapshot' => $notification->payload_snapshot, 'status' => 'queued',
            'created_at' => $notification->created_at, 'next_attempt_at' => $notification->created_at,
        ]);
        $this->smtp->onHandshake = function () use ($notification, $replacement): void {
            $this->database->table('finance_notifications')->where('id', $notification->id)
                ->update(['status' => 'superseded_by_correction', 'superseded_by_id' => $replacement, 'next_attempt_at' => null]);
        };

        $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $this->deliver());
        $this->assertSame([0, []], [$this->smtp->dataCount, $this->smtp->accepted]);
        $this->assertSame(['superseded_by_correction', null, ['finance-a@example.test' => 'retry_wait']], $this->state($notification->id));
        $this->assertSame([[1, 'automatic', 'failed', 'claim_lost']], $this->attempts($notification->id)['finance-a@example.test']);
        $this->atClock(86400);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
    }

    public function test_private_attachment_root_cannot_be_the_public_web_root(): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $public = public_path();
        app()->usePublicPath($this->files.'/disk');
        try {
            $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $this->deliver());
            $this->assertSame([0, []], [$this->smtp->connections, $this->smtp->accepted]);
            $this->assertSame([[1, 'automatic', 'failed', 'attachment_missing']], $this->attempts($notification->id)['finance-a@example.test']);
            $this->assertSame(['available'], $this->database->table('visa_attachments')->distinct()->pluck('scan_status')->all());
        } finally {
            app()->usePublicPath($public);
        }
    }

    public function test_two_worker_processes_blocked_on_the_same_notification_send_exactly_once(): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            require 'tests/Feature/FinanceDeliveryTest.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'), 'unix_socket' => '',
            ]));
            config()->set('mail.default', 'smtp');
            config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
            config()->set('mail.from', ['address' => 'crm-sender@example.test', 'name' => 'Caesar CRM']);
            config()->set('filesystems.disks.visa_attachments.root', getenv('FINANCE_TEST_DISK'));
            $smtp = new Tests\Feature\FinanceSmtpStream;
            $smtp->setTimeout(30);
            Illuminate\Support\Facades\Mail::mailer('smtp')->setSymfonyTransport(
                new Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport('127.0.0.1', 2525, false, null, null, $smtp));
            $app->make(App\Finance\FinanceDelivery::class)->deliverDue();
            echo count($smtp->accepted);
            PHP;
        $processes = [];
        $this->database->beginTransaction();
        $this->database->table('finance_notifications')->where('id', $notification->id)->lockForUpdate()->first();
        try {
            for ($index = 0; $index < 2; $index++) {
                $process = new Process([PHP_BINARY, '-r', $script], base_path(), ['APP_KEY' => config('app.key'), 'FINANCE_TEST_DISK' => $this->files.'/disk'], null, 20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both finance workers must reach the same notification lock.');
                }
                usleep(10000);
            }
        } catch (\Throwable $error) {
            foreach ($processes as $process) {
                $process->stop();
            }
            throw $error;
        } finally {
            $this->database->rollBack();
        }
        try {
            $sent = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $sent[] = $process->getOutput();
            }
            sort($sent);
            $this->assertSame(['0', '1'], $sent);
            $this->assertSame(['finance-a@example.test' => [[1, 'automatic', 'delivered', null]]], $this->attempts($notification->id));
            $this->assertSame('delivered', $this->state($notification->id)[0]);
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }

    public function test_restart_after_acceptance_cannot_turn_an_accepted_message_into_a_failure(): void
    {
        // The hazard is real in the installed transport: a restart after acceptance throws although the server accepted.
        $this->smtp->maxConnections = 1;
        $this->transport->setRestartThreshold(1);
        try {
            $this->transport->send((new Email)->from('crm-sender@example.test')->to('probe@example.test')->subject('probe')->text('probe'));
            $this->fail('A restart after acceptance must fail in this fixture.');
        } catch (TransportException) {
            $this->assertSame(1, count($this->smtp->accepted));
        }
        $this->transport->stop();
        $this->smtp->accepted = [];
        $this->smtp->connections = 0;

        $this->routes(['finance-a@example.test', 'finance-b@example.test']);
        $notification = $this->approved();
        $this->assertSame(['delivered' => 2, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame([1, 2], [$this->smtp->connections, count($this->smtp->accepted)]);
        $this->assertSame('delivered', $this->state($notification->id)[0]);
    }

    public function test_unsafe_transport_or_policy_claims_nothing(): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        foreach ([['mail.default', 'log'], ['mail.default', 'array'], ['mail.default', 'failover'], ['mail.from.address', null],
            ['finance.delivery_delays', [0, 0, 600]], ['finance.delivery_delays', [0, 120]], ['finance.delivery_delays', [60, 120, 600]]] as [$key, $value]) {
            $original = config($key);
            config()->set($key, $value);
            $this->artisan('finance:deliver-notifications')->expectsOutput('finance_delivery_unavailable')->assertExitCode(1);
            config()->set($key, $original);
        }
        $this->artisan('finance:deliver-notifications', ['--limit' => 0])->expectsOutput('finance_delivery_invalid_limit')->assertExitCode(1);
        $this->assertSame(0, $this->notificationAttempts($notification->id)->count());
        $this->assertSame([0, 0], [$this->smtp->connections, count($this->smtp->accepted)]);
    }

    public function test_misconfigured_company_locale_refuses_the_approval_and_english_is_frozen(): void
    {
        $this->routes(['finance-a@example.test']);
        config()->set('finance.mail_locale', 'en');
        $notification = $this->approved();
        config()->set('finance.mail_locale', 'ar');
        $this->assertSame('en', json_decode($notification->payload_snapshot, true)['locale']);
        $this->deliver();
        $this->assertStringContainsString('Subject: [Visa] Approved change to request', $this->smtp->accepted[0][1]);
        config()->set('finance.mail_locale', 'fr');
        $this->routes([]);
        $this->expectException(RuntimeException::class);
        $this->approved();
    }
}

/**
 * Scripted SMTP server behind the real Symfony SmtpTransport; it refuses to run inside a database transaction. SocketStream
 * is final, so the socket methods EsmtpTransport and the identity guard call are provided here without any network.
 */
class FinanceSmtpStream extends AbstractStream
{
    private float $timeout = 0;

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

    /** @var array<string, string|Closure|null> reply override per command; null leaves the command unanswered */
    public array $replies = [];

    /** @var list<array{0: string, 1: string}> recipient and message the server accepted, after SMTP dot unstuffing */
    public array $accepted = [];

    /** @var list<string> DATA bytes exactly as written on the wire, still dot-stuffed, one per terminated DATA */
    public array $wire = [];

    public int $connections = 0;

    public int $maxConnections = PHP_INT_MAX;

    public int $dataCount = 0;

    public string $recipient = '';

    public ?Closure $beforeAccept = null;

    public ?Closure $onHandshake = null;

    private array $queue = [];

    private string $data = '';

    public function initialize(): void
    {
        if ($this->connections >= $this->maxConnections) {
            throw new TransportException('Connection could not be established.');
        }
        $this->connections++;
        $this->queue = ["220 finance.test ESMTP\r\n"];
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
        if ($verb === 'EHLO' && $this->onHandshake !== null) {
            ($this->onHandshake)($this);
        }
        // RFC 5321 4.5.2: the client doubles a leading dot on every DATA line (Symfony's SmtpTransport, across chunk splits too)
        // and the receiving server removes it. A quoted-printable soft break can put a dot at a wire line start, so the
        // accepted message is the unstuffed one a real server stores; the raw bytes stay in $wire for transport assertions.
        $data = preg_replace('/(?:\A|(?<=\r\n))\./', '', $this->data);
        if ($verb === '.') {
            $this->wire[] = $this->data;
            $this->data = '';
            $this->dataCount++;
            $recipient = $this->recipient;
            if ($this->beforeAccept !== null) {
                ($this->beforeAccept)($this);
            }
            $this->recipient = $recipient;
        }
        $default = ['EHLO' => "250-finance.test\r\n250 OK\r\n", 'HELO' => "250 OK\r\n", 'DATA' => "354 go\r\n", '.' => "250 Ok: queued as FIN\r\n",
            'QUIT' => "221 bye\r\n"][$verb] ?? "250 OK\r\n";
        $reply = array_key_exists($verb, $this->replies) ? $this->replies[$verb] : $default;
        $reply = $reply instanceof Closure ? $reply($this) : $reply;
        if ($verb === '.' && is_string($reply) && str_starts_with($reply, '250')) {
            $this->accepted[] = [$this->recipient, $data];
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

    public function hasPendingData(): bool
    {
        return false;
    }

    protected function getReadConnectionDescription(): string
    {
        return 'finance.test';
    }
}
