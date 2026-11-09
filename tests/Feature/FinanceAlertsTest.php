<?php

namespace Tests\Feature;

use App\Finance\FinanceAlerts;
use App\Finance\FinanceDelivery;
use App\Finance\FinanceManualRetry;
use App\Finance\FinanceRoutes;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Notifications\NotificationCenter;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Visa\VisaChangeRequests;
use App\Visa\VisaPendingUploads;
use App\Visa\VisaRequestCreation;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Process\Process;
use Tests\Support\LegacyVisaInitialApproval;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

// The scripted SMTP server of the accepted sender test, reused unchanged.
require_once __DIR__.'/FinanceDeliveryTest.php';

/**
 * Real MariaDB financial failure alerts: real sessions, roles, approval producer, delivery worker and manual retry command.
 * Failures and successes come from the real worker; only the SMTP server is replaced, by the scripted stream under the
 * installed Symfony SMTP transport.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class FinanceAlertsTest extends StaffSetupTestCase
{
    use LegacyVisaInitialApproval;

    private const CHILDREN = [
        'user_notifications', 'notification_events',
        'finance_manual_retries', 'finance_delivery_attempts', 'finance_recipients', 'finance_notification_attachments', 'finance_notifications', 'finance_routes',
        'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_proposals', 'visa_change_requests',
        'visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
    ];

    private const CATALOG = ['visa_services', 'visa_types', 'visa_suppliers', 'visa_countries'];

    private const TRIGGER = 'crm_finance_alert_inbox_failure';

    private string $files;

    private array $catalog = [];

    private array $employee;

    private int $keys = 0;

    private FinanceSmtpStream $smtp;

    private float $base;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([...self::CHILDREN, ...self::CATALOG] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-finance-alerts-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('mail.from', ['address' => 'crm-sender@example.test', 'name' => 'Caesar CRM']);
        config()->set('finance.mail_locale', 'ar');
        $this->smtp = new FinanceSmtpStream;
        $this->smtp->setTimeout(30);
        Mail::mailer('smtp')->setSymfonyTransport(new EsmtpTransport('127.0.0.1', 2525, false, null, null, $this->smtp));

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
            if (isset($this->smtp)) {
                Mail::mailer('smtp')->getSymfonyTransport()->stop();
            }
            $this->database->unprepared('DROP TRIGGER IF EXISTS '.self::TRIGGER);
            $this->database->statement('SET timestamp = DEFAULT');
            // Alert children first: the event references both the notification and its resolving attempt.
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

    private function department(string $code, int $order): int
    {
        return app(Departments::class)->createForOwner($this->session, ['code' => $code, 'name_ar' => 'قسم '.$code, 'name_en' => $code, 'display_order' => $order]);
    }

    private function key(): string
    {
        return 'finance-key-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    /** A real request by the employee with approved_change routes, changed and approved by the head; the notification. */
    private function approved(array $emails): object
    {
        foreach ($emails as $email) {
            app(FinanceRoutes::class)->add($this->staffSession, $this->key(), ['event_type' => 'approved_change', 'email' => $email]);
        }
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

    private function atClock(int $seconds): void
    {
        $this->database->statement('SET timestamp = '.sprintf('%.6F', $this->base + $seconds));
    }

    private function deliver(): array
    {
        return app(FinanceDelivery::class)->deliverDue(10);
    }

    private function alerts(): FinanceAlerts
    {
        return app(FinanceAlerts::class);
    }

    /** Runs the worker at $seconds with $refused refused at RCPT, $unknown never answered and everyone else accepted. */
    private function sendAt(int $seconds, array $refused = [], array $unknown = []): array
    {
        $this->smtp->replies['RCPT'] = fn (FinanceSmtpStream $smtp): string => in_array($smtp->recipient, $refused, true) ? "550 5.1.1 mailbox unavailable\r\n" : "250 OK\r\n";
        $this->smtp->replies['.'] = fn (FinanceSmtpStream $smtp): ?string => in_array($smtp->recipient, $unknown, true) ? null : "250 Ok: queued as FIN\r\n";
        $this->atClock($seconds);
        try {
            return $this->deliver();
        } finally {
            $this->smtp->replies = [];
        }
    }

    /** Spends every automatic attempt at 0, 2 and 12 minutes; leaves the clock at 722 seconds. */
    private function exhaust(array $refused, array $unknown = []): void
    {
        foreach ([0, 121, 722] as $seconds) {
            $this->sendAt($seconds, $refused, $unknown);
        }
    }

    private function event(int $notification): ?object
    {
        return $this->database->table('notification_events')->where('finance_notification_id', $notification)->first();
    }

    /** @return array<int, object> inbox rows of the notification's event by recipient */
    private function inbox(int $notification): array
    {
        return $this->database->table('user_notifications as u')->join('notification_events as e', 'e.id', '=', 'u.notification_event_id')
            ->where('e.finance_notification_id', $notification)->orderBy('u.recipient_user_id')
            ->get(['u.id', 'u.recipient_user_id', 'u.title_key', 'u.safe_summary', 'u.target_path', 'u.priority', 'u.read_at', 'u.created_at'])
            ->keyBy('recipient_user_id')->all();
    }

    /** Null means no attempt was stored; that absence proves an unknown recipient was not sent again. */
    private function attempt(int $notification, string $email, int $number): ?object
    {
        return $this->database->table('finance_delivery_attempts as a')->join('finance_recipients as r', 'r.id', '=', 'a.finance_recipient_id')
            ->where('r.finance_notification_id', $notification)->where('r.email_snapshot', $email)->where('a.attempt_number', $number)
            ->first(['a.id', 'a.trigger_kind', 'a.result', 'a.finished_at']);
    }

    private function publicId(object $notification): string
    {
        return $this->database->table('visa_requests')->where('id', $notification->visa_request_id)->value('public_id');
    }

    private function role(string $key): int
    {
        return (int) $this->database->table('roles')->where('key', $key)->value('id');
    }

    private function retryAsHead(int $notification): void
    {
        app(FinanceManualRetry::class)->head($this->staffSession, $this->key(), $notification);
    }

    public function test_the_third_automatic_failure_opens_one_event_for_the_active_original_heads_and_creator_only(): void
    {
        $other = $this->member('department_head', 'head-two@example.test', $this->staff['department']);
        $this->database->table('users')->where('id', $other['id'])->update(['preferred_locale' => 'en']);
        $travelHead = $this->member('department_head', 'travel-head@example.test', $this->department('TRAVEL', 2));
        $hr = $this->member('hr', 'hr@example.test', $this->department('HR', 3));
        $notification = $this->approved(['finance-a@example.test', 'finance-b@example.test']);

        // The other recipient's delivery does not wait for, or prevent, the alert of the refused one.
        $this->sendAt(0, ['finance-a@example.test']);
        $this->sendAt(121, ['finance-a@example.test']);
        $this->assertNull($this->event($notification->id), 'a spent budget is required');
        $this->sendAt(722, ['finance-a@example.test']);

        $event = $this->event($notification->id);
        $third = $this->attempt($notification->id, 'finance-a@example.test', 3);
        $this->assertSame(['automatic', 'failed'], [$third->trigger_kind, $third->result]);
        $this->assertSame(['finance_delivery_failed:'.$notification->id, 'finance_delivery_failed', 'visa', (int) $notification->department_id, 'open', $third->finished_at, null, null],
            [$event->event_key, $event->kind, $event->source_module, (int) $event->department_id, $event->state, $event->occurred_at, $event->resolved_at, $event->resolved_by_attempt_id]);

        $inbox = $this->inbox($notification->id);
        $expected = [$this->staff['id'], $this->employee['id'], $other['id']];
        sort($expected);
        $this->assertSame($expected, array_keys($inbox));
        $owner = (int) $this->database->table('users')->where('current_role_id', $this->role('owner'))->value('id');
        foreach ([$owner, $travelHead['id'], $hr['id']] as $outsider) {
            $this->assertArrayNotHasKey($outsider, $inbox);
        }
        $publicId = $this->publicId($notification);
        $finance = '/staff/finance/delivery/'.$notification->id;
        foreach ([$this->staff['id'] => [$finance, 'ar'], $other['id'] => [$finance, 'en'], $this->employee['id'] => ['/staff/visa/requests/'.$publicId, 'ar']] as $user => [$path, $locale]) {
            $row = $inbox[$user];
            $this->assertSame(['finance_alerts.delivery_failed', __('finance_alerts.delivery_failed_summary', ['request' => $publicId], $locale), $path, 'critical', null],
                [$row->title_key, $row->safe_summary, $row->target_path, $row->priority, $row->read_at]);
            $this->assertStringContainsString($publicId, $row->safe_summary);
            foreach (['@', 'finance-a', 'smtp', 'عميل'] as $private) {
                $this->assertStringNotContainsString($private, $row->safe_summary);
            }
        }

        // Later runs, a direct producer call and later role changes never add, move or rewrite anything.
        $this->database->table('users')->where('id', $travelHead['id'])->update(['current_department_id' => $this->staff['department']]);
        $this->atClock(86400);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame('exists', $this->alerts()->record($notification->id));
        $this->assertEquals($event, $this->event($notification->id));
        $this->assertEquals($inbox, $this->inbox($notification->id));
        $this->assertSame(1, $this->database->table('notification_events')->count());
    }

    public function test_unspent_budget_and_delivered_results_open_nothing(): void
    {
        $notification = $this->approved(['finance-a@example.test', 'finance-c@example.test']);
        $this->sendAt(0, ['finance-a@example.test']);
        $this->sendAt(121, ['finance-a@example.test']);
        $this->sendAt(722);
        $this->assertSame('delivered', $this->attempt($notification->id, 'finance-a@example.test', 3)->result);
        $this->atClock(86400);
        $this->deliver();
        $this->assertSame('not_failed', $this->alerts()->record($notification->id));
        $this->assertSame([0, 0], [$this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count()]);
    }

    /** @return array{notification: object, recipients: list<object>, attempts: list<object>, requests: list<object>} */
    private function delivery(int $notification): array
    {
        $recipients = $this->database->table('finance_recipients')->where('finance_notification_id', $notification)->orderBy('id');

        return [
            'notification' => $this->database->table('finance_notifications')->where('id', $notification)->first(),
            'recipients' => (clone $recipients)->get()->all(),
            'attempts' => $this->database->table('finance_delivery_attempts')->whereIn('finance_recipient_id', (clone $recipients)->select('id'))->orderBy('id')->get()->all(),
            'requests' => $this->database->table('finance_manual_retries')->whereIn('finance_recipient_id', (clone $recipients)->select('id'))->orderBy('id')->get()->all(),
        ];
    }

    public function test_d263_a_closed_automatic_unknown_opens_one_honest_alert_and_is_never_resent(): void
    {
        $other = $this->member('department_head', 'head-two@example.test', $this->staff['department']);
        $this->database->table('users')->where('id', $other['id'])->update(['preferred_locale' => 'en']);
        $notification = $this->approved(['finance-a@example.test', 'finance-b@example.test', 'finance-c@example.test']);
        // a is refused and still has budget, b's result is unknown, c is accepted: only b opens the alert, at once.
        $this->sendAt(0, ['finance-a@example.test'], ['finance-b@example.test']);
        $unknown = $this->attempt($notification->id, 'finance-b@example.test', 1);
        $this->assertSame(['automatic', 'unknown'], [$unknown->trigger_kind, $unknown->result]);
        $event = $this->event($notification->id);
        $this->assertSame(['finance_delivery_failed:'.$notification->id, 'finance_delivery_failed', 'visa', 'open', $unknown->finished_at, null],
            [$event->event_key, $event->kind, $event->source_module, $event->state, $event->occurred_at, $event->resolved_by_attempt_id]);
        $publicId = $this->publicId($notification);
        $inbox = $this->inbox($notification->id);
        $expected = [$this->staff['id'], $this->employee['id'], $other['id']];
        sort($expected);
        $this->assertSame($expected, array_keys($inbox));
        foreach ([$this->staff['id'] => 'ar', $other['id'] => 'en', $this->employee['id'] => 'ar'] as $user => $locale) {
            $row = $inbox[$user];
            $this->assertSame(['finance_alerts.delivery_unknown', __('finance_alerts.delivery_unknown_summary', ['request' => $publicId], $locale), 'critical'],
                [$row->title_key, $row->safe_summary, $row->priority]);
            foreach (['@', 'finance-b', 'smtp', 'lease'] as $private) {
                $this->assertStringNotContainsString($private, $row->safe_summary);
            }
        }
        $this->assertStringContainsString('not a confirmed failure', $inbox[$other['id']]->safe_summary);

        // The refused recipient later exhausts its budget: still one event, its reason and rows unchanged (deduplicated).
        $this->sendAt(121, ['finance-a@example.test']);
        $this->sendAt(722, ['finance-a@example.test']);
        $this->assertSame('failed', $this->attempt($notification->id, 'finance-a@example.test', 3)->result);
        $this->assertEquals([$event, $inbox], [$this->event($notification->id), $this->inbox($notification->id)]);

        // Recording again, later runs and a manual queue never resend b or write any delivery row.
        $before = $this->delivery($notification->id);
        $this->assertSame('exists', $this->alerts()->record($notification->id));
        $this->atClock(86400);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertEquals($before, $this->delivery($notification->id));
        // The day-long jump expires the original session. Exercise retry policy as a freshly authenticated head.
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->retryAsHead($notification->id);
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $this->sendAt(86400));
        $this->assertNull($this->attempt($notification->id, 'finance-b@example.test', 2), 'an unknown recipient is never sent again');
        $this->assertSame('unknown', $this->database->table('finance_recipients')->where('finance_notification_id', $notification->id)->where('email_snapshot', 'finance-b@example.test')->value('delivery_status'));
        $this->assertSame('unknown', $this->database->table('finance_notifications')->where('id', $notification->id)->value('status'));
        $this->assertSame('open', $this->event($notification->id)->state, 'no fake resolution while b is unknown');
        $this->assertSame([1, 3], [$this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count()]);
    }

    public function test_finance_attention_home_count_is_only_the_signed_in_recipients_own_open_events(): void
    {
        $bystander = $this->member('employee', 'bystander@example.test', $this->staff['department']);
        $center = app(NotificationCenter::class);
        $this->assertSame(0, $center->pendingFinanceAttention($this->staffSession));
        $notification = $this->approved(['finance-a@example.test']);
        $this->sendAt(0, [], ['finance-a@example.test']);

        $this->assertSame(1, $center->pendingFinanceAttention($this->staffSession));
        $this->assertSame(1, $center->pendingFinanceAttention($this->employee['session']));
        $this->assertSame(0, $center->pendingFinanceAttention($bystander['session']));
        $this->assertSame('open', $this->event($notification->id)->state);
        $this->assertSame(0, $this->database->table('user_notifications')->whereNotNull('read_at')->count());
    }

    public function test_d263_a_lease_recovered_unknown_opens_the_alert(): void
    {
        $notification = $this->approved(['finance-a@example.test']);
        // The server accepts, but only after the attempt's lease ran out by the database clock: the worker records unknown.
        $this->smtp->replies['RCPT'] = fn (): string => "250 OK\r\n";
        $this->smtp->replies['.'] = function (): string {
            $this->atClock(400);

            return "250 Ok: queued as FIN\r\n";
        };
        $this->atClock(0);
        try {
            $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 1], $this->deliver());
        } finally {
            $this->smtp->replies = [];
        }
        $attempt = $this->database->table('finance_delivery_attempts as a')->join('finance_recipients as r', 'r.id', '=', 'a.finance_recipient_id')
            ->where('r.finance_notification_id', $notification->id)->sole(['a.result', 'a.safe_error_code', 'a.finished_at']);
        $this->assertSame(['unknown', 'lease_expired'], [$attempt->result, $attempt->safe_error_code]);
        $this->assertSame([$attempt->finished_at, 'finance_alerts.delivery_unknown'],
            [$this->event($notification->id)->occurred_at, $this->database->table('user_notifications')->value('title_key')]);
    }

    public function test_d263_a_manual_unknown_is_recorded_late_after_an_alert_fault_without_being_called_a_failure(): void
    {
        $notification = $this->approved(['finance-a@example.test']);
        $this->sendAt(0, ['finance-a@example.test']);
        $this->sendAt(121, ['finance-a@example.test']);
        $this->database->unprepared('CREATE TRIGGER '.self::TRIGGER.' BEFORE INSERT ON user_notifications FOR EACH ROW BEGIN IF NEW.recipient_user_id = '
            .$this->employee['id']." THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test inbox failure'; END IF; END");
        try {
            $this->sendAt(722, ['finance-a@example.test']);
            $this->fail('An alert persistence failure is reported, not hidden.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('test inbox failure', $error->getMessage());
        }
        $this->assertSame([0, 0], [$this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count()]);

        // The head's manual resend is unknown; the alert still fails inside its own transaction and leaves nothing behind.
        $this->retryAsHead($notification->id);
        try {
            $this->sendAt(722, [], ['finance-a@example.test']);
            $this->fail('An alert persistence failure is reported, not hidden.');
        } catch (QueryException) {
        }
        $manual = $this->attempt($notification->id, 'finance-a@example.test', 4);
        $this->assertSame(['manual', 'unknown'], [$manual->trigger_kind, $manual->result]);
        $this->assertSame([0, 0], [$this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count()]);

        // The next run records it once, as unknown, from the earliest durable outcome; no attempt or request is added.
        $this->database->unprepared('DROP TRIGGER '.self::TRIGGER);
        $before = $this->delivery($notification->id);
        $this->atClock(900);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertEquals($before, $this->delivery($notification->id));
        $this->assertSame($this->attempt($notification->id, 'finance-a@example.test', 3)->finished_at, $this->event($notification->id)->occurred_at);
        $this->assertSame(['finance_alerts.delivery_unknown'], $this->database->table('user_notifications')->distinct()->pluck('title_key')->all());
        $this->assertCount(2, $this->inbox($notification->id));
        try {
            $this->retryAsHead($notification->id);
            $this->fail('An unknown manual result can never be resent.');
        } catch (ValidationException) {
        }
        $this->assertEquals($before, $this->delivery($notification->id));
    }

    public static function creators(): array
    {
        return ['transferred' => ['transferred', true], 'suspended' => ['suspended', false], 'terminated' => ['terminated', false], 'owner role' => ['owner', false]];
    }

    #[DataProvider('creators')]
    public function test_the_creator_keeps_the_alert_after_transfer_but_never_when_inactive_or_the_owner(string $case, bool $receives): void
    {
        $notification = $this->approved(['finance-a@example.test']);
        $this->sendAt(0, ['finance-a@example.test']);
        $travel = $this->department('TRAVEL', 2);
        $this->database->table('users')->where('id', $this->employee['id'])->update(match ($case) {
            'transferred' => ['current_department_id' => $travel],
            'suspended' => ['status' => 'suspended'],
            'terminated' => ['status' => 'terminated', 'password_hash' => null, 'recovery_email' => null, 'recovery_email_verified_at' => null],
            'owner' => ['current_role_id' => $this->role('owner')],
        });
        $this->sendAt(121, ['finance-a@example.test']);
        $this->sendAt(722, ['finance-a@example.test']);

        $inbox = $this->inbox($notification->id);
        $this->assertSame($receives ? [$this->staff['id'], $this->employee['id']] : [$this->staff['id']], array_keys($inbox));
        if ($receives) {
            $this->assertSame('/staff/visa/requests/'.$this->publicId($notification), $inbox[$this->employee['id']]->target_path, 'the moved creator only gets a pointer to the own request');
        }
        $this->assertSame((int) $notification->department_id, (int) $this->event($notification->id)->department_id, 'the original department stays authoritative');
    }

    public function test_a_creator_heading_the_original_department_gets_one_row(): void
    {
        $notification = $this->approved(['finance-a@example.test']);
        $this->sendAt(0, ['finance-a@example.test']);
        $this->database->table('users')->where('id', $this->employee['id'])->update(['current_role_id' => $this->role('department_head')]);
        $this->sendAt(121, ['finance-a@example.test']);
        $this->sendAt(722, ['finance-a@example.test']);
        $inbox = $this->inbox($notification->id);
        $this->assertSame([$this->staff['id'], $this->employee['id']], array_keys($inbox));
        $this->assertSame('/staff/finance/delivery/'.$notification->id, $inbox[$this->employee['id']]->target_path);
    }

    /** The Owner keeps the existing financial tracking view; a missing head never erases the event. */
    public function test_no_eligible_recipient_still_records_the_event(): void
    {
        $notification = $this->approved(['finance-a@example.test']);
        $this->sendAt(0, ['finance-a@example.test']);
        $this->sendAt(121, ['finance-a@example.test']);
        $this->database->table('users')->whereIn('id', [$this->staff['id'], $this->employee['id']])->update(['status' => 'suspended']);
        $this->sendAt(722, ['finance-a@example.test']);
        $this->assertSame('open', $this->event($notification->id)->state);
        $this->assertSame([], $this->inbox($notification->id));
    }

    public function test_reading_and_manual_queueing_keep_the_event_open_and_a_successful_manual_retry_resolves_it_once(): void
    {
        $notification = $this->approved(['finance-a@example.test', 'finance-b@example.test']);
        $this->exhaust(['finance-a@example.test']);
        $event = $this->event($notification->id);
        $read = $this->database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $this->database->table('user_notifications')->where('recipient_user_id', $this->staff['id'])->update(['read_at' => $read]);
        $inbox = $this->inbox($notification->id);

        $this->retryAsHead($notification->id);
        $this->assertSame('queued', $this->database->table('finance_recipients')->where('email_snapshot', 'finance-a@example.test')->value('delivery_status'));
        $this->assertSame('not_delivered', $this->alerts()->resolve($notification->id, (int) $this->attempt($notification->id, 'finance-b@example.test', 1)->id));
        $this->assertSame('exists', $this->alerts()->record($notification->id));
        $this->assertEquals([$event, $inbox], [$this->event($notification->id), $this->inbox($notification->id)]);

        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $this->sendAt(722));
        $manual = $this->attempt($notification->id, 'finance-a@example.test', 4);
        $this->assertSame(['manual', 'delivered'], [$manual->trigger_kind, $manual->result]);
        $resolved = $this->event($notification->id);
        $this->assertSame(['resolved', $manual->finished_at, (int) $manual->id, $event->occurred_at, $event->id],
            [$resolved->state, $resolved->resolved_at, (int) $resolved->resolved_by_attempt_id, $resolved->occurred_at, $resolved->id]);
        $this->assertEquals($inbox, $this->inbox($notification->id), 'inbox ids, contents and the read state are preserved; no success notice');
        $this->assertSame($read, $this->inbox($notification->id)[$this->staff['id']]->read_at);

        $this->atClock(86400);
        $this->deliver();
        $this->assertSame('already_resolved', $this->alerts()->resolve($notification->id, (int) $manual->id));
        $this->assertSame('exists', $this->alerts()->record($notification->id));
        $this->assertEquals($resolved, $this->event($notification->id));
        $this->assertSame([1, 2], [$this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count()]);
    }

    public function test_an_unknown_recipient_keeps_the_event_open_after_the_failed_one_is_delivered(): void
    {
        $notification = $this->approved(['finance-a@example.test', 'finance-b@example.test']);
        $this->exhaust(['finance-a@example.test'], ['finance-b@example.test']);
        $this->assertSame('open', $this->event($notification->id)->state, 'one exhausted recipient is enough');
        $this->retryAsHead($notification->id);
        $this->sendAt(722);
        $manual = $this->attempt($notification->id, 'finance-a@example.test', 4);
        $this->assertSame('delivered', $manual->result);
        $this->assertSame('not_delivered', $this->alerts()->resolve($notification->id, (int) $manual->id));
        $this->assertSame('open', $this->event($notification->id)->state);
    }

    public function test_resolution_refuses_any_attempt_but_the_last_delivered_one_of_the_notification(): void
    {
        $notification = $this->approved(['finance-a@example.test', 'finance-b@example.test']);
        $this->exhaust(['finance-a@example.test']);
        $this->retryAsHead($notification->id);
        $this->sendAt(722);
        $manual = (int) $this->attempt($notification->id, 'finance-a@example.test', 4)->id;
        $this->assertSame($manual, (int) $this->event($notification->id)->resolved_by_attempt_id);

        $other = $this->approved(['finance-c@example.test']);
        $this->sendAt(722);
        // Reopened by fixture only to exercise the service's own checks.
        $this->database->table('notification_events')->update(['state' => 'open', 'resolved_at' => null, 'resolved_by_attempt_id' => null]);
        foreach ([$this->attempt($notification->id, 'finance-a@example.test', 3)->id, $this->attempt($notification->id, 'finance-b@example.test', 1)->id,
            $this->attempt($other->id, 'finance-c@example.test', 1)->id, $manual + 1000] as $wrong) {
            $this->assertSame('attempt_mismatch', $this->alerts()->resolve($notification->id, (int) $wrong));
        }
        $this->assertSame('open', $this->event($notification->id)->state);
        $this->assertSame('no_event', $this->alerts()->resolve($other->id, (int) $this->attempt($other->id, 'finance-c@example.test', 1)->id));
        $this->assertSame('resolved', $this->alerts()->resolve($notification->id, $manual));
    }

    public function test_a_superseded_notification_never_opens_or_resolves_an_event(): void
    {
        $notification = $this->approved(['finance-a@example.test']);
        $replacement = fn (object $old): int => $this->database->table('finance_notifications')->insertGetId([
            'visa_request_id' => $old->visa_request_id, 'record_version' => $old->record_version, 'department_id' => $old->department_id,
            'creator_user_id' => $old->creator_user_id, 'event_type' => 'administrative_correction', 'event_key' => 'correction-fixture:'.$old->id,
            'payload_snapshot' => $old->payload_snapshot, 'status' => 'queued', 'created_at' => $old->created_at, 'next_attempt_at' => $old->created_at,
        ]);
        $supersede = fn (object $old) => $this->database->table('finance_notifications')->where('id', $old->id)
            ->update(['status' => 'superseded_by_correction', 'superseded_by_id' => $replacement($old), 'next_attempt_at' => null]);
        $this->sendAt(0, ['finance-a@example.test']);
        $this->sendAt(121, ['finance-a@example.test']);
        // Superseded during the third handshake: the worker closes the attempt as failed but must not alert for the old event.
        Mail::mailer('smtp')->getSymfonyTransport()->stop();
        $this->smtp->onHandshake = fn () => $supersede($notification);
        $this->sendAt(722, ['finance-a@example.test']);
        $this->smtp->onHandshake = null;
        $this->assertSame(['automatic', 'failed'], [$this->attempt($notification->id, 'finance-a@example.test', 3)->trigger_kind, $this->attempt($notification->id, 'finance-a@example.test', 3)->result]);
        $this->assertSame('superseded', $this->alerts()->record($notification->id));
        $this->assertNull($this->event($notification->id));

        // An event opened before the supersession is never resolved through the old notification.
        $second = $this->approved(['finance-d@example.test']);
        $this->exhaust(['finance-d@example.test']);
        $this->assertSame('open', $this->event($second->id)->state);
        $supersede($second);
        $this->assertSame('superseded', $this->alerts()->resolve($second->id, (int) $this->attempt($second->id, 'finance-d@example.test', 3)->id));
        $this->assertSame('open', $this->event($second->id)->state);
        // The inbox archives the superseded intent without rewriting its event or inventing a delivered attempt.
        $center = app(NotificationCenter::class);
        $this->assertSame(0, $center->pendingFinanceAttention($this->staffSession));
        $this->assertSame('open', $this->event($second->id)->state);
    }

    public function test_an_inbox_failure_rolls_back_the_whole_event_and_the_next_run_records_it(): void
    {
        $notification = $this->approved(['finance-a@example.test']);
        $this->sendAt(0, ['finance-a@example.test']);
        $this->sendAt(121, ['finance-a@example.test']);
        $this->database->unprepared('CREATE TRIGGER '.self::TRIGGER.' BEFORE INSERT ON user_notifications FOR EACH ROW BEGIN IF NEW.recipient_user_id = '
            .$this->employee['id']." THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test inbox failure'; END IF; END");
        try {
            $this->sendAt(722, ['finance-a@example.test']);
            $this->fail('An alert persistence failure is reported, not hidden.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('test inbox failure', $error->getMessage());
        }
        // The delivery outcome committed before; the alert left nothing behind.
        $this->assertSame('failed', $this->attempt($notification->id, 'finance-a@example.test', 3)->result);
        $this->assertSame('failed_attention', $this->database->table('finance_notifications')->where('id', $notification->id)->value('status'));
        $this->assertSame([0, 0], [$this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count()]);

        $this->database->unprepared('DROP TRIGGER '.self::TRIGGER);
        $this->atClock(800);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame($this->attempt($notification->id, 'finance-a@example.test', 3)->finished_at, $this->event($notification->id)->occurred_at);
        $this->assertCount(2, $this->inbox($notification->id));
    }

    public function test_the_service_refuses_a_caller_transaction_and_an_event_of_another_department(): void
    {
        $notification = $this->approved(['finance-a@example.test']);
        $this->database->beginTransaction();
        try {
            $this->alerts()->record($notification->id);
            $this->fail('The alert service opens its own transaction.');
        } catch (RuntimeException $error) {
            $this->assertSame('finance_alert_invalid_context', $error->getMessage());
        } finally {
            $this->database->rollBack();
        }

        $this->exhaust(['finance-a@example.test']);
        $this->database->table('user_notifications')->delete();
        $this->database->table('notification_events')->delete();
        $this->database->table('notification_events')->insert([
            'event_key' => 'foreign-fixture:'.$notification->id, 'kind' => 'finance_delivery_failed', 'source_module' => 'visa',
            'department_id' => $this->department('TRAVEL', 2), 'finance_notification_id' => $notification->id, 'state' => 'open', 'occurred_at' => $notification->created_at,
        ]);
        foreach ([fn () => $this->alerts()->record($notification->id), fn () => $this->alerts()->resolve($notification->id, (int) $this->attempt($notification->id, 'finance-a@example.test', 3)->id)] as $call) {
            try {
                $call();
                $this->fail('A mismatched event is never trusted.');
            } catch (RuntimeException $error) {
                $this->assertSame('finance_alert_inconsistent', $error->getMessage());
            }
        }
        $this->assertSame(0, $this->database->table('user_notifications')->count());
    }

    public function test_two_producer_processes_blocked_on_the_same_notification_record_exactly_once(): void
    {
        $notification = $this->approved(['finance-a@example.test']);
        $this->exhaust(['finance-a@example.test']);
        // Remove what the worker recorded so that both processes race for the same first recording.
        $this->database->table('user_notifications')->delete();
        $this->database->table('notification_events')->delete();
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'), 'unix_socket' => '',
            ]));
            echo $app->make(App\Finance\FinanceAlerts::class)->record((int) getenv('FINANCE_TEST_NOTIFICATION'));
            PHP;
        $processes = [];
        $this->database->beginTransaction();
        $this->database->table('finance_notifications')->where('id', $notification->id)->lockForUpdate()->first();
        try {
            for ($index = 0; $index < 2; $index++) {
                $process = new Process([PHP_BINARY, '-r', $script], base_path(), ['APP_KEY' => config('app.key'), 'FINANCE_TEST_NOTIFICATION' => (string) $notification->id], null, 20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both producers must reach the same notification lock.');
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
                $results[] = $process->getOutput();
            }
            sort($results);
            $this->assertSame(['exists', 'recorded'], $results);
            $this->assertSame([1, 2], [$this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count()]);
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }
}
