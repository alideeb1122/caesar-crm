<?php

namespace Tests\Feature;

use App\Finance\FinanceDelivery;
use App\Finance\FinanceManualRetry;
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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Process\Process;
use Tests\Support\LegacyVisaInitialApproval;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

// The scripted SMTP server of the accepted sender test, reused unchanged.
require_once __DIR__.'/FinanceDeliveryTest.php';

/**
 * Real MariaDB manual retry: real sessions, roles, approval producer, command ledger, audit and delivery worker. Automatic
 * budgets are spent by the real worker; only the SMTP server is replaced, by the scripted stream under the installed Symfony
 * SMTP transport.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class FinanceManualRetryTest extends StaffSetupTestCase
{
    use LegacyVisaInitialApproval;

    private const CHILDREN = [
        'finance_manual_retries', 'finance_delivery_attempts', 'finance_recipients', 'finance_notification_attachments', 'finance_notifications', 'finance_routes',
        'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_proposals', 'visa_change_requests',
        'visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
    ];

    private const CATALOG = ['visa_services', 'visa_types', 'visa_suppliers', 'visa_countries'];

    private const TYPE = 'finance_notification.manual_retry';

    private const AUDIT = 'finance_notification.manual_retry_requested';

    private const TRIGGER = 'crm_finance_retry_audit_failure';

    private string $files;

    private array $catalog = [];

    private array $employee;

    private int $keys = 0;

    private FinanceSmtpStream $smtp;

    private EsmtpTransport $transport;

    private float $base;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([...self::CHILDREN, ...self::CATALOG] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-finance-retry-'.bin2hex(random_bytes(8));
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
        $this->employee = $this->member('employee', 'employee@example.test', $this->staff['department']);
        $times = ['created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')];
        $item = fn (string $ar, ?string $en, array $extra = []) => array_replace(['name_ar' => $ar, 'name_en' => $en, 'normalized_name' => $ar, 'status' => 'active', 'display_order' => 1], $extra, $times);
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
            // A previous fixture must not defer SMTP QUIT until GC runs in a later lock-holding test.
            if (isset($this->transport)) {
                $this->transport->stop();
                $this->smtp->beforeAccept = null;
                $this->smtp->onHandshake = null;
                $this->smtp->replies = [];
            }
            $this->database->unprepared('DROP TRIGGER IF EXISTS '.self::TRIGGER);
            $this->database->statement('SET timestamp = DEFAULT');
            $this->database->table('user_notifications')->delete();
            $this->database->table('notification_events')->delete();
            $this->database->table('finance_notifications')->update([
                'previous_notification_id' => null, 'superseded_by_id' => null, 'status' => 'queued', 'next_attempt_at' => null, 'delivered_at' => null,
            ]);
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

    /** An active, signed-in staff member created and activated through the real services. */
    private function member(string $role, string $email, int $department): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'موظف المالية', 'display_name_en' => 'Finance Clerk', 'recovery_email' => $email,
            'department_id' => $department, 'role' => $role, 'preferred_locale' => 'ar',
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
        $this->base = (float) $this->database->selectOne('SELECT UNIX_TIMESTAMP(NOW(6)) AS t')->t;

        return $this->database->table('finance_notifications')->where('visa_request_id', $requestId)->where('event_type', 'approved_change')->first();
    }

    /** Moves this connection's database clock forward from the approval; the commands and the worker read only this clock. */
    private function atClock(int $seconds): void
    {
        $this->database->statement('SET timestamp = '.sprintf('%.6F', $this->base + $seconds));
    }

    private function now(): string
    {
        return $this->database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
    }

    private function deliver(int $limit = 10): array
    {
        return app(FinanceDelivery::class)->deliverDue($limit);
    }

    /**
     * Spends every automatic attempt with the real worker at 0, 2 and 12 minutes: $refused addresses are refused at RCPT,
     * $unknown ones never get an answer to their message, the others are accepted. Leaves the clock at 722 seconds.
     */
    private function exhaust(array $refused, array $unknown = []): void
    {
        $this->smtp->replies['RCPT'] = fn (FinanceSmtpStream $smtp): string => in_array($smtp->recipient, $refused, true) ? "550 5.1.1 mailbox unavailable\r\n" : "250 OK\r\n";
        $this->smtp->replies['.'] = fn (FinanceSmtpStream $smtp): ?string => in_array($smtp->recipient, $unknown, true) ? null : "250 Ok: queued as FIN\r\n";
        foreach ([0, 121, 722] as $seconds) {
            $this->atClock($seconds);
            $this->deliver();
        }
        $this->smtp->replies = [];
    }

    private function asHead(string $key, int $notification, ?Store $session = null): array
    {
        return app(FinanceManualRetry::class)->head($session ?? $this->staffSession, $key, $notification);
    }

    private function asOwner(string $key, int $notification, mixed $reason, ?Store $session = null): array
    {
        return app(FinanceManualRetry::class)->owner($session ?? $this->session, $key, $notification, $reason);
    }

    private function ownerId(): int
    {
        return (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
    }

    /** @return array<string, int> recipient IDs by address */
    private function recipients(int $notification): array
    {
        return $this->database->table('finance_recipients')->where('finance_notification_id', $notification)->pluck('id', 'email_snapshot')
            ->map(fn ($id): int => (int) $id)->all();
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

    /** @return array{0: int, 1: int, 2: int, 3: int} retry requests, ledger rows, request audits and delivery attempts */
    private function written(): array
    {
        return [
            $this->database->table('finance_manual_retries')->count(), $this->database->table('command_attempts')->where('command_type', self::TYPE)->count(),
            $this->database->table('audit_events')->where('event_type', self::AUDIT)->count(),
            // The initial request delivery is a retained fixture baseline, not an approved-change retry attempt.
            $this->database->table('finance_delivery_attempts as a')
                ->join('finance_recipients as r', 'r.id', '=', 'a.finance_recipient_id')
                ->join('finance_notifications as n', 'n.id', '=', 'r.finance_notification_id')
                ->where('n.event_type', 'approved_change')->count(),
        ];
    }

    private function accepted(string $email): int
    {
        return count(array_filter($this->smtp->accepted, fn (array $message): bool => $message[0] === $email));
    }

    /** The access check refuses the command (404 when not found) and nothing is written or sent. */
    private function denied(Closure $command, int $code = 0): void
    {
        [$before, $connections] = [$this->written(), $this->smtp->connections];
        try {
            $command();
            $this->fail('The command must be denied.');
        } catch (AuthorizationException $error) {
            $this->assertSame($code, $error->getCode());
        }
        $this->assertSame([$before, $connections], [$this->written(), $this->smtp->connections]);
    }

    /** The command is refused on $field (with the finance_retry $code message when given) and nothing is written or sent. */
    private function invalid(Closure $command, string $field, ?string $code = null): void
    {
        [$before, $connections] = [$this->written(), $this->smtp->connections];
        try {
            $command();
            $this->fail('The command must be refused.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
            if ($code !== null) {
                $this->assertSame([__('finance_retry.'.$code)], $error->errors()[$field]);
            }
        }
        $this->assertSame([$before, $connections], [$this->written(), $this->smtp->connections]);
    }

    /** The validation messages of $command, run where an assertion failure could be swallowed (inside the SMTP stream). */
    private function errors(Closure $command): array
    {
        try {
            $command();

            return [];
        } catch (ValidationException $error) {
            return $error->errors();
        }
    }

    /** Future correction producers use this persisted supersession contract; no correction service is invented here. */
    private function supersede(object $notification): void
    {
        $replacement = $this->database->table('finance_notifications')->insertGetId([
            'visa_request_id' => $notification->visa_request_id, 'record_version' => $notification->record_version,
            'department_id' => $notification->department_id, 'creator_user_id' => $notification->creator_user_id,
            'event_type' => 'administrative_correction', 'event_key' => 'correction-fixture:'.$notification->id,
            'payload_snapshot' => $notification->payload_snapshot, 'status' => 'queued',
            'created_at' => $notification->created_at, 'next_attempt_at' => $notification->created_at,
        ]);
        $this->database->table('finance_notifications')->where('id', $notification->id)
            ->update(['status' => 'superseded_by_correction', 'superseded_by_id' => $replacement, 'next_attempt_at' => null]);
    }

    /** The decoded body of the one MIME part with this text type. */
    private function part(string $raw, string $type): string
    {
        $pattern = '/^Content-Type: '.preg_quote($type, '/')."; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n(.*?)\r\n--[^\r\n]+/ms";
        $this->assertSame(1, preg_match_all($pattern, $raw, $parts), "exactly one $type part");

        return quoted_printable_decode($parts[1][0]);
    }

    public function test_head_resends_only_confirmed_failures_as_manual_attempts_of_the_same_frozen_event(): void
    {
        $this->routes(['finance-a@example.test', 'finance-b@example.test', 'finance-c@example.test', 'finance-d@example.test']);
        $notification = $this->approved();
        $this->exhaust(['finance-b@example.test', 'finance-d@example.test'], ['finance-c@example.test']);
        $ids = $this->recipients($notification->id);
        $this->assertSame(['failed_attention', null, ['finance-a@example.test' => 'delivered', 'finance-b@example.test' => 'failed_attention',
            'finance-c@example.test' => 'unknown', 'finance-d@example.test' => 'failed_attention']], $this->state($notification->id));
        $history = $this->database->table('finance_delivery_attempts')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        $frozen = [$this->database->table('finance_notifications')->where('id', $notification->id)->value('payload_snapshot'),
            $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notification->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()];
        // Later edits to people, routes and the request never reach the resend.
        $this->database->table('users')->where('id', $this->employee['id'])->update(['display_name_ar' => 'اسم لاحق']);
        $this->routes(['late@example.test']);
        $this->database->table('visa_requests')->where('id', $notification->visa_request_id)->update(['customer_name' => 'تعديل لاحق']);

        [$connections, $now, $attemptsBefore] = [$this->smtp->connections, $this->now(), $this->written()[3]];
        $first = $this->key();
        $this->assertSame(['id' => (int) $notification->id, 'replayed' => false], $this->asHead($first, $notification->id));
        $this->assertSame([2, 1, 1, $attemptsBefore], $this->written(), 'durable requests only: no attempt is opened');
        $this->assertSame($connections, $this->smtp->connections, 'the command never reaches SMTP');
        $this->assertSame(['partial', $now, ['finance-a@example.test' => 'delivered', 'finance-b@example.test' => 'queued',
            'finance-c@example.test' => 'unknown', 'finance-d@example.test' => 'queued']], $this->state($notification->id));
        $requests = $this->database->table('finance_manual_retries')->orderBy('id')->get();
        $this->assertSame([[$ids['finance-b@example.test'], $this->staff['id'], $now, null, null], [$ids['finance-d@example.test'], $this->staff['id'], $now, null, null]],
            $requests->map(fn (object $row): array => [(int) $row->finance_recipient_id, (int) $row->actor_user_id, $row->requested_at, $row->delivery_attempt_id, $row->cancelled_at])->all());
        $audit = $this->database->table('audit_events')->where('event_type', self::AUDIT)->first();
        $user = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $this->assertSame([$this->staff['id'], (int) $user->current_role_id, (int) $user->current_department_id, 'finance_notification', (int) $notification->id,
            (int) $notification->department_id, null, 'success', $now],
            [(int) $audit->actor_user_id, (int) $audit->actor_role_id, (int) $audit->actor_department_id, $audit->subject_type, (int) $audit->subject_id,
                (int) $audit->department_id, $audit->reason, $audit->result, $audit->occurred_at]);
        $this->assertSame(['recipient_ids' => [$ids['finance-b@example.test'], $ids['finance-d@example.test']], 'manual_retry_ids' => $requests->pluck('id')->map(fn ($id): int => (int) $id)->all()],
            json_decode($audit->after_json, true));
        $this->assertStringNotContainsString('@', $audit->before_json.$audit->after_json);

        // b is refused again, d is accepted; the first send leaves the second request due.
        $this->smtp->replies['RCPT'] = fn (FinanceSmtpStream $smtp): string => $smtp->recipient === 'finance-b@example.test' ? "550 5.1.1 mailbox unavailable\r\n" : "250 OK\r\n";
        $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $this->deliver(1));
        $this->assertSame(['partial', $now, ['finance-a@example.test' => 'delivered', 'finance-b@example.test' => 'failed_attention',
            'finance-c@example.test' => 'unknown', 'finance-d@example.test' => 'queued']], $this->state($notification->id));
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->smtp->replies = [];
        $this->assertSame(['failed_attention', null, ['finance-a@example.test' => 'delivered', 'finance-b@example.test' => 'failed_attention',
            'finance-c@example.test' => 'unknown', 'finance-d@example.test' => 'delivered']], $this->state($notification->id));
        $refused = [[1, 'automatic', 'failed', 'smtp_rejected'], [2, 'automatic', 'failed', 'smtp_rejected'], [3, 'automatic', 'failed', 'smtp_rejected']];
        $this->assertSame([
            'finance-a@example.test' => [[1, 'automatic', 'delivered', null]],
            'finance-b@example.test' => [...$refused, [4, 'manual', 'failed', 'smtp_rejected']],
            'finance-c@example.test' => [[1, 'automatic', 'unknown', 'smtp_outcome_unknown']],
            'finance-d@example.test' => [...$refused, [4, 'manual', 'delivered', null]],
        ], $this->attempts($notification->id));
        $manual = $this->database->table('finance_delivery_attempts')->where('trigger_kind', 'manual')->orderBy('id')->get();
        $this->assertSame([[$ids['finance-b@example.test'], $this->staff['id'], $now, $now], [$ids['finance-d@example.test'], $this->staff['id'], $now, $now]],
            $manual->map(fn (object $row): array => [(int) $row->finance_recipient_id, (int) $row->actor_user_id, $row->scheduled_at, $row->started_at])->all());
        $this->assertSame($manual->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            $this->database->table('finance_manual_retries')->orderBy('id')->pluck('delivery_attempt_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame($history, array_slice($this->database->table('finance_delivery_attempts')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(), 0, count($history)),
            'closed attempts are never rewritten');
        $this->assertSame($frozen, [$this->database->table('finance_notifications')->where('id', $notification->id)->value('payload_snapshot'),
            $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notification->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()]);

        // The resend is the same frozen event and files, labelled as a resend, to the same address only.
        $this->assertSame([1, 0, 0, 1], [$this->accepted('finance-a@example.test'), $this->accepted('finance-b@example.test'),
            $this->accepted('finance-c@example.test'), $this->accepted('finance-d@example.test')]);
        $raw = end($this->smtp->accepted)[1];
        [$text, $html] = [$this->part($raw, 'text/plain'), $this->part($raw, 'text/html')];
        $this->assertStringStartsWith(trans('finance_mail.resend_prefix', [], 'ar').' ', $text);
        $this->assertStringContainsString('عميل <b>معدل</b>', $text);
        $this->assertStringContainsString('موظف المالية', $html);
        foreach (['تعديل لاحق', 'اسم لاحق'] as $later) {
            $this->assertStringNotContainsString($later, $text.$html);
        }
        $this->assertStringNotContainsString('late@example.test', $raw);
        foreach ($this->database->table('finance_notification_attachments as s')->join('visa_attachments as a', 'a.id', '=', 's.visa_attachment_id')
            ->where('s.finance_notification_id', $notification->id)->get(['s.filename_snapshot', 'a.storage_key']) as $file) {
            $this->assertStringContainsString($file->filename_snapshot, $raw);
            $this->assertStringContainsString(base64_encode(Storage::disk(VisaPendingUploads::DISK)->get($file->storage_key)), str_replace("\r\n", '', $raw));
        }

        // A definite manual failure allows another explicit request; the unknown recipient is still never resent.
        $this->assertSame(['id' => (int) $notification->id, 'replayed' => false], $this->asHead($this->key(), $notification->id));
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame([5, 'manual', 'delivered', null], $this->attempts($notification->id)['finance-b@example.test'][4]);
        $this->assertSame(['unknown', null, ['finance-a@example.test' => 'delivered', 'finance-b@example.test' => 'delivered',
            'finance-c@example.test' => 'unknown', 'finance-d@example.test' => 'delivered']], $this->state($notification->id));
        $this->invalid(fn () => $this->asHead($this->key(), $notification->id), 'notification', 'nothing_to_retry');
        $this->assertSame(['id' => (int) $notification->id, 'replayed' => true], $this->asHead($first, $notification->id));
        $this->assertSame([3, 2, 2], array_slice($this->written(), 0, 3));

        // No manual outcome ever opens a new automatic budget.
        $this->atClock(86400);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame(3, $this->database->table('finance_delivery_attempts')->where('finance_recipient_id', $ids['finance-b@example.test'])->where('trigger_kind', 'automatic')->count());
        $this->assertSame(0, $this->accepted('finance-c@example.test'));
    }

    public function test_owner_exception_needs_a_reason_and_replays_conflicts_and_pending_duplicates_are_refused(): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $this->exhaust(['finance-a@example.test']);
        $key = $this->key();
        $this->invalid(fn () => $this->asHead('short-key', $notification->id), 'idempotency_key', 'idempotency_key');
        foreach ([null, '', "  \n ", str_repeat('س', 1001), ['سبب']] as $reason) {
            $this->invalid(fn () => $this->asOwner($key, $notification->id, $reason), 'reason');
        }

        $this->assertSame(['id' => (int) $notification->id, 'replayed' => false], $this->asOwner($key, $notification->id, "  إعادة استثنائية بعد تصحيح البريد \n"));
        $this->assertSame(['id' => (int) $notification->id, 'replayed' => true], $this->asOwner($key, $notification->id, 'إعادة استثنائية بعد تصحيح البريد'));
        $this->invalid(fn () => $this->asOwner($key, $notification->id, 'سبب آخر'), 'idempotency_key', 'idempotency_conflict');
        $this->invalid(fn () => $this->asOwner($this->key(), $notification->id, 'سبب آخر'), 'notification', 'busy');
        $this->invalid(fn () => $this->asHead($this->key(), $notification->id), 'notification', 'busy');
        $this->assertSame([1, 1, 1, 3], $this->written());
        $owner = $this->database->table('users')->where('id', $this->ownerId())->first();
        $audit = $this->database->table('audit_events')->where('event_type', self::AUDIT)->first();
        $this->assertSame([(int) $owner->id, (int) $owner->current_role_id, $owner->current_department_id === null ? null : (int) $owner->current_department_id,
            (int) $notification->department_id, 'إعادة استثنائية بعد تصحيح البريد'],
            [(int) $audit->actor_user_id, (int) $audit->actor_role_id, $audit->actor_department_id === null ? null : (int) $audit->actor_department_id,
                (int) $audit->department_id, $audit->reason]);

        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $manual = $this->database->table('finance_delivery_attempts')->where('attempt_number', 4)->first(['trigger_kind', 'actor_user_id']);
        $this->assertSame(['manual', (int) $owner->id], [$manual->trigger_kind, (int) $manual->actor_user_id]);
        // The same request is answered from the ledger after delivery, with nothing repeated.
        $this->assertSame(['id' => (int) $notification->id, 'replayed' => true], $this->asOwner($key, $notification->id, 'إعادة استثنائية بعد تصحيح البريد'));
        $this->invalid(fn () => $this->asHead($this->key(), $notification->id), 'notification', 'nothing_to_retry');
        $this->assertSame([[1, 1, 1, 4], 1], [$this->written(), $this->accepted('finance-a@example.test')]);
        $this->assertSame(['delivered', null, ['finance-a@example.test' => 'delivered']], $this->state($notification->id));
    }

    public function test_only_the_current_head_of_the_original_department_or_the_owner_may_ask(): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $this->exhaust(['finance-a@example.test']);
        $travel = app(Departments::class)->createForOwner($this->session, ['code' => 'TRAVEL', 'name_ar' => 'قسم السفر', 'name_en' => 'Travel', 'display_order' => 2]);
        $hr = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد البشرية', 'name_en' => 'HR', 'display_order' => 3]);
        $travelHead = $this->member('department_head', 'travel-head@example.test', $travel);
        $hrMember = $this->member('hr', 'hr@example.test', $hr);

        foreach ([$this->employee['session'], $hrMember['session'], $travelHead['session']] as $session) {
            $this->denied(fn () => $this->asHead($this->key(), $notification->id, $session));
        }
        // Scope comes before any other check: another department's or a missing notification is the same 404.
        $this->database->table('finance_notifications')->where('id', $notification->id)->update(['department_id' => $travel]);
        $this->denied(fn () => $this->asHead($this->key(), $notification->id), 404);
        $this->database->table('finance_notifications')->where('id', $notification->id)->update(['department_id' => $notification->department_id]);
        $this->denied(fn () => $this->asHead($this->key(), $notification->id + 1000), 404);
        $this->denied(fn () => $this->asOwner($this->key(), $notification->id + 1000, 'سبب'), 404);
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        $this->denied(fn () => $this->asHead($this->key(), $notification->id));
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'active']);
        // Staff sessions are never Owner sessions.
        foreach ([$this->employee['session'], $hrMember['session']] as $session) {
            $this->invalid(fn () => $this->asOwner($this->key(), $notification->id, 'سبب', $session), 'login');
        }

        // The creator moved to another department; the notification keeps its original department and head.
        $this->database->table('users')->where('id', $this->employee['id'])->update(['current_department_id' => $travel]);
        $key = $this->key();
        $this->assertSame(['id' => (int) $notification->id, 'replayed' => false], $this->asHead($key, $notification->id));
        $this->assertSame([1, 1, 1, 3], $this->written());

        // A changed role invalidates the session before the ledger is read, so not even a replay is answered.
        $this->database->table('users')->where('id', $this->staff['id'])
            ->update(['current_role_id' => $this->database->table('roles')->where('key', 'employee')->value('id')]);
        $this->invalid(fn () => $this->asHead($key, $notification->id), 'login');
        $this->assertSame([1, 1, 1, 3], $this->written());
    }

    public function test_an_audit_failure_rolls_back_requests_ledger_and_queue_state(): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $this->exhaust(['finance-a@example.test']);
        $before = $this->state($notification->id);
        $key = $this->key();
        $this->database->unprepared('CREATE TRIGGER '.self::TRIGGER." BEFORE INSERT ON audit_events FOR EACH ROW BEGIN IF NEW.event_type = '".self::AUDIT."' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test audit failure'; END IF; END");
        try {
            $this->asHead($key, $notification->id);
            $this->fail('The audit failure must abort the command.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('test audit failure', $error->getMessage());
        } finally {
            $this->database->unprepared('DROP TRIGGER IF EXISTS '.self::TRIGGER);
        }
        $this->assertSame([[0, 0, 0, 3], $before], [$this->written(), $this->state($notification->id)]);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());

        $this->assertSame(['id' => (int) $notification->id, 'replayed' => false], $this->asHead($key, $notification->id));
        $this->assertSame([1, 1, 1, 3], $this->written());
    }

    public static function refusals(): array
    {
        return [
            'queued before any attempt' => ['queued', 'busy'],
            'automatic retry still waiting' => ['retry_wait', 'busy'],
            'automatic attempt in flight' => ['processing', 'busy'],
            'already delivered' => ['delivered', 'nothing_to_retry'],
            'unknown outcome only' => ['unknown', 'nothing_to_retry'],
            'superseded by a correction' => ['superseded', 'superseded'],
            'failure without a spent automatic budget' => ['mismatch', 'state_mismatch'],
            'event without a sender' => ['unsupported', 'unsupported'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_refuses_automatic_work_and_states_that_must_not_be_resent(string $case, string $code): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $target = (int) $notification->id;
        $seen = null;
        match ($case) {
            'queued' => null,
            'retry_wait', 'mismatch' => $this->smtp->replies['RCPT'] = "550 5.1.1 mailbox unavailable\r\n",
            'processing' => $this->smtp->onHandshake = function () use (&$seen, $target): void {
                $seen ??= [$this->state($target)[2], $this->errors(fn () => $this->asHead($this->key(), $target))];
            },
            'unknown' => $this->smtp->replies['.'] = null,
            'delivered' => null,
            'superseded', 'unsupported' => $this->exhaust(['finance-a@example.test']),
        };
        if (in_array($case, ['retry_wait', 'mismatch', 'processing', 'unknown', 'delivered'], true)) {
            $this->deliver();
        }
        if ($case === 'mismatch') {
            // A recipient marked as needing attention whose automatic budget was not spent is inconsistent history.
            $this->database->table('finance_recipients')->where('finance_notification_id', $target)->update(['delivery_status' => 'failed_attention']);
            $this->database->table('finance_notifications')->where('id', $target)->update(['status' => 'failed_attention', 'next_attempt_at' => null]);
        } elseif ($case === 'superseded') {
            $this->supersede($notification);
        } elseif ($case === 'unsupported') {
            $target = (int) $this->database->table('finance_notifications')->insertGetId([
                'visa_request_id' => $notification->visa_request_id, 'record_version' => 1, 'department_id' => $notification->department_id,
                'creator_user_id' => $notification->creator_user_id, 'event_type' => 'void', 'event_key' => 'visa_request:'.$notification->visa_request_id.':v1:void',
                'payload_snapshot' => '{"public_id":"x"}', 'status' => 'failed_attention', 'created_at' => $notification->created_at, 'next_attempt_at' => null,
            ]);
            $this->database->table('finance_recipients')->insert(['finance_notification_id' => $target, 'email_snapshot' => 'old@example.test', 'delivery_status' => 'failed_attention']);
        }
        $this->smtp->replies = [];
        $this->smtp->onHandshake = null;

        if ($case === 'processing') {
            $this->assertSame([['finance-a@example.test' => 'processing'], ['notification' => [__('finance_retry.busy')]]], $seen);
            $this->assertSame(0, $this->database->table('finance_manual_retries')->count());
        } else {
            $state = $this->state($target);
            $this->invalid(fn () => $this->asHead($this->key(), $target), 'notification', $code);
            $this->invalid(fn () => $this->asOwner($this->key(), $target, 'سبب'), 'notification', $code);
            $this->assertSame($state, $this->state($target));
        }
        $this->assertSame([0, 0, 0], array_slice($this->written(), 0, 3));
    }

    public function test_manual_unknown_and_expired_outcomes_stay_unknown_and_are_never_restarted(): void
    {
        $this->routes(['finance-a@example.test', 'finance-b@example.test']);
        $notification = $this->approved();
        $this->exhaust(['finance-a@example.test', 'finance-b@example.test']);
        $this->asHead($this->key(), $notification->id);
        $this->smtp->replies['.'] = fn (FinanceSmtpStream $smtp): ?string => $smtp->recipient === 'finance-a@example.test' ? null : "250 Ok: queued as FIN\r\n";
        // b is accepted by the server only after its lease ran out.
        $this->smtp->beforeAccept = function (FinanceSmtpStream $smtp): void {
            if ($smtp->recipient === 'finance-b@example.test') {
                $this->atClock(722 + 301);
            }
        };

        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 2], $this->deliver());
        $this->smtp->replies = [];
        $this->smtp->beforeAccept = null;
        $attempts = $this->attempts($notification->id);
        $this->assertSame([[4, 'manual', 'unknown', 'smtp_outcome_unknown'], [4, 'manual', 'unknown', 'lease_expired']],
            [$attempts['finance-a@example.test'][3], $attempts['finance-b@example.test'][3]]);
        $this->assertSame(['unknown', null, ['finance-a@example.test' => 'unknown', 'finance-b@example.test' => 'unknown']], $this->state($notification->id));

        $this->atClock(2000);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->invalid(fn () => $this->asHead($this->key(), $notification->id), 'notification', 'nothing_to_retry');
        $this->assertSame([2, 1, 1, 8], $this->written());
        $this->assertSame(1, $this->accepted('finance-b@example.test'));
    }

    public function test_supersession_while_requests_are_pending_or_in_flight_never_sends_or_revives_the_event(): void
    {
        $this->routes(['finance-a@example.test', 'finance-b@example.test']);
        $notification = $this->approved();
        $this->exhaust(['finance-a@example.test', 'finance-b@example.test']);
        $this->asHead($this->key(), $notification->id);
        $ids = $this->recipients($notification->id);
        $dataCount = $this->smtp->dataCount;
        // The connection stays open between worker runs; closing it makes the next send perform a fresh handshake.
        $this->transport->stop();
        $this->smtp->onHandshake = fn () => $this->supersede($notification);

        // a lost its claim during the handshake; b was never claimed.
        $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $this->deliver());
        $this->smtp->onHandshake = null;
        $this->assertSame([$dataCount, []], [$this->smtp->dataCount, $this->smtp->accepted]);
        $this->assertSame(['superseded_by_correction', null, ['finance-a@example.test' => 'failed_attention', 'finance-b@example.test' => 'queued']],
            $this->state($notification->id));
        $attempts = $this->attempts($notification->id);
        $this->assertSame([[4, 'manual', 'failed', 'claim_lost'], 3], [$attempts['finance-a@example.test'][3], count($attempts['finance-b@example.test'])]);
        $this->assertSame([$ids['finance-a@example.test'] => true, $ids['finance-b@example.test'] => false], $this->database->table('finance_manual_retries')
            ->pluck('delivery_attempt_id', 'finance_recipient_id')->map(fn ($attempt): bool => $attempt !== null)->all());

        $this->atClock(2000);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->invalid(fn () => $this->asHead($this->key(), $notification->id), 'notification', 'superseded');
        $this->assertSame('superseded_by_correction', $this->state($notification->id)[0]);
    }

    /** Commands and a second worker run while the first worker is inside SMTP (same process, real locks and transactions). */
    public function test_commands_during_an_inflight_resend_are_refused_and_another_worker_progresses_the_other_recipient(): void
    {
        $this->routes(['finance-a@example.test', 'finance-b@example.test']);
        $notification = $this->approved();
        $this->exhaust(['finance-a@example.test', 'finance-b@example.test']);
        $this->asHead($this->key(), $notification->id);
        $seen = null;
        $this->smtp->beforeAccept = function (FinanceSmtpStream $smtp) use (&$seen, $notification): void {
            if ($smtp->recipient === 'finance-a@example.test' && $seen === null) {
                $seen = [
                    $this->errors(fn () => $this->asHead($this->key(), $notification->id)),
                    $this->errors(fn () => $this->asOwner($this->key(), $notification->id, 'سبب')),
                ];
                $seen[] = $this->deliver();
            }
        };

        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->smtp->beforeAccept = null;
        $busy = ['notification' => [__('finance_retry.busy')]];
        $this->assertSame([$busy, $busy, ['delivered' => 1, 'failed' => 0, 'unknown' => 0]], $seen);
        $this->assertSame([1, 1], [$this->accepted('finance-a@example.test'), $this->accepted('finance-b@example.test')]);
        $attempts = $this->attempts($notification->id);
        $this->assertSame([[[4, 'manual', 'delivered', null]], [[4, 'manual', 'delivered', null]]],
            [array_slice($attempts['finance-a@example.test'], 3), array_slice($attempts['finance-b@example.test'], 3)]);
        $this->assertSame(['delivered', null], array_slice($this->state($notification->id), 0, 2));
        $this->assertSame([2, 1, 1, 8], $this->written());
    }

    public static function competingCommands(): array
    {
        return ['same head session and key' => ['same'], 'current head against the exceptional Owner' => ['rivals']];
    }

    /** Two real command processes on their own connections, both held behind the parent's notification lock, then released. */
    #[DataProvider('competingCommands')]
    public function test_competing_command_processes_queue_exactly_once(string $case): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $this->exhaust(['finance-a@example.test']);
        $key = $this->key();
        $reason = 'إعادة استثنائية للمالية';
        $commands = $case === 'same'
            ? [[$this->staffSession, 'head', $key, null, $this->staff['id']], [$this->staffSession, 'head', $key, null, $this->staff['id']]]
            : [[$this->staffSession, 'head', $this->key(), null, $this->staff['id']], [$this->session, 'owner', $this->key(), $reason, $this->ownerId()]];
        $attempts = $this->database->table('finance_delivery_attempts')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        $processes = [];
        $this->database->beginTransaction();
        try {
            $this->database->table('finance_notifications')->where('id', $notification->id)->lockForUpdate()->first();
            foreach ($commands as [$session, $role, $commandKey, $commandReason]) {
                $processes[] = $this->commandProcess($session, $role, $commandKey, (int) $notification->id, $commandReason);
            }
            $deadline = microtime(true) + 20;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                foreach ($processes as $process) {
                    $this->assertTrue($process->isRunning(), 'Both commands must wait: '.$process->getErrorOutput().$process->getOutput());
                }
                if (microtime(true) >= $deadline) {
                    $this->fail('Both commands must wait behind the held locks.');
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
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            }
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }

        $accepted = ['id' => (int) $notification->id, 'replayed' => false];
        $winner = array_search($accepted, $results, true);
        $this->assertIsInt($winner, json_encode($results));
        $other = $results[1 - $winner];
        $this->assertSame($case === 'same' ? ['id' => (int) $notification->id, 'replayed' => true] : ['errors' => ['notification' => [__('finance_retry.busy')]]], $other);
        [, , , $winnerReason, $winnerActor] = $commands[$winner];
        $this->assertSame([1, 1, 1, 3], $this->written(), 'one request, ledger row and audit; no attempt was opened');
        $request = $this->database->table('finance_manual_retries')->first();
        $audit = $this->database->table('audit_events')->where('event_type', self::AUDIT)->first();
        $ledger = $this->database->table('command_attempts')->where('command_type', self::TYPE)->first();
        $this->assertSame([$winnerActor, $winnerActor, $winnerReason, $winnerActor, $commands[$winner][2], null],
            [(int) $request->actor_user_id, (int) $audit->actor_user_id, $audit->reason, (int) $ledger->actor_user_id, $ledger->idempotency_key, $request->delivery_attempt_id]);
        $this->assertSame($attempts, $this->database->table('finance_delivery_attempts')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all());
        $this->assertSame(['queued', ['finance-a@example.test' => 'queued']], array_values(array_diff_key($this->state($notification->id), [1 => true])));
        $this->assertSame(0, $this->accepted('finance-a@example.test'));
    }

    /** A real PHP command process using the given saved session on its own connection at this test's database clock. */
    private function commandProcess(Store $session, string $role, string $key, int $notification, ?string $reason): Process
    {
        $session->save();
        $script = <<<'PHP'
            require getcwd().'/vendor/autoload.php';
            $app = require getcwd().'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            [, $sessionId, $directory, $timestamp, $role, $key, $notification, $reason] = $argv;
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
                'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            ]));
            config()->set('session.driver', 'file');
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = '.$timestamp);
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, $directory, 120));
            $session->setId($sessionId);
            $session->start();
            $retry = app(App\Finance\FinanceManualRetry::class);
            try {
                echo json_encode($role === 'owner' ? $retry->owner($session, $key, (int) $notification, $reason) : $retry->head($session, $key, (int) $notification));
            } catch (Illuminate\Validation\ValidationException $error) {
                echo json_encode(['errors' => $error->errors()]);
            }
            PHP;
        $timestamp = sprintf('%.6F', (float) $this->database->selectOne('SELECT UNIX_TIMESTAMP(NOW(6)) AS now')->now);
        $process = new Process([PHP_BINARY, '-r', $script, $session->getId(), $this->sessionDirectory, $timestamp, $role, $key, (string) $notification, $reason ?? ''],
            base_path(), ['APP_KEY' => config('app.key')], null, 60);
        $process->start();

        return $process;
    }

    public function test_two_worker_processes_blocked_on_the_same_notification_consume_the_request_once(): void
    {
        $this->routes(['finance-a@example.test']);
        $notification = $this->approved();
        $this->exhaust(['finance-a@example.test']);
        $this->asHead($this->key(), $notification->id);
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
            // Regression: collect prior SMTP fixtures while the no-SMTP-inside-transaction guard is active.
            gc_collect_cycles();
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
            $this->assertSame([4, 'manual', 'delivered', null], $this->attempts($notification->id)['finance-a@example.test'][3]);
            $this->assertCount(4, $this->attempts($notification->id)['finance-a@example.test']);
            $attempt = $this->database->table('finance_delivery_attempts')->where('trigger_kind', 'manual')->first();
            $this->assertSame([(int) $attempt->id, $this->staff['id']], [(int) $this->database->table('finance_manual_retries')->value('delivery_attempt_id'), (int) $attempt->actor_user_id]);
            $this->assertSame('delivered', $this->state($notification->id)[0]);
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }
}
