<?php

namespace Tests\Feature;

use App\Finance\FinanceAlerts;
use App\Finance\FinanceManualRetry;
use App\Finance\FinanceRoutes;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Notifications\NotificationCenter;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Visa\VisaAdministrativeCorrection;
use App\Visa\VisaAdministrativeCorrectionReads;
use App\Visa\VisaChangeRequests;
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
use Tests\Support\LegacyVisaInitialApproval;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

/**
 * S-11-V on real MariaDB: the administrative correction after the lock (D-143/D-144/D-152/D-155/D-157/D-160/D-167). Requests are
 * created by the real create service, made ready by the scanner fixture only and initially approved by head B (D-255), so their
 * queued request notice is real; delivery outcomes are fixture rows because no SMTP runs here. Recipients come from the real
 * settings service. Head B acts in the domain tests; head A (the staff fixture) signs in over HTTP.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaAdministrativeCorrectionTest extends StaffSetupTestCase
{
    use LegacyVisaInitialApproval;

    private const TABLES = [
        'user_notifications', 'notification_events', 'finance_manual_retries', 'finance_delivery_attempts', 'finance_recipients', 'finance_notification_attachments', 'finance_notifications', 'finance_routes',
        'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_proposals', 'visa_change_requests',
        'visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
        'visa_services', 'visa_types', 'visa_suppliers', 'visa_countries',
    ];

    /** Rows compared before and after every refused command. */
    private const OBSERVED = [
        'visa_requests' => 'id', 'visa_travelers' => 'id', 'visa_request_versions' => 'id', 'visa_state_transitions' => 'id', 'command_attempts' => 'id',
        'audit_events' => 'id', 'finance_notifications' => 'id', 'finance_recipients' => 'id', 'finance_notification_attachments' => 'id',
    ];

    private VisaAdministrativeCorrection $corrections;

    private string $files;

    private array $catalog = [];

    private array $employee;

    private array $headB;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-visa-admin-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        Mail::fake();
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->employee = $this->member('employee', 'employee@example.test');
        $this->headB = $this->member('department_head', 'second-head@example.test');
        $times = ['created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')];
        $item = fn (string $ar, ?string $en, array $extra = []) => ['name_ar' => $ar, 'name_en' => $en, 'normalized_name' => $ar, 'status' => 'active', 'display_order' => 1] + $extra + $times;
        $this->catalog['country'] = $this->database->table('visa_countries')->insertGetId($item('الأردن', 'Jordan'));
        $this->catalog['type'] = $this->database->table('visa_types')->insertGetId($item('سياحية', 'Tourist', ['country_id' => $this->catalog['country']]));
        $this->catalog['supplier'] = $this->database->table('visa_suppliers')->insertGetId($item('مورد معتمد', 'Supplier'));
        $this->catalog['otherSupplier'] = $this->database->table('visa_suppliers')->insertGetId($item('مورد بديل', 'Other supplier'));
        $this->recipient('request-baseline@example.test', 'request');
        $this->recipient('corrections@example.test', 'administrative_correction');
        $this->corrections = app(VisaAdministrativeCorrection::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('finance_notifications')->update(['previous_notification_id' => null]);
            $this->database->table('finance_notifications')->whereNotNull('superseded_by_id')->update(['superseded_by_id' => null, 'status' => 'failed_attention']);
            foreach (self::TABLES as $table) {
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
            'display_name_ar' => 'عضو', 'display_name_en' => 'Member', 'recovery_email' => $email,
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
        return 'admin-key-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    private function recipient(string $email, string $event): void
    {
        app(FinanceRoutes::class)->add($this->headB['session'], $this->key(), ['event_type' => $event, 'email' => $email]);
    }

    /** A real request, ready by the scanner fixture and initially approved by head B: version 1 locked, request notice queued. */
    private function approved(bool $approve = true): string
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
        $id = $this->requestId($publicId);
        $this->database->table('visa_requests')->where('id', $id)->update(['preparation_status' => 'ready']);
        $this->database->table('visa_attachments')->where('visa_request_id', $id)
            ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        if ($approve) {
            $this->legacyInitialApproval($this->headB['session'], $publicId, $this->key(), 1);
        }

        return $publicId;
    }

    private function requestId(string $publicId): int
    {
        return (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
    }

    private function latest(string $publicId): object
    {
        return $this->database->table('finance_notifications')->where('visa_request_id', $this->requestId($publicId))
            ->orderByDesc('record_version')->orderByDesc('id')->first();
    }

    /** Delivery-outcome fixture for one notice: every recipient $status (no SMTP runs in these tests). */
    private function settle(int $notice, string $status, ?string $recipientStatus = null): void
    {
        $delivered = $status === 'delivered' ? DB::raw('created_at') : null;
        $this->database->table('finance_recipients')->where('finance_notification_id', $notice)->update([
            'delivery_status' => $recipientStatus ?? $status,
            'delivered_at' => ($recipientStatus ?? $status) === 'delivered' ? DB::raw('UTC_TIMESTAMP(6)') : null,
        ]);
        $this->database->table('finance_notifications')->where('id', $notice)->update(['status' => $status, 'delivered_at' => $delivered, 'next_attempt_at' => null]);
    }

    private function payload(string $publicId, array $values, array $extra = []): array
    {
        return array_replace([
            'expected_version' => (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('current_version'),
            'expected_notification_id' => (int) $this->latest($publicId)->id, 'reason' => "خطأ في اسم العميل\nحسب الجواز", 'values' => $values,
        ], $extra);
    }

    private function correct(string $publicId, array $values, array $extra = [], ?Store $session = null, ?string $key = null): array
    {
        return $this->corrections->head($session ?? $this->headB['session'], $publicId, $key ?? $this->key(), $this->payload($publicId, $values, $extra));
    }

    private function observed(): array
    {
        $rows = [];
        foreach (self::OBSERVED as $table => $order) {
            $rows[$table] = $this->database->table($table)->orderBy($order)->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    /** The command is refused with the exception (and field) and changes no row at all. */
    private function refused(callable $action, string $exception, ?string $field = null): void
    {
        $before = $this->observed();
        try {
            $action();
            $this->fail('The command must be refused.');
        } catch (AuthorizationException|ValidationException $error) {
            $this->assertInstanceOf($exception, $error);
            if ($field !== null) {
                $this->assertArrayHasKey($field, $error->errors(), json_encode($error->errors(), JSON_UNESCAPED_UNICODE));
            }
        }
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertEquals($before, $this->observed());
    }

    public function test_head_corrects_a_delivered_request_into_a_locked_version_with_its_finance_correction_notice(): void
    {
        $publicId = $this->approved();
        $first = $this->latest($publicId);
        $this->settle((int) $first->id, 'delivered');
        $request = $this->database->table('visa_requests')->where('public_id', $publicId)->first();

        $result = $this->correct($publicId, ['customer_name' => 'عميل مصحح', 'status' => 'under_review']);

        $after = $this->database->table('visa_requests')->where('id', $request->id)->first();
        $this->assertSame(['public_id' => $publicId, 'version' => 2, 'finance_notification_id' => $result['finance_notification_id'], 'replayed' => false], $result);
        $this->assertSame([$request->creator_user_id, $request->department_id, 'عميل مصحح', 'under_review', 2],
            [$after->creator_user_id, $after->department_id, $after->customer_name, $after->status, (int) $after->current_version]);
        $versions = $this->database->table('visa_request_versions')->where('visa_request_id', $request->id)->orderBy('version_number')->get();
        $command = $this->database->table('command_attempts')->where('command_type', VisaAdministrativeCorrection::TYPE)->sole();
        $this->assertNotSame('administrative_correction', $versions[0]->source_kind);
        $this->assertSame(['administrative_correction', (int) $command->id, $this->headB['id']], [$versions[1]->source_kind, (int) $versions[1]->source_id, (int) $versions[1]->approved_by_user_id]);
        $this->assertNotNull($versions[1]->locked_at);
        $this->assertSame($versions[0]->attachment_ids_snapshot, $versions[1]->attachment_ids_snapshot);
        $this->assertSame(['completed', 'visa_request_version', (int) $versions[1]->id], [$command->state, $command->result_kind, (int) $command->result_id]);
        // The earlier version is untouched history.
        $this->assertSame('submitted', json_decode($versions[0]->approved_snapshot, true)['status']);

        $transition = $this->database->table('visa_state_transitions')->where('visa_request_id', $request->id)->where('event_type', 'administrative_correction')->sole();
        $this->assertSame(['submitted', 'under_review', 'department_head', "خطأ في اسم العميل\nحسب الجواز", (int) $command->id],
            [$transition->from_status, $transition->to_status, $transition->actor_role_snapshot, $transition->reason, (int) $transition->command_id]);
        $audit = $this->database->table('audit_events')->where('event_type', VisaAdministrativeCorrection::TYPE)->sole();
        $this->assertSame("خطأ في اسم العميل\nحسب الجواز", $audit->reason);
        $this->assertSame(['customer_name', 'status'], json_decode($audit->after_json, true)['field_keys']);

        $notice = $this->database->table('finance_notifications')->where('id', $result['finance_notification_id'])->first();
        $this->assertSame(['administrative_correction', 2, 'queued', (int) $first->id, null],
            [$notice->event_type, (int) $notice->record_version, $notice->status, (int) $notice->previous_notification_id, $notice->superseded_by_id]);
        $this->assertSame(['corrections@example.test'], $this->database->table('finance_recipients')->where('finance_notification_id', $notice->id)->pluck('email_snapshot')->all());
        $this->assertSame(2, $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notice->id)->count());
        $payload = json_decode($notice->payload_snapshot, true);
        $this->assertSame(['before' => 'submitted', 'after' => 'under_review'], $payload['changes']['status']);
        $this->assertSame('عميل مصحح', $payload['changes']['customer_name']['after']);
        $this->assertArrayNotHasKey('attachments', $payload['changes']);
        $this->assertArrayNotHasKey('source_proposal_id', $payload);
        $this->assertSame(['reason' => "خطأ في اسم العميل\nحسب الجواز", 'actor_role' => 'department_head', 'command_id' => (int) $command->id,
            'previous_notification_id' => (int) $first->id, 'superseded_notification_id' => null], $payload['correction']);
        $this->assertSame('delivered', $this->database->table('finance_notifications')->where('id', $first->id)->value('status'));
        Mail::assertNothingSent();

        // The employee change workflow stays closed after an administrative correction (VisaChangeEligibility not loosened).
        $this->refused(fn () => app(VisaChangeRequests::class)->propose($this->employee['session'], $publicId, $this->key(),
            ['expected_version' => 2, 'values' => ['customer_name' => 'تعديل موظف']]), ValidationException::class, 'review');
        // The next correction waits until the queued correction notice is settled.
        $this->refused(fn () => $this->correct($publicId, ['customer_name' => 'تصحيح ثان']), ValidationException::class, 'finance');
    }

    public function test_a_failed_notice_is_superseded_by_the_correction_and_can_never_be_resent(): void
    {
        $publicId = $this->approved();
        $failed = (int) $this->latest($publicId)->id;
        $this->settle($failed, 'failed_attention');

        $result = $this->correct($publicId, ['phone' => '+963 11 222']);

        $old = $this->database->table('finance_notifications')->where('id', $failed)->first();
        $this->assertSame(['superseded_by_correction', $result['finance_notification_id'], null], [$old->status, (int) $old->superseded_by_id, $old->next_attempt_at]);
        $payload = json_decode($this->database->table('finance_notifications')->where('id', $result['finance_notification_id'])->value('payload_snapshot'), true);
        $this->assertSame($failed, $payload['correction']['superseded_notification_id']);
        $this->assertSame($failed, json_decode($this->database->table('audit_events')->where('event_type', VisaAdministrativeCorrection::TYPE)->value('after_json'), true)['superseded_notification_id']);
        try {
            app(FinanceManualRetry::class)->owner($this->session, $this->key(), $failed, 'إعادة');
            $this->fail('A superseded notice must not be resent.');
        } catch (ValidationException $error) {
            $this->assertSame([__('finance_retry.superseded')], $error->errors()['notification']);
        }
    }

    public function test_the_same_key_and_payload_replays_even_after_a_later_correction_and_a_different_payload_conflicts(): void
    {
        $publicId = $this->approved();
        $this->settle((int) $this->latest($publicId)->id, 'delivered');
        $key = $this->key();
        $payload = $this->payload($publicId, ['customer_name' => 'عميل مصحح']);
        $first = $this->corrections->head($this->headB['session'], $publicId, $key, $payload);
        $this->settle($first['finance_notification_id'], 'delivered');
        $this->correct($publicId, ['customer_name' => 'عميل ثالث']);

        $this->assertSame(array_replace($first, ['replayed' => true]), $this->corrections->head($this->headB['session'], $publicId, $key, $payload));
        $this->refused(fn () => $this->corrections->head($this->headB['session'], $publicId, $key, ['reason' => 'سبب آخر'] + $payload),
            ValidationException::class, 'idempotency_key');
        $this->assertSame(3, (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('current_version'));
    }

    public function test_unsettled_or_inconsistent_finance_history_blocks_without_resending_or_settling(): void
    {
        $publicId = $this->approved();
        $notice = (int) $this->latest($publicId)->id;
        $values = ['customer_name' => 'عميل مصحح'];
        // The initial request notice is still queued.
        $this->refused(fn () => $this->correct($publicId, $values), ValidationException::class, 'finance');
        foreach ([['retry_wait', 'retry_wait'], ['partial', 'delivered'], ['unknown', 'unknown'], ['delivered', 'failed_attention'], ['failed_attention', 'unknown']] as [$status, $recipient]) {
            $this->database->table('finance_notifications')->where('id', $notice)->update(['status' => $status, 'next_attempt_at' => $status === 'retry_wait' ? DB::raw('created_at') : null,
                'delivered_at' => $status === 'delivered' ? DB::raw('created_at') : null]);
            $this->database->table('finance_recipients')->where('finance_notification_id', $notice)->update(['delivery_status' => $recipient,
                'delivered_at' => $recipient === 'delivered' ? DB::raw('UTC_TIMESTAMP(6)') : null]);
            $this->refused(fn () => $this->correct($publicId, $values), ValidationException::class, 'finance');
        }
        // An earlier notice that is neither delivered nor superseded blocks a later correction.
        $this->settle($notice, 'delivered');
        $later = $this->correct($publicId, $values);
        $this->settle($later['finance_notification_id'], 'delivered');
        $this->settle($notice, 'unknown');
        $this->refused(fn () => $this->correct($publicId, ['customer_name' => 'عميل ثالث']), ValidationException::class, 'finance');
    }

    public function test_stale_version_or_notice_unlocked_version_and_open_review_are_refused(): void
    {
        $publicId = $this->approved();
        $notice = (int) $this->latest($publicId)->id;
        $this->settle($notice, 'delivered');
        $values = ['customer_name' => 'عميل مصحح'];
        $this->refused(fn () => $this->correct($publicId, $values, ['expected_version' => 2]), ValidationException::class, 'expected_version');
        $this->refused(fn () => $this->correct($publicId, $values, ['expected_notification_id' => $notice + 1000]), ValidationException::class, 'expected_notification_id');

        app(VisaChangeRequests::class)->propose($this->employee['session'], $publicId, $this->key(), ['expected_version' => 1, 'values' => ['phone' => '+963 11 999']]);
        $this->refused(fn () => $this->correct($publicId, $values), ValidationException::class, 'review');

        $unapproved = $this->approved(false);
        $this->refused(fn () => $this->corrections->head($this->headB['session'], $unapproved, $this->key(), [
            'expected_version' => 1, 'expected_notification_id' => 1, 'reason' => 'سبب', 'values' => $values,
        ]), ValidationException::class, 'review');
    }

    public function test_payload_rules_follow_the_change_policy_and_refuse_files_profit_and_no_op(): void
    {
        $publicId = $this->approved();
        $this->settle((int) $this->latest($publicId)->id, 'delivered');
        $current = $this->database->table('visa_requests')->where('public_id', $publicId)->first();
        $cases = [
            [['customer_name' => $current->customer_name], [], 'values'],
            [['attachments' => [1]], [], 'values.attachments'],
            [['profit_amount' => '1.000'], [], 'values.profit_amount'],
            [['customer_name' => 'عميل'], ['reason' => " \n "], 'reason'],
            [['customer_name' => 'عميل'], ['reason' => str_repeat('س', VisaAdministrativeCorrection::REASON_CHARS + 1)], 'reason'],
            [['customer_name' => 'عميل'], ['note' => 'x'], 'note'],
            [['currency_code' => $current->currency_code === 'USD' ? 'AED' : 'USD'], [], 'currency_only_confirmed'],
            [['customer_name' => 'عميل'], ['currency_only_confirmed' => true], 'currency_only_confirmed'],
            [['status' => 'rejected'], [], 'refund_to_customer'],
            [['status' => 'rejected', 'refund_to_customer' => '1', 'refund_from_supplier' => 1.5], [], 'refund_from_supplier'],
            [['status' => 'issued', 'refund_to_customer' => '1'], [], 'refund_to_customer'],
            [['supplier_id' => 999999], [], 'supplier_id'],
        ];
        foreach ($cases as [$values, $extra, $field]) {
            $this->refused(fn () => $this->correct($publicId, $values, $extra), ValidationException::class, $field);
        }
        $this->refused(fn () => $this->correct($publicId, ['customer_name' => 'عميل'], [], null, 'short'), ValidationException::class, 'idempotency_key');

        // Currency only with the explicit acknowledgement keeps the amounts as entered (D-160).
        $result = $this->correct($publicId, ['currency_code' => $current->currency_code === 'USD' ? 'AED' : 'USD'], ['currency_only_confirmed' => true]);
        $after = $this->database->table('visa_requests')->where('public_id', $publicId)->first();
        $this->assertSame([2, $current->sale_amount, $current->cost_amount], [$result['version'], $after->sale_amount, $after->cost_amount]);
    }

    public function test_correction_records_a_refundable_rejection_and_a_later_refund_correction_as_its_own_event(): void
    {
        $publicId = $this->approved();
        $this->settle((int) $this->latest($publicId)->id, 'delivered');
        $current = $this->database->table('visa_requests')->where('public_id', $publicId)->first();
        $this->correct($publicId, ['status' => 'rejected', 'refund_to_customer' => '20', 'refund_from_supplier' => '25.125']);
        $after = $this->database->table('visa_requests')->where('public_id', $publicId)->first();
        $this->assertSame(['rejected', $current->sale_amount, $current->cost_amount, '20.000', '25.125'],
            [$after->status, $after->sale_amount, $after->cost_amount, $after->refund_to_customer, $after->refund_from_supplier]);
        $first = $this->latest($publicId);
        $changes = json_decode($first->payload_snapshot, true)['changes'];
        $this->assertSame(['before' => null, 'after' => '5.125'], $changes['refund_result_amount']);
        $this->assertArrayNotHasKey('sale_amount', $changes);

        // A later correction of one amount keeps the other, and records its own difference against the previous version.
        $this->settle((int) $first->id, 'delivered');
        $result = $this->correct($publicId, ['refund_to_customer' => '30']);
        $second = $this->latest($publicId);
        $this->assertNotSame((int) $first->id, (int) $second->id);
        $this->assertSame(3, $result['version']);
        $this->assertSame([
            'refund_to_customer' => ['before' => '20.000', 'after' => '30.000'], 'refund_result_amount' => ['before' => '5.125', 'after' => '-4.875'],
        ], json_decode($second->payload_snapshot, true)['changes']);
        $audit = json_decode($this->database->table('audit_events')->where('event_type', VisaAdministrativeCorrection::TYPE)->orderByDesc('id')->value('after_json'), true);
        $this->assertSame(['refund_to_customer'], $audit['field_keys']);
        $snapshots = $this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($publicId))->orderBy('version_number')->pluck('approved_snapshot')
            ->map(fn (string $json): ?string => json_decode($json, true)['refund_to_customer'] ?? null)->all();
        $this->assertSame([null, '20.000', '30.000'], $snapshots);
    }

    public function test_unchanged_inactive_catalog_choice_keeps_its_recorded_names_and_a_changed_choice_must_be_active(): void
    {
        $publicId = $this->approved();
        $this->settle((int) $this->latest($publicId)->id, 'delivered');
        $this->database->table('visa_suppliers')->whereIn('id', [$this->catalog['supplier'], $this->catalog['otherSupplier']])->update(['status' => 'inactive', 'name_ar' => 'اسم جديد']);
        $this->refused(fn () => $this->correct($publicId, ['supplier_id' => $this->catalog['otherSupplier']]), ValidationException::class, 'supplier_id');

        $this->correct($publicId, ['status' => 'issued', 'supplier_id' => $this->catalog['supplier']]);
        $snapshot = json_decode($this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($publicId))->where('version_number', 2)->value('approved_snapshot'), true);
        $this->assertSame([$this->catalog['supplier'], 'مورد معتمد', 'issued'], [$snapshot['supplier_id'], $snapshot['supplier_name_ar_snapshot'], $snapshot['status']]);
    }

    public function test_missing_correction_recipients_roll_back_everything(): void
    {
        $publicId = $this->approved();
        $this->settle((int) $this->latest($publicId)->id, 'delivered');
        $routeId = (int) $this->database->table('finance_routes')->where('event_type', 'administrative_correction')->sole()->id;
        app(FinanceRoutes::class)->end($this->headB['session'], $this->key(), $routeId);

        $this->refused(fn () => $this->correct($publicId, ['customer_name' => 'عميل مصحح']), ValidationException::class, 'finance_recipients');
    }

    public function test_only_the_head_or_the_owner_exception_can_correct(): void
    {
        $publicId = $this->approved();
        $this->settle((int) $this->latest($publicId)->id, 'delivered');
        $values = ['customer_name' => 'عميل مصحح'];
        $this->refused(fn () => $this->correct($publicId, $values, [], $this->employee['session']), AuthorizationException::class);
        $this->refused(fn () => $this->corrections->head($this->headB['session'], 'VIS-999999', $this->key(), $this->payload($publicId, $values)), AuthorizationException::class);
        $this->refused(fn () => $this->corrections->owner($this->session, $publicId, $this->key(), $this->payload($publicId, $values, ['reason' => ''])),
            ValidationException::class, 'reason');

        $result = $this->corrections->owner($this->session, $publicId, $this->key(), $this->payload($publicId, $values + ['status' => 'cancelled']));

        $this->assertSame(2, $result['version']);
        $owner = (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
        $transition = $this->database->table('visa_state_transitions')->where('event_type', 'administrative_correction')->sole();
        $this->assertSame(['owner', $owner], [$transition->actor_role_snapshot, (int) $transition->actor_user_id]);
        $this->assertSame('owner', json_decode($this->database->table('finance_notifications')->where('id', $result['finance_notification_id'])->value('payload_snapshot'), true)['correction']['actor_role']);
    }

    public function test_a_head_of_another_department_never_reads_or_corrects_the_request(): void
    {
        $publicId = $this->approved();
        $this->settle((int) $this->latest($publicId)->id, 'delivered');
        $payload = $this->payload($publicId, ['customer_name' => 'عميل مصحح']);
        $other = (int) $this->database->table('departments')->insertGetId(['code' => 'TRAVEL', 'name_ar' => 'قسم السفر', 'name_en' => 'Travel', 'status' => 'active',
            'display_order' => 2, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->database->table('visa_requests')->where('public_id', $publicId)->update(['department_id' => $other]);

        $this->assertNull(app(VisaAdministrativeCorrectionReads::class)->forHead($this->headB['session'], $publicId));
        $this->refused(fn () => $this->corrections->head($this->headB['session'], $publicId, $this->key(), $payload), AuthorizationException::class);
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->httpRequest("/staff/visa/admin-corrections/$publicId")->assertNotFound();
    }

    public function test_a_failing_audit_insert_rolls_the_whole_correction_back(): void
    {
        $publicId = $this->approved();
        $failed = (int) $this->latest($publicId)->id;
        $this->settle($failed, 'failed_attention');
        // A real database failure at the last write of the transaction; dropped again whatever happens.
        $this->database->unprepared("CREATE TRIGGER s11v_audit_failure BEFORE INSERT ON audit_events FOR EACH ROW
            IF NEW.event_type = 'visa_request.administrative_correction' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 's11v_audit_failure'; END IF");
        try {
            $before = $this->observed();
            try {
                $this->correct($publicId, ['customer_name' => 'عميل مصحح', 'status' => 'issued']);
                $this->fail('The audit failure must abort the correction.');
            } catch (QueryException $error) {
                $this->assertStringContainsString('s11v_audit_failure', $error->getMessage());
            }
            $this->assertSame(0, $this->database->transactionLevel());
            $this->assertEquals($before, $this->observed());
            $this->assertSame('failed_attention', $this->database->table('finance_notifications')->where('id', $failed)->value('status'));
        } finally {
            $this->database->unprepared('DROP TRIGGER IF EXISTS s11v_audit_failure');
        }
    }

    public function test_the_alert_of_a_superseded_notice_reads_as_done_but_its_stored_event_stays_open(): void
    {
        $publicId = $this->approved();
        $failed = (int) $this->latest($publicId)->id;
        $this->settle($failed, 'failed_attention');
        // The recipient's whole automatic budget closed as a confirmed failure, then the real alert service records the event.
        foreach ($this->database->table('finance_recipients')->where('finance_notification_id', $failed)->pluck('id') as $recipient) {
            foreach (array_keys(config('finance.delivery_delays')) as $index) {
                $this->database->table('finance_delivery_attempts')->insert(['finance_recipient_id' => $recipient, 'attempt_number' => $index + 1, 'trigger_kind' => 'automatic',
                    'scheduled_at' => DB::raw('UTC_TIMESTAMP(6)'), 'started_at' => DB::raw('UTC_TIMESTAMP(6)'), 'finished_at' => DB::raw('UTC_TIMESTAMP(6)'),
                    'result' => 'failed', 'safe_error_code' => 'smtp_rejected']);
            }
        }
        $this->assertSame('recorded', app(FinanceAlerts::class)->record($failed));
        $center = app(NotificationCenter::class);
        $this->assertSame(1, $center->pendingFinanceAttention($this->headB['session']));

        $this->correct($publicId, ['customer_name' => 'عميل مصحح']);

        $this->assertSame(0, $center->pendingFinanceAttention($this->headB['session']));
        $filters = fn (string $status): array => ['type' => 'finance_failure', 'status' => $status, 'page' => 1];
        // This test's only finance event: gone from the open filter, listed once as superseded under done.
        $this->assertSame([], $center->page($this->headB['session'], $filters('open'))->items());
        $done = $center->page($this->headB['session'], $filters('done'))->items();
        $this->assertCount(1, $done);
        $this->assertSame('superseded', $done[0]->state);
        // Not falsely resolved: a stored event resolves only through a delivered attempt, which the superseded notice never has.
        $this->assertSame('open', $this->database->table('notification_events')->where('finance_notification_id', $failed)->value('state'));
    }

    public function test_head_http_form_is_localized_private_and_keeps_input_on_error_then_saves(): void
    {
        $publicId = $this->approved();
        $notice = (int) $this->latest($publicId)->id;
        $this->settle($notice, 'delivered');
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $url = "/staff/visa/admin-corrections/$publicId";

        $this->httpRequest($url.'?lang=en')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee(__('visa_admin.title', ['id' => $publicId], 'en'))->assertSee(__('visa_admin.files_limit', [], 'en'))->assertSee('name="reason"', false);
        $this->httpRequest($url)->assertOk()->assertSee(__('visa_admin.title', ['id' => $publicId], 'ar'));
        $this->httpRequest("/staff/visa/changes/$publicId")->assertOk()->assertSee(route('staff.visa-admin-corrections.edit', ['publicId' => $publicId, 'lang' => 'ar']), false);

        $form = ['idempotency_key' => $this->key(), 'expected_version' => '1', 'expected_notification_id' => (string) $notice, 'reason' => '',
            'change' => ['customer_name'], 'values' => ['customer_name' => 'عميل مكتوب']];
        $this->httpRequest($url, $form)->assertStatus(422)->assertSee(__('visa_admin.reason_required', [], 'ar'))->assertSee('عميل مكتوب');
        $this->assertSame(1, (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('current_version'));

        $this->httpRequest($url, ['reason' => 'تصحيح الاسم'] + $form)->assertStatus(303)
            ->assertRedirect(route('staff.visa-admin-corrections.edit', ['publicId' => $publicId, 'lang' => 'ar']));
        $this->assertSame(['عميل مكتوب', 2], [$this->database->table('visa_requests')->where('public_id', $publicId)->value('customer_name'),
            (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('current_version')]);
        // The next page shows the queued correction notice honestly and offers no form.
        $this->httpRequest($url)->assertOk()->assertSee(__('visa_admin.finance.busy', [], 'ar'))->assertDontSee('name="reason"', false);

        // CSRF is required (enableHttp runs the real middleware), and nothing is written without it.
        $this->httpRequest($url, ['_token' => 'wrong-token', 'idempotency_key' => $this->key(), 'reason' => 'سبب'] + $form)->assertStatus(419);
        $this->assertSame(2, (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('current_version'));
    }

    public function test_owner_http_exception_uses_its_own_route_and_reason(): void
    {
        $publicId = $this->approved();
        $notice = (int) $this->latest($publicId)->id;
        $this->settle($notice, 'failed_attention');
        $this->signInHttp();
        $url = "/owner/visa/admin-corrections/$publicId";

        $this->httpRequest($url.'?lang=en')->assertOk()->assertSee(__('visa_admin.owner_notice', [], 'en'))->assertSee(__('visa_admin.allowed_failed', [], 'en'));
        $this->httpRequest($url, ['idempotency_key' => $this->key(), 'expected_version' => '1', 'expected_notification_id' => (string) $notice,
            'reason' => 'استثناء المالك', 'change' => ['status'], 'values' => ['status' => 'cancelled']])->assertStatus(303);

        $this->assertSame('cancelled', $this->database->table('visa_requests')->where('public_id', $publicId)->value('status'));
        $this->assertSame('superseded_by_correction', $this->database->table('finance_notifications')->where('id', $notice)->value('status'));
        $this->httpRequest('/owner/visa/admin-corrections/VIS-999999')->assertNotFound();
    }
}
