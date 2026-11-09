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
use Tests\Support\LegacyVisaInitialApproval;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

require_once __DIR__.'/FinanceDeliveryTest.php';

/**
 * The D-255 initial approval after S14 retired it, over real MariaDB: a new approval is refused with nothing written, while the
 * historical rows (legacy fixture through the unchanged producer) keep their lock, replay, change eligibility, rendering,
 * delivery, retry and alerts. Requests come from the real create service, readiness is the only scanner stand-in, and only
 * the SMTP server is replaced by the scripted stream under the installed Symfony transport.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaInitialApprovalTest extends StaffSetupTestCase
{
    use LegacyVisaInitialApproval;

    private const CHILDREN = [
        'finance_manual_retries', 'finance_delivery_attempts', 'finance_recipients', 'finance_notification_attachments', 'finance_notifications',
        'finance_routes', 'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_proposals',
        'visa_change_requests', 'visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
    ];

    private const CATALOG = ['visa_services', 'visa_types', 'visa_suppliers', 'visa_countries'];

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

    public function test_a_historical_approval_keeps_its_rows_and_replays_while_a_new_approval_is_refused(): void
    {
        $this->routes(['finance-b@example.test', 'finance-a@example.test']);
        $this->routes(['change-only@example.test'], 'approved_change');
        $publicId = $this->request();
        $requestBefore = (array) $this->database->table('visa_requests')->where('public_id', $publicId)->first();
        $versionBefore = $this->version($publicId, 1);
        $travelers = $this->database->table('visa_travelers')->orderBy('id')->get()->all();
        $transitions = $this->database->table('visa_state_transitions')->count();

        // S14 retired the command: a new approval on a ready, unlocked request is refused and writes nothing.
        $this->refused(fn () => $this->approve($publicId, $this->key()), ValidationException::class, 'review');

        // The rows a pre-S14 approval left behind, through the unchanged request-notice producer.
        $key = $this->key();
        $result = $this->legacyInitialApproval($this->staffSession, $publicId, $key);
        $notification = $this->database->table('finance_notifications')->first();
        $this->assertSame(['public_id' => $publicId, 'version' => 1, 'finance_notification_id' => (int) $notification->id, 'replayed' => false], $result);
        $now = $notification->created_at;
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

        // The completed historical command still replays as itself; a different payload conflicts; a new key is refused.
        $before = $this->rows();
        $this->assertSame(array_replace($result, ['replayed' => true]), $this->approve($publicId, $key));
        $this->assertSame($before, $this->rows(), 'a replay writes nothing');
        $this->refused(fn () => $this->approve($publicId, $key, 2), ValidationException::class, 'idempotency_key');
        $this->refused(fn () => $this->approve($publicId, $this->key()), ValidationException::class, 'review');
        $this->refused(fn () => app(VisaEntryCorrection::class)->returnForCorrection($this->staffSession, $publicId, $this->key(),
            ['expected_version' => 1, 'reason' => 'سبب', 'fields' => ['phone' => null]]), ValidationException::class, 'review');
        // Replay authorization stays fresh: an employee session is refused before the ledger is read.
        $this->refused(fn () => $this->approve($publicId, $key, 1, $this->employee['session']), AuthorizationException::class);

        // The frozen historical payload still renders as a new request in both languages, a later attempt as a resend.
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

    public function test_entry_correction_stays_before_any_lock_and_a_new_request_proposes_its_first_update_directly(): void
    {
        $this->routes(['finance-a@example.test']);
        $this->routes(['change@example.test'], 'approved_change');
        $publicId = $this->request();
        $entry = app(VisaEntryCorrection::class);
        $entry->returnForCorrection($this->staffSession, $publicId, $this->key(), ['expected_version' => 1, 'reason' => 'سبب', 'fields' => ['customer_name' => null]]);
        $this->refused(fn () => $this->approve($publicId, $this->key()), ValidationException::class, 'review');
        $entry->resubmit($this->employee['session'], $publicId, $this->key(), ['expected_round' => 1, 'expected_version' => 1, 'values' => ['customer_name' => 'اسم صحيح']]);
        $entry->claim($this->staffSession, $publicId, $this->key(), ['expected_round' => 1, 'expected_version' => 1]);
        $entry->accept($this->staffSession, $publicId, $this->key(), ['expected_round' => 1, 'expected_version' => 1]);
        $this->assertNull($this->version($publicId, 2)['locked_at'], 'an accepted entry correction is not a financial approval');
        $this->refused(fn () => $this->approve($publicId, $this->key(), '2'), ValidationException::class, 'review');

        // The corrected, never-locked version takes the creator's first update; its approval is the first finance notice.
        $changes = app(VisaChangeRequests::class);
        $changes->propose($this->employee['session'], $publicId, $this->key(), ['expected_version' => 2, 'values' => ['status' => 'issued']]);
        $changes->claim($this->staffSession, $publicId, $this->key(), ['expected_proposal' => 1, 'expected_version' => 2]);
        $changes->accept($this->staffSession, $publicId, $this->key(), ['expected_proposal' => 1, 'expected_version' => 2]);
        $notice = $this->database->table('finance_notifications')->sole();
        $payload = json_decode($notice->payload_snapshot, true);
        $this->assertSame(['approved_change', 3, 2, null, 'اسم صحيح'], [$notice->event_type, (int) $notice->record_version, $payload['previous_version'],
            $notice->previous_notification_id, $payload['record']['customer_name']]);
        $this->assertNull($this->version($publicId, 2)['locked_at']);
        $this->assertNotNull($this->version($publicId, 3)['locked_at']);
    }

    public function test_the_historical_initial_lock_opens_one_operational_change_whose_approval_links_the_request_notice_and_then_locks(): void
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
        $this->assertFalse($reviews->forEmployee($this->employee['session'], $publicId)->locked, 'a never-locked new request is open');
        $key = $this->key();
        $initial = $this->legacyInitialApproval($this->staffSession, $publicId, $key);
        $first = $this->version($publicId, 1);
        $notice = $this->database->table('finance_notifications')->where('id', $initial['finance_notification_id'])->first();
        $this->assertFalse($reviews->forEmployee($this->employee['session'], $publicId)->locked, 'the change form is offered after the historical lock');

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

    public function test_the_retired_command_refuses_every_new_approval_and_keeps_its_input_and_scope_checks(): void
    {
        $this->routes(['change-only@example.test'], 'approved_change');
        $ready = $this->request();
        $pending = $this->request(false);
        $quarantined = $this->request();
        $this->database->table('visa_attachments')->where('visa_request_id', $this->requestId($quarantined))->limit(1)->update(['scan_status' => 'quarantined']);
        // Whatever the readiness or recipients, there is no new approval any more.
        foreach ([$ready, $pending, $quarantined] as $publicId) {
            $this->refused(fn () => $this->approve($publicId, $this->key()), ValidationException::class, 'review');
        }
        foreach ([['expected_version' => '01'], ['expected_version' => 1, 'note' => 'x']] as $payload) {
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
        $this->assertSame(0, $this->database->table('command_attempts')->where('command_type', 'visa_request.initial_approval')->count());
    }

    public function test_historical_request_notice_unknown_is_never_resent_and_exhausted_failures_alert_then_manual_retry_resolves(): void
    {
        $this->routes(['finance-a@example.test']);
        $failing = $this->legacyInitialApproval($this->staffSession, $this->request(), $this->key())['finance_notification_id'];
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
        $unknown = $this->legacyInitialApproval($this->staffSession, $this->request(), $this->key())['finance_notification_id'];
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

    public function test_http_review_page_offers_no_approval_a_historical_post_replays_and_a_new_post_is_refused(): void
    {
        $this->routes(['finance-a@example.test']);
        $publicId = $this->request();
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $page = fn (): string => $this->httpRequest('/staff/visa/reviews/'.$publicId.'?lang=ar')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();
        $submit = fn (array $data) => $this->httpRequest('/staff/visa/reviews/'.$publicId.'/approve?lang=ar', $data);

        $html = $page();
        $this->assertStringNotContainsString('/approve?', $html, 'no initial approval is offered');
        $this->assertStringContainsString(e(trans('visa_review_ui.flow_help', [], 'ar')), $html);
        $before = $this->rows();
        $submit(['idempotency_key' => str_repeat('a', 32), 'expected_version' => '1', '_token' => 'forged'])->assertStatus(419);
        $html = $submit(['idempotency_key' => str_repeat('a', 32), 'expected_version' => '1'])->assertStatus(422)->assertHeader('Cache-Control', 'no-store, private')->getContent();
        $this->assertStringContainsString(e(trans('visa_initial_approval.retired', [], 'ar')), $html);
        $this->assertSame($before, $this->rows());

        // A form posted before S14 whose response was lost: the same key and payload replay the historical result.
        $key = str_repeat('b', 32);
        $this->legacyInitialApproval($this->staffSession, $publicId, $key);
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
}
