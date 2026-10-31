<?php

namespace Tests\Feature;

use App\Finance\FinanceDelivery;
use App\Finance\FinanceManualRetry;
use App\Finance\FinanceMessage;
use App\Finance\FinanceRoutes;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Visa\VisaChangeRequests;
use App\Visa\VisaChangeReviews;
use App\Visa\VisaEntryCorrection;
use App\Visa\VisaInitialApproval;
use App\Visa\VisaPendingUploads;
use App\Visa\VisaRequestCreation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Process\Process;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

require_once __DIR__.'/FinanceDeliveryTest.php';

/**
 * D-255 initial approval over real MariaDB: requests come from the real create service, readiness is the only fixture
 * standing in for the scanner, the finance notice goes through the real worker, retry and alerts, and only the SMTP server
 * is replaced by the scripted stream under the installed Symfony transport.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaInitialApprovalTest extends StaffSetupTestCase
{
    private const CHILDREN = [
        'finance_manual_retries', 'finance_delivery_attempts', 'finance_recipients', 'finance_notification_attachments', 'finance_notifications',
        'finance_routes', 'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_proposals',
        'visa_change_requests', 'visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
    ];

    private const CATALOG = ['visa_services', 'visa_types', 'visa_suppliers', 'visa_countries'];

    private const TRIGGER = 'crm_test_initial_approval_audit_failure';

    private string $files;

    private array $catalog = [];

    private array $employee;

    private int $keys = 0;

    private FinanceSmtpStream $smtp;

    private float $clock;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([...self::CHILDREN, ...self::CATALOG, 'notification_events', 'user_notifications'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-initial-approval-'.bin2hex(random_bytes(8));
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
        $this->employee = $this->member('employee', 'employee@example.test');
        $times = ['created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')];
        $item = fn (string $ar, ?string $en, array $extra = []) => ['name_ar' => $ar, 'name_en' => $en, 'normalized_name' => $ar, 'status' => 'active', 'display_order' => 1] + $extra + $times;
        $this->catalog['country'] = $this->database->table('visa_countries')->insertGetId($item('الأردن', 'Jordan'));
        $this->catalog['type'] = $this->database->table('visa_types')->insertGetId($item('سياحية', 'Tourist', ['country_id' => $this->catalog['country']]));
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

    private function member(string $role, string $email): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'موظف الفيزا', 'display_name_en' => 'Visa Clerk', 'recovery_email' => $email,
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
        return 'initial-key-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    /** @param  list<string>  $emails  recipients of $event opened through the real settings service */
    private function routes(array $emails, string $event = 'request'): void
    {
        foreach ($emails as $email) {
            app(FinanceRoutes::class)->add($this->staffSession, $this->key(), ['event_type' => $event, 'email' => $email]);
        }
    }

    /** A real new request with two files; ready stands in for preparation and the scanner. */
    private function request(bool $ready = true): string
    {
        $uploads = [];
        foreach (['passport.png' => 'png', 'form.pdf' => 'pdf'] as $name => $type) {
            $path = $this->files.'/in/'.bin2hex(random_bytes(8));
            file_put_contents($path, VisaPendingUploadsTest::bytes($type));
            $uploads[] = new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
        }
        $publicId = app(VisaRequestCreation::class)->create($this->employee['session'], $this->key(), VisaRequestInputTest::valid([
            'country_id' => (string) $this->catalog['country'], 'visa_type_id' => (string) $this->catalog['type'], 'customer_name' => 'عميل <b>جديد</b>', 'custom_supplier_name' => 'مورد خارجي',
            'passports' => ['n1234567', 'P 765 4321'],
        ]), $uploads)['public_id'];
        if ($ready) {
            $id = $this->requestId($publicId);
            $this->database->table('visa_requests')->where('id', $id)->update(['preparation_status' => 'ready']);
            $this->database->table('visa_attachments')->where('visa_request_id', $id)
                ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        }

        return $publicId;
    }

    private function requestId(string $publicId): int
    {
        return (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
    }

    private function approve(string $publicId, string $key, mixed $version = 1, ?Store $session = null): array
    {
        return app(VisaInitialApproval::class)->approve($session ?? $this->staffSession, $publicId, $key, ['expected_version' => $version]);
    }

    private function version(string $publicId, int $number): array
    {
        return (array) $this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($publicId))->where('version_number', $number)->first();
    }

    /** Every row the approval may write. */
    private function rows(): array
    {
        $rows = [];
        foreach (['visa_requests', 'visa_request_versions', 'visa_travelers', 'visa_active_review_guards', 'visa_state_transitions', 'command_attempts',
            'finance_notifications', 'finance_recipients', 'finance_notification_attachments'] as $table) {
            $rows[$table] = $this->database->table($table)->orderBy($table === 'visa_active_review_guards' ? 'visa_request_id' : 'id')->get()
                ->map(fn (object $row): array => (array) $row)->all();
        }
        $rows['audit'] = $this->database->table('audit_events')->where('event_type', 'like', 'visa%')->count();

        return $rows;
    }

    /** $action is refused with $exception (and $field for validation) and writes nothing. */
    private function refused(callable $action, ?string $exception, ?string $field = null): void
    {
        $before = $this->rows();
        try {
            $action();
            $this->fail('The approval must be refused.');
        } catch (AuthorizationException|ValidationException $error) {
            if ($exception !== null) {
                $this->assertInstanceOf($exception, $error);
            }
            if ($field !== null) {
                $this->assertArrayHasKey($field, $error->errors());
            }
        }
        $this->assertSame($before, $this->rows());
    }

    private function deliver(int $seconds): array
    {
        $this->database->statement('SET timestamp = '.sprintf('%.6F', $this->clock + $seconds));

        return app(FinanceDelivery::class)->deliverDue(10);
    }

    public function test_head_approval_locks_the_exact_version_and_queues_one_request_notice_once(): void
    {
        $this->routes(['finance-b@example.test', 'finance-a@example.test']);
        $this->routes(['change-only@example.test'], 'approved_change');
        $publicId = $this->request();
        $requestBefore = (array) $this->database->table('visa_requests')->where('public_id', $publicId)->first();
        $versionBefore = $this->version($publicId, 1);
        $travelers = $this->database->table('visa_travelers')->orderBy('id')->get()->all();
        $transitions = $this->database->table('visa_state_transitions')->count();
        $key = $this->key();

        $result = $this->approve($publicId, $key);
        $notification = $this->database->table('finance_notifications')->first();
        $this->assertSame(['public_id' => $publicId, 'version' => 1, 'finance_notification_id' => (int) $notification->id, 'replayed' => false], $result);
        $now = $notification->created_at;

        // Only approval and lock metadata change; the record, travelers, files, source and status stay exactly as stored.
        $this->assertEquals($requestBefore, (array) $this->database->table('visa_requests')->where('public_id', $publicId)->first());
        $this->assertEquals($travelers, $this->database->table('visa_travelers')->orderBy('id')->get()->all());
        $this->assertSame($transitions, $this->database->table('visa_state_transitions')->count(), 'submitted stays submitted');
        $this->assertEquals(array_replace($versionBefore, ['approved_by_user_id' => $this->staff['id'], 'approved_at' => $now, 'locked_at' => $now]),
            $this->version($publicId, 1));
        $this->assertSame([$this->requestId($publicId), 1, 'request', 'visa_request:'.$this->requestId($publicId).':v1:request', 'queued', $now, null, null],
            [(int) $notification->visa_request_id, (int) $notification->record_version, $notification->event_type, $notification->event_key,
                $notification->status, $notification->next_attempt_at, $notification->previous_notification_id, $notification->superseded_by_id]);
        $this->assertSame(['finance-a@example.test' => 'queued', 'finance-b@example.test' => 'queued'],
            $this->database->table('finance_recipients')->orderBy('email_snapshot')->pluck('delivery_status', 'email_snapshot')->all());
        $this->assertSame(json_decode($versionBefore['attachment_ids_snapshot'], true),
            $this->database->table('finance_notification_attachments')->orderBy('id')->pluck('visa_attachment_id')->map(fn ($id): int => (int) $id)->all());

        $payload = json_decode($notification->payload_snapshot, true);
        $record = $payload['record'];
        $this->assertMatchesRegularExpression('/\A-?[0-9]+\.[0-9]{3}\z/', $record['profit_amount']);
        unset($record['profit_amount']);
        $this->assertSame(json_decode($versionBefore['approved_snapshot'], true) + ['passports' => json_decode($versionBefore['traveler_passports_snapshot'], true)], $record);
        $this->assertSame(['request', 1, $this->staff['id'], $now, 'ar', false], [$payload['event_type'], $payload['record_version'], $payload['approved_by_user_id'],
            $payload['approved_at'], $payload['locale'], array_key_exists('changes', $payload)]);
        $audit = $this->database->table('audit_events')->where('event_type', 'visa_request.initially_approved')->get();
        $this->assertCount(1, $audit);
        $this->assertSame(['public_id' => $publicId, 'version' => 1, 'locked' => true, 'finance_notification_id' => (int) $notification->id],
            json_decode($audit[0]->after_json, true));
        $this->assertSame(['completed', 'finance_notification', (int) $notification->id], array_values(array_map(fn ($v) => is_numeric($v) ? (int) $v : $v,
            (array) $this->database->table('command_attempts')->where('command_type', 'visa_request.initial_approval')->first(['state', 'result_kind', 'result_id']))));

        // Same key and payload replays the original result after the lock; anything else is refused without writes.
        $this->assertSame(array_replace($result, ['replayed' => true]), $this->approve($publicId, $key));
        $this->refused(fn () => $this->approve($publicId, $key, 2), ValidationException::class, 'idempotency_key');
        $this->refused(fn () => $this->approve($publicId, $this->key()), ValidationException::class, 'review');
        $this->refused(fn () => app(VisaEntryCorrection::class)->returnForCorrection($this->staffSession, $publicId, $this->key(),
            ['expected_version' => 1, 'reason' => 'سبب', 'fields' => ['phone' => null]]), ValidationException::class, 'review');

        // The frozen payload renders as a new request in both languages, a later attempt as a resend of the same event.
        $message = app(FinanceMessage::class);
        $first = $message->render($payload, 1);
        $this->assertSame(trans('finance_mail.modules.visa.tag', [], 'ar').' '.trans('finance_mail.request.subject', ['id' => $publicId], 'ar'), $first['subject']);
        $this->assertStringContainsString(e(trans('finance_mail.request.intro', [], 'ar')), $first['html']);
        $this->assertStringNotContainsString(e(trans('finance_mail.changes_title', [], 'ar')), $first['html']);
        $this->assertStringContainsString('عميل &lt;b&gt;جديد&lt;/b&gt;', $first['html']);
        $english = $message->render(['locale' => 'en'] + $payload, 2);
        $this->assertSame(trans('finance_mail.resend_prefix', [], 'en').' '.trans('finance_mail.modules.visa.tag', [], 'en').' '.trans('finance_mail.request.subject', ['id' => $publicId], 'en'), $english['subject']);
        $this->assertStringContainsString(trans('finance_mail.request.version', ['version' => 1], 'en'), $english['text']);
        foreach ([['changes' => []] + $payload, ['event_type' => 'void'] + $payload, ['record' => null] + $payload] as $malformed) {
            try {
                $message->render($malformed, 1);
                $this->fail('A malformed or unsupported payload never renders.');
            } catch (RuntimeException $error) {
                $this->assertSame('finance_payload_unsupported', $error->getMessage());
            }
        }
    }

    public function test_approval_after_an_accepted_entry_correction_freezes_the_accepted_version_and_open_reviews_block(): void
    {
        $this->routes(['finance-a@example.test']);
        $publicId = $this->request();
        $entry = app(VisaEntryCorrection::class);
        $entry->returnForCorrection($this->staffSession, $publicId, $this->key(), ['expected_version' => 1, 'reason' => 'سبب', 'fields' => ['customer_name' => null]]);
        $this->refused(fn () => $this->approve($publicId, $this->key()), ValidationException::class, 'review');
        $entry->resubmit($this->employee['session'], $publicId, $this->key(), ['expected_round' => 1, 'expected_version' => 1, 'values' => ['customer_name' => 'اسم صحيح']]);
        $entry->claim($this->staffSession, $publicId, $this->key(), ['expected_round' => 1, 'expected_version' => 1]);
        $entry->accept($this->staffSession, $publicId, $this->key(), ['expected_round' => 1, 'expected_version' => 1]);
        $first = $this->version($publicId, 1);
        $this->refused(fn () => $this->approve($publicId, $this->key(), 1), ValidationException::class, 'expected_version');

        $this->assertSame(2, $this->approve($publicId, $this->key(), '2')['version']);
        $this->assertSame($first, $this->version($publicId, 1), 'the earlier version is untouched');
        $payload = json_decode($this->database->table('finance_notifications')->value('payload_snapshot'), true);
        $this->assertSame([2, 'اسم صحيح'], [$payload['record_version'], $payload['record']['customer_name']]);
        $this->assertNotNull($this->version($publicId, 2)['locked_at']);

        // D-255 contract (V-BASIC2): a change request can no longer be opened before the initial approval, so it can neither
        // block nor bypass it; the request stays approvable.
        $changing = $this->request();
        $this->refused(fn () => app(VisaChangeRequests::class)->propose($this->employee['session'], $changing, $this->key(),
            ['expected_version' => 1, 'values' => ['status' => 'issued']]), ValidationException::class, 'review');
        $this->assertSame(1, $this->approve($changing, $this->key())['version']);
    }

    public function test_the_initial_lock_opens_one_operational_change_whose_approval_links_the_request_notice_and_then_locks(): void
    {
        $this->routes(['finance-a@example.test']);
        $this->routes(['change@example.test'], 'approved_change');
        $reviews = app(VisaChangeReviews::class);
        $changes = app(VisaChangeRequests::class);
        // Any other lock stays closed: a version locked without the initial approval's request notice.
        $closed = $this->request();
        $this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($closed))->update(['locked_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->assertTrue($reviews->forEmployee($this->employee['session'], $closed)->locked);
        $this->refused(fn () => $changes->propose($this->employee['session'], $closed, $this->key(), ['expected_version' => 1, 'values' => ['status' => 'issued']]),
            ValidationException::class, 'review');

        $publicId = $this->request();
        $key = $this->key();
        $initial = $this->approve($publicId, $key);
        $first = $this->version($publicId, 1);
        $notice = $this->database->table('finance_notifications')->where('id', $initial['finance_notification_id'])->first();
        $this->assertFalse($reviews->forEmployee($this->employee['session'], $publicId)->locked, 'the change form is offered after the initial lock');

        $changes->propose($this->employee['session'], $publicId, $this->key(), ['expected_version' => 1, 'values' => ['status' => 'issued']]);
        $changes->claim($this->staffSession, $publicId, $this->key(), ['expected_proposal' => 1, 'expected_version' => 1]);
        $changes->accept($this->staffSession, $publicId, $this->key(), ['expected_proposal' => 1, 'expected_version' => 1]);

        $this->assertSame($first, $this->version($publicId, 1), 'the initially approved version is immutable');
        $this->assertEquals($notice, $this->database->table('finance_notifications')->where('id', $initial['finance_notification_id'])->first());
        $second = $this->version($publicId, 2);
        $this->assertSame(['change_proposal', true], [$second['source_kind'], $second['locked_at'] !== null]);
        $change = $this->database->table('finance_notifications')->where('event_type', 'approved_change')->first();
        $this->assertSame([2, $initial['finance_notification_id']], [(int) $change->record_version, (int) $change->previous_notification_id]);
        $this->assertSame(['issued', 2], array_values(array_map(fn ($v) => is_numeric($v) ? (int) $v : $v,
            (array) $this->database->table('visa_requests')->where('public_id', $publicId)->first(['status', 'current_version']))));

        // The original approval still replays as itself after the version advanced; the change-approved lock is terminal (D-152).
        $this->assertSame(array_replace($initial, ['replayed' => true]), $this->approve($publicId, $key));
        $this->assertTrue($reviews->forEmployee($this->employee['session'], $publicId)->locked);
        $this->refused(fn () => $changes->propose($this->employee['session'], $publicId, $this->key(), ['expected_version' => 2, 'values' => ['status' => 'cancelled']]),
            ValidationException::class, 'review');
    }

    public function test_unready_invalid_unrouted_and_out_of_scope_approvals_write_nothing(): void
    {
        $this->routes(['change-only@example.test'], 'approved_change');
        $ready = $this->request();
        // No route for new requests: refused as a whole, nothing locked.
        $this->refused(fn () => $this->approve($ready, $this->key()), ValidationException::class, 'finance_recipients');
        $this->routes(['finance-a@example.test']);

        $pending = $this->request(false);
        $this->refused(fn () => $this->approve($pending, $this->key()), ValidationException::class, 'attachments');
        $files = fn (string $publicId) => $this->database->table('visa_attachments')->where('visa_request_id', $this->requestId($publicId));
        $quarantined = $this->request();
        $files($quarantined)->limit(1)->update(['scan_status' => 'quarantined']);
        $removed = $this->request();
        $files($removed)->limit(1)->update(['scan_status' => 'removed', 'removed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'removed_by_user_id' => $this->staff['id']]);
        $foreign = $this->request();
        $this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($foreign))
            ->update(['attachment_ids_snapshot' => json_encode([(int) $files($ready)->value('id')])]);
        foreach ([$quarantined, $removed, $foreign] as $publicId) {
            $this->refused(fn () => $this->approve($publicId, $this->key()), ValidationException::class, 'attachments');
        }
        $this->assertSame(0, $files($this->request(false))->where('scan_status', 'available')->count(), 'nothing here makes pending files ready');

        foreach ([['expected_version' => 2], ['expected_version' => '01'], ['expected_version' => 1, 'note' => 'x']] as $payload) {
            $this->refused(fn () => app(VisaInitialApproval::class)->approve($this->staffSession, $ready, $this->key(), $payload), ValidationException::class);
        }
        $this->refused(fn () => $this->approve($ready, 'short'), ValidationException::class, 'idempotency_key');
        $this->refused(fn () => $this->approve('VIS-999999', $this->key()), AuthorizationException::class);
        $this->refused(fn () => $this->approve($ready, $this->key(), 1, $this->employee['session']), AuthorizationException::class);
        $other = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد', 'name_en' => 'HR', 'display_order' => 2]);
        $moved = $this->request();
        $this->database->table('visa_requests')->where('public_id', $moved)->update(['department_id' => $other]);
        $this->refused(fn () => $this->approve($moved, $this->key()), AuthorizationException::class);
        // The Owner's session and a head whose role changed are refused before anything is read.
        $this->refused(fn () => $this->approve($ready, $this->key(), 1, $this->session), null);
        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_role_id' => $this->database->table('roles')->where('key', 'employee')->value('id')]);
        $this->refused(fn () => $this->approve($ready, $this->key()), null);
        $this->assertSame(0, $this->database->table('finance_notifications')->count());
        $this->assertSame(0, $this->database->table('visa_request_versions')->whereNotNull('locked_at')->count());
    }

    public function test_a_real_audit_failure_rolls_back_the_lock_notice_and_ledger_and_the_same_key_then_succeeds(): void
    {
        $this->routes(['finance-a@example.test']);
        $publicId = $this->request();
        $key = $this->key();
        $this->database->unprepared('CREATE TRIGGER '.self::TRIGGER." BEFORE INSERT ON audit_events FOR EACH ROW BEGIN IF NEW.event_type = 'visa_request.initially_approved'"
            ." THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test audit failure'; END IF; END");
        $before = $this->rows();
        try {
            $this->approve($publicId, $key);
            $this->fail('An audit failure is reported, not hidden.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('test audit failure', $error->getMessage());
        }
        $this->assertSame($before, $this->rows());
        $this->database->unprepared('DROP TRIGGER '.self::TRIGGER);
        $this->assertFalse($this->approve($publicId, $key)['replayed']);
        $this->assertSame(1, $this->database->table('finance_notifications')->count());
    }

    public function test_two_heads_racing_with_different_keys_produce_one_approval_and_one_notice(): void
    {
        $this->routes(['finance-a@example.test', 'finance-b@example.test']);
        $publicId = $this->request();
        $second = $this->member('department_head', 'head-two@example.test');

        $workers = [];
        $results = [];
        $this->database->beginTransaction();
        try {
            $this->database->table('visa_requests')->where('public_id', $publicId)->lockForUpdate()->first();
            $workers = [$this->worker($this->staffSession, $publicId), $this->worker($second['session'], $publicId)];
            foreach ($workers as $process) {
                $this->waitUntilReady($process);
            }
            // Evidence instead of a fixed sleep: both workers' transactions are waiting on the held request row lock.
            $deadline = microtime(true) + 20;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%from `visa_requests`%for update%'")->waiting < 2) {
                foreach ($workers as $process) {
                    $this->assertTrue($process->isRunning() && microtime(true) < $deadline,
                        'Both approvals wait for the request lock: '.$process->getErrorOutput().$process->getOutput());
                }
                usleep(10000);
            }
            $this->database->rollBack();
            foreach ($workers as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            }
        } finally {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach ($workers as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
        }
        $won = array_values(array_filter($results, fn (array $result): bool => isset($result['finance_notification_id'])));
        $lost = array_values(array_filter($results, fn (array $result): bool => isset($result['errors'])));
        $this->assertCount(1, $won);
        $this->assertSame([['review']], array_map(fn (array $result): array => array_keys($result['errors']), $lost));
        $this->assertSame([1, 2, 1], [$this->database->table('finance_notifications')->count(), $this->database->table('finance_recipients')->count(),
            $this->database->table('audit_events')->where('event_type', 'visa_request.initially_approved')->count()]);
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'visa_request.initial_approval')->count());
        $this->assertContains((int) $this->version($publicId, 1)['approved_by_user_id'], [(int) $this->staff['id'], $second['id']]);
    }

    public function test_request_notice_unknown_is_never_resent_and_exhausted_failures_alert_then_manual_retry_resolves(): void
    {
        $this->routes(['finance-a@example.test']);
        $failing = $this->approve($this->request(), $this->key())['finance_notification_id'];
        $this->clock = (float) $this->database->selectOne('SELECT UNIX_TIMESTAMP(NOW(6)) AS t')->t;
        $this->smtp->replies['RCPT'] = "550 5.1.1 mailbox unavailable\r\n";
        foreach ([0, 121, 722] as $seconds) {
            $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $this->deliver($seconds));
        }
        $event = fn () => $this->database->table('notification_events')->where('finance_notification_id', $failing)->first();
        $this->assertSame(['failed_attention', 'open'], [$this->database->table('finance_notifications')->where('id', $failing)->value('status'), $event()->state]);

        unset($this->smtp->replies['RCPT']);
        app(FinanceManualRetry::class)->head($this->staffSession, $this->key(), $failing);
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue(10));
        $this->assertSame(['delivered', 'resolved'], [$this->database->table('finance_notifications')->where('id', $failing)->value('status'), $event()->state]);
        [$recipient, $data] = end($this->smtp->accepted);
        $text = quoted_printable_decode($data);
        $this->assertSame('finance-a@example.test', $recipient);
        $this->assertStringContainsString(trans('finance_mail.resend_notice', [], 'ar'), $text);
        $this->assertStringContainsString(trans('finance_mail.request.version', ['version' => 1], 'ar'), $text);
        $this->assertStringContainsString('form.pdf', $data);

        // Advance a day only after the authenticated actions; expired sessions must not be revived for this fixture.
        $unknown = $this->approve($this->request(), $this->key())['finance_notification_id'];
        $this->clock = (float) $this->database->selectOne('SELECT UNIX_TIMESTAMP(NOW(6)) AS t')->t;
        $dataBeforeUnknown = $this->smtp->dataCount;
        $this->smtp->replies['.'] = null;
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 1], $this->deliver(0));
        unset($this->smtp->replies['.']);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $this->deliver(86400));
        $this->assertSame(['unknown', $dataBeforeUnknown + 1], [$this->database->table('finance_notifications')->where('id', $unknown)->value('status'), $this->smtp->dataCount]);
        // D263 adds an honest unknown-outcome alert, not a confirmed failure or permission to resend.
        $unknownEvent = $this->database->table('notification_events')->where('finance_notification_id', $unknown)->sole();
        $this->assertSame('open', $unknownEvent->state);
        $this->assertNull($unknownEvent->resolved_by_attempt_id);
        $this->assertSame(['finance_alerts.delivery_unknown'], $this->database->table('user_notifications')
            ->where('notification_event_id', $unknownEvent->id)->pluck('title_key')->unique()->values()->all());
        $this->assertSame('resolved', $event()->state);
    }

    public function test_http_approval_keeps_key_and_expected_version_on_failure_and_shows_server_state_only(): void
    {
        $this->routes(['finance-a@example.test']);
        $publicId = $this->request();
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $page = fn (): string => $this->httpRequest('/staff/visa/reviews/'.$publicId.'?lang=ar')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();
        $submit = fn (array $data) => $this->httpRequest('/staff/visa/reviews/'.$publicId.'/approve?lang=ar', $data);

        $html = $page();
        $this->assertStringContainsString(e(trans('visa_initial_approval.action', [], 'ar')), $html);
        $this->assertSame(1, preg_match('~/approve\?lang=ar"[^>]*>.*?name="idempotency_key" value="([0-9a-f]{32})"~s', $html, $match));
        $key = $match[1];
        $this->assertStringNotContainsString('/approve?', $this->httpRequest('/staff/visa/reviews/'.$this->request(false).'?lang=ar')->getContent(), 'no action before readiness');

        $before = $this->rows();
        $submit(['idempotency_key' => $key, 'expected_version' => '1', '_token' => 'forged'])->assertStatus(419);
        $html = $submit(['idempotency_key' => $key, 'expected_version' => '2'])->assertStatus(422)->assertHeader('Cache-Control', 'no-store, private')->getContent();
        $this->assertSame($before, $this->rows());
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertStringContainsString('name="expected_version" value="2"', $html, 'the stale value is not silently refreshed');
        $this->assertStringContainsString(e(trans('visa_initial_approval.stale', [], 'ar')), $html);

        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`')) {
                $armed = false;
                $this->database->afterCommit(fn () => throw new RuntimeException('Injected acknowledgement failure.'));
            }
        });
        $html = $submit(['idempotency_key' => $key, 'expected_version' => '1'])->assertStatus(503)->getContent();
        $this->assertStringContainsString(e(trans('visa_review_ui.uncertain', [], 'ar')), $html);
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html, 'the uncertain post repeats the same command');
        $this->assertStringNotContainsString('Injected', $html);
        $submit(['idempotency_key' => $key, 'expected_version' => '1'])->assertStatus(303)
            ->assertRedirect(route('staff.visa-reviews.show', ['publicId' => $publicId, 'lang' => 'ar']));
        $this->assertSame(1, $this->database->table('finance_notifications')->count());

        $html = $page();
        $this->assertStringContainsString(e(trans('visa_initial_approval.replayed', ['id' => $publicId, 'version' => 1], 'ar')), $html);
        $this->assertStringContainsString(e(trans('visa_initial_approval.notice', ['status' => trans('visa_initial_approval.notice_statuses.queued', [], 'ar')], 'ar')), $html);
        $this->assertStringNotContainsString('/approve?', $html, 'no stale approval button');
        $this->assertStringNotContainsString('finance-a@example.test', $html);
        $this->assertStringNotContainsString(e(trans('visa_initial_approval.notice_statuses.delivered', [], 'ar')), $html, 'a queued notice is not called sent');
        $notice = $this->database->table('finance_notifications')->first();
        $banner = fn (object $notice): string => e(trans('visa_initial_approval.approved_at', ['version' => 1, 'time' => substr($notice->created_at, 0, 19)], 'ar'));
        $this->assertStringContainsString($banner($notice), $html);

        // A later locked version (as an approved change leaves it, still submitted) never redates the initial approval
        // and never touches the frozen original notice.
        $later = $this->version($publicId, 1);
        unset($later['id']);
        $this->database->table('visa_request_versions')->insert(array_replace($later, ['version_number' => 2, 'source_kind' => 'change_proposal', 'source_id' => null,
            'approved_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 2 DAY'), 'locked_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 2 DAY')]));
        $this->database->table('visa_requests')->where('public_id', $publicId)->update(['current_version' => 2]);
        $html = $page();
        $this->assertStringContainsString($banner($notice), $html);
        $this->assertStringNotContainsString(substr($this->version($publicId, 2)['locked_at'], 0, 19), $html);
        $this->assertEquals($notice, $this->database->table('finance_notifications')->first());

        $other = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد', 'name_en' => 'HR', 'display_order' => 2]);
        $moved = $this->request();
        $this->database->table('visa_requests')->where('public_id', $moved)->update(['department_id' => $other]);
        $this->httpRequest('/staff/visa/reviews/'.$moved.'/approve?lang=ar', ['idempotency_key' => $key, 'expected_version' => '1'])->assertNotFound();
        $this->assertSame(1, $this->database->table('finance_notifications')->count());
    }

    /** A real PHP worker approving with the given saved head session and its own key on its own connection. */
    private function worker(Store $session, string $publicId): Process
    {
        $session->save();
        $script = <<<'PHP'
            require getcwd().'/vendor/autoload.php';
            $app = require getcwd().'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            [, $sessionId, $directory, $timestamp, $publicId, $key] = $argv;
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
                'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            ]));
            config()->set('session.driver', 'file');
            config()->set('finance.mail_locale', 'ar');
            if (preg_match('/\A[0-9]{1,12}\.[0-9]{6}\z/', $timestamp) !== 1) {
                exit(2);
            }
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = '.$timestamp);
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, $directory, 120));
            $session->setId($sessionId);
            $session->start();
            fwrite(STDERR, "READY\n");
            try {
                echo json_encode(app(App\Visa\VisaInitialApproval::class)->approve($session, $publicId, $key, ['expected_version' => 1]));
            } catch (Illuminate\Validation\ValidationException $error) {
                echo json_encode(['errors' => $error->errors()]);
            }
            PHP;
        // The parent's exact database clock, microseconds included.
        $timestamp = (string) $this->database->selectOne('SELECT UNIX_TIMESTAMP(NOW(6)) AS now')->now;
        $process = new Process([PHP_BINARY, '-r', $script, $session->getId(), $this->sessionDirectory, $timestamp, $publicId, $this->key()],
            base_path(), ['APP_KEY' => config('app.key')], null, 60);
        $process->start();

        return $process;
    }

    private function waitUntilReady(Process $process): void
    {
        $deadline = microtime(true) + 20;
        while (! str_contains($process->getErrorOutput(), 'READY')) {
            if (! $process->isRunning() || microtime(true) >= $deadline) {
                $this->fail('Approval worker did not become ready: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(10000);
        }
    }
}
