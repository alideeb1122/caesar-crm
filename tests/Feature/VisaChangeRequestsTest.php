<?php

namespace Tests\Feature;

use App\Finance\FinanceNotifications;
use App\Finance\FinanceRoutes;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Visa\VisaChangeRequests;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\LegacyVisaCashHistory;
use Tests\Support\LegacyVisaChangeProposals;
use Tests\Support\LegacyVisaInitialApproval;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

/**
 * Real MariaDB operational change commands and the approved_change finance snapshot written by acceptance. Requests are
 * created by the real create service and made ready by fixture only (no application path marks files available); finance
 * recipients are configured through the real settings service. Head A is the staff fixture; the others join VISA.
 * D-255 (V-BASIC2): a ready request then passes the historical initial approval (legacy fixture) with a real request route before any proposal,
 * so its queued request notice is the baseline; finance assertions are scoped to the approved_change notice under test.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaChangeRequestsTest extends StaffSetupTestCase
{
    use LegacyVisaCashHistory;
    use LegacyVisaChangeProposals;
    use LegacyVisaInitialApproval;

    private const CHILDREN = [
        'finance_recipients', 'finance_notification_attachments', 'finance_notifications', 'finance_routes',
        'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_proposals', 'visa_change_requests',
        'visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
    ];

    private const CATALOG = ['visa_services', 'visa_types', 'visa_suppliers', 'visa_countries'];

    /** Rows compared before and after every refused command. */
    private const OBSERVED = [
        'visa_requests' => 'id', 'visa_travelers' => 'id', 'visa_request_versions' => 'id', 'visa_change_requests' => 'id',
        'visa_change_proposals' => 'id', 'visa_review_fields' => 'id', 'visa_active_review_guards' => 'visa_request_id',
        'visa_state_transitions' => 'id', 'command_attempts' => 'id', 'audit_events' => 'id', 'finance_notifications' => 'id',
        'finance_recipients' => 'id', 'finance_notification_attachments' => 'id', 'outbox_events' => 'id',
    ];

    private const AUDIT_KEYS = [
        'public_id', 'proposal_number', 'proposal_state', 'change_state', 'base_version', 'field_keys', 'version', 'claimed_at', 'finance_notification_id',
    ];

    private VisaChangeRequests $changes;

    private string $files;

    private array $catalog = [];

    private array $employee;

    private array $employeeB;

    private array $headB;

    private int $keys = 0;

    /** @var array<string, int> public ID => request notice of its initial approval */
    private array $initial = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([...self::CHILDREN, ...self::CATALOG] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-visa-change-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);

        $this->activeStaff('department_head');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->employee = $this->member('employee', 'employee@example.test');
        $this->employeeB = $this->member('employee', 'second-employee@example.test');
        $this->headB = $this->member('department_head', 'second-head@example.test');
        $this->seedCatalog();
        $this->changes = app(VisaChangeRequests::class);
        $this->recipient('request-baseline@example.test', 'request');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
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

    /** Another active, signed-in member of the VISA department through the real account services. */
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

    private function seedCatalog(): void
    {
        $times = ['created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')];
        $item = fn (string $ar, ?string $en, array $extra = []) => ['name_ar' => $ar, 'name_en' => $en, 'normalized_name' => $ar, 'status' => 'active', 'display_order' => 1] + $extra + $times;
        $this->catalog['country'] = $this->database->table('visa_countries')->insertGetId($item('الأردن', 'Jordan'));
        $this->catalog['type'] = $this->database->table('visa_types')->insertGetId($item('سياحية', 'Tourist', ['country_id' => $this->catalog['country']]));
        $this->catalog['supplier'] = $this->database->table('visa_suppliers')->insertGetId($item('مورد معتمد', 'Supplier'));
        $this->catalog['otherSupplier'] = $this->database->table('visa_suppliers')->insertGetId($item('مورد بديل', null));
    }

    /** A real employee-created request; ready() is the only fixture that stands in for the future scanner. */
    private function request(bool $ready = true, ?array $creator = null): string
    {
        $uploads = [];
        foreach (['passport.png' => 'png', 'form.pdf' => 'pdf'] as $name => $type) {
            $path = $this->files.'/in/'.bin2hex(random_bytes(8));
            file_put_contents($path, VisaPendingUploadsTest::bytes($type));
            $uploads[] = new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
        }
        $publicId = app(VisaRequestCreation::class)->create(($creator ?? $this->employee)['session'], $this->key(), VisaRequestInputTest::valid([
            'country_id' => (string) $this->catalog['country'], 'visa_type_id' => (string) $this->catalog['type'],
            'supplier_id' => (string) $this->catalog['supplier'], 'passports' => ['n1234567', 'P 765 4321'],
        ]), $uploads)['public_id'];
        if ($ready) {
            $this->ready($publicId);
        }

        return $publicId;
    }

    /** Scanner stand-in, then the historical D-255 initial lock (legacy fixture) that these change tests start from. */
    private function ready(string $publicId): void
    {
        $this->available($publicId);
        $this->initial[$publicId] = $this->legacyInitialApproval($this->staffSession, $publicId, $this->key(), 1)['finance_notification_id'];
    }

    private function available(string $publicId): void
    {
        $id = $this->requestId($publicId);
        $this->database->table('visa_requests')->where('id', $id)->update(['preparation_status' => 'ready']);
        $this->database->table('visa_attachments')->where('visa_request_id', $id)
            ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    /** The approved_change notice under test; the request notice of the initial approval is the separate baseline. */
    private function changeNotice(): object
    {
        return $this->database->table('finance_notifications')->where('event_type', 'approved_change')->sole();
    }

    private function requestId(string $publicId): int
    {
        return (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
    }

    private function key(): string
    {
        return 'change-key-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    /** Opens an approved_change recipient period through the real settings service. */
    private function recipient(string $email, string $event = 'approved_change'): int
    {
        return app(FinanceRoutes::class)->add($this->staffSession, $this->key(), ['event_type' => $event, 'email' => $email])['id'];
    }

    private function propose(string $publicId, array $values, array $extra = [], ?string $key = null): array
    {
        return $this->changes->propose($this->employee['session'], $publicId, $key ?? $this->key(), ['expected_version' => 1, 'values' => $values] + $extra);
    }

    private function expected(int $proposal, int $version = 1): array
    {
        return ['expected_proposal' => $proposal, 'expected_version' => $version];
    }

    private function outcome(string $publicId, int $proposal, string $state, int $version = 1, bool $replayed = false): array
    {
        return ['public_id' => $publicId, 'proposal_number' => $proposal, 'state' => $state, 'version' => $version, 'replayed' => $replayed];
    }

    /** Proposed by the creator and claimed by head A. */
    private function awaitingDecision(string $publicId, array $values, array $extra = []): void
    {
        $this->propose($publicId, $values, $extra);
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
    }

    private function change(string $publicId): object
    {
        return $this->database->table('visa_change_requests')->where('visa_request_id', $this->requestId($publicId))->first();
    }

    private function proposal(string $publicId, int $number): object
    {
        return $this->database->table('visa_change_proposals')->where('change_request_id', $this->change($publicId)->id)->where('proposal_number', $number)->first();
    }

    /** @return array<string, array{0: int, 1: ?string}> field key => [is_flagged, reviewer_note] */
    private function fields(object $proposal): array
    {
        return $this->database->table('visa_review_fields')->where('proposal_id', $proposal->id)->orderBy('display_order')->get()
            ->mapWithKeys(fn (object $row): array => [$row->field_key => [(int) $row->is_flagged, $row->reviewer_note]])->all();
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
        $this->assertSame($before, $this->observed());
    }

    public function test_propose_reject_resubmit_and_accept_keep_history_lock_the_version_and_snapshot_finance_once(): void
    {
        $publicId = $this->request();
        $requestId = $this->requestId($publicId);
        $routeB = $this->recipient('finance-b@example.test');
        $this->recipient('finance-a@example.test');
        $this->recipient('other-event@example.test', 'request');
        $ended = $this->recipient('ended@example.test');
        app(FinanceRoutes::class)->end($this->staffSession, $this->key(), $ended);
        $original = $this->database->table('visa_requests')->where('id', $requestId)->first();
        $approvedFiles = $this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->value('attachment_ids_snapshot');

        $this->assertSame($this->outcome($publicId, 1, 'awaiting_head'), $this->propose($publicId,
            ['status' => 'issued', 'supplier_id' => (string) $this->catalog['otherSupplier']], ['employee_note' => "ملاحظة أولى\r\n  ثانية\t"]));
        $first = $this->proposal($publicId, 1);
        $this->assertSame(['pending', "ملاحظة أولى\nثانية", $approvedFiles], [$first->state, $first->employee_note, $first->attachment_ids_snapshot]);
        $this->assertSame(['supplier_id' => [0, null], 'status' => [0, null]], $this->fields($first));
        $this->assertSame((array) $original, (array) $this->database->table('visa_requests')->where('id', $requestId)->first());
        $this->assertSame((int) $this->change($publicId)->id, (int) $this->database->table('visa_active_review_guards')->where('visa_request_id', $requestId)->value('change_request_id'));
        $this->refused(fn () => app(VisaEntryCorrection::class)->returnForCorrection($this->staffSession, $publicId, $this->key(),
            ['expected_version' => 1, 'reason' => 'تصحيح', 'fields' => ['phone' => null]]), ValidationException::class, 'review');

        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_employee'), $this->changes->reject($this->staffSession, $publicId, $this->key(),
            $this->expected(1) + ['reason' => 'المورد لا يطابق الجواز', 'fields' => ['supplier_id' => 'المورد كما في الجواز']]));
        $first = $this->proposal($publicId, 1);
        $this->assertSame(['rejected', 'المورد لا يطابق الجواز'], [$first->state, $first->decision_reason]);
        // S19: a flagged supplier opens both of its forms.
        $this->assertSame(['supplier_id' => [1, 'المورد كما في الجواز'], 'status' => [0, null], 'custom_supplier_name' => [1, null]], $this->fields($first));
        // The unchanged custom name is flagged through its own row recording the approved value on both sides.
        $this->assertSame(['null', 'null'], array_values((array) $this->database->table('visa_review_fields')->where('proposal_id', $first->id)->where('field_key', 'custom_supplier_name')->first(['before_value', 'proposed_value'])));
        $this->assertSame(['rejected', null], [$this->change($publicId)->state, $this->change($publicId)->claimed_by_user_id]);
        $this->assertSame(1, $this->database->table('visa_active_review_guards')->where('visa_request_id', $requestId)->count());

        $resubmit = fn (array $values) => $this->changes->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => $values]);
        $this->refused(fn () => $resubmit(['custom_supplier_name' => 'مورد خارجي', 'status' => 'cancelled']), ValidationException::class, 'status');
        $this->refused(fn () => $resubmit(['status' => 'cancelled']), ValidationException::class, 'supplier_id');
        $this->refused(fn () => $resubmit(['supplier_id' => '', 'custom_supplier_name' => 'مورد خارجي', 'phone' => '0999111222']), ValidationException::class, 'phone');
        $this->assertSame($this->outcome($publicId, 2, 'awaiting_head'), $resubmit(['supplier_id' => '', 'custom_supplier_name' => 'مورد خارجي']));
        $second = $this->proposal($publicId, 2);
        $snapshot = json_decode($second->proposed_snapshot, true);
        // The unflagged status comes from the previous proposal, not from the approved version.
        $this->assertSame(['issued', null, 'مورد خارجي', null], [$snapshot['status'], $snapshot['supplier_id'], $snapshot['custom_supplier_name'], $second->employee_note]);
        $this->assertSame(['N1234567', 'P7654321'], json_decode($second->traveler_passports_snapshot, true));
        $this->assertSame(['supplier_id' => [0, null], 'custom_supplier_name' => [0, null], 'status' => [0, null]], $this->fields($second));
        $this->assertSame(['rejected', 'المورد لا يطابق الجواز'], [$this->proposal($publicId, 1)->state, $this->proposal($publicId, 1)->decision_reason]);
        $this->assertSame(['awaiting_head', null, null], [$this->change($publicId)->state, $this->change($publicId)->decision_reason, $this->change($publicId)->decided_at]);

        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(2));
        $acceptKey = $this->key();
        $this->assertSame($this->outcome($publicId, 2, 'approved', 2), $this->changes->accept($this->staffSession, $publicId, $acceptKey, $this->expected(2)));

        $request = $this->database->table('visa_requests')->where('id', $requestId)->first();
        $this->assertSame(['issued', null, 'مورد خارجي', 2, $original->initial_notes, $original->customer_name],
            [$request->status, $request->supplier_id, $request->custom_supplier_name, (int) $request->current_version, $request->initial_notes, $request->customer_name]);
        $this->assertSame(['n1234567', 'P 765 4321'], $this->database->table('visa_travelers')->where('visa_request_id', $requestId)->orderBy('display_order')->pluck('passport_number')->all());
        $version = $this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->where('version_number', 2)->first();
        $this->assertNotNull($version->locked_at);
        $this->assertSame(['change_proposal', (int) $second->id, (int) $this->staff['id'], $approvedFiles], [$version->source_kind, (int) $version->source_id, (int) $version->approved_by_user_id, $version->attachment_ids_snapshot]);
        $this->assertSame('issued', json_decode($version->approved_snapshot, true)['status']);
        $transition = $this->database->table('visa_state_transitions')->where('visa_request_id', $requestId)->where('event_type', 'change_approved')->first();
        $command = $this->database->table('command_attempts')->where('idempotency_key', $acceptKey)->first();
        $this->assertSame(['submitted', 'issued', 'change_proposal', (int) $second->id, 'department_head', (int) $command->id],
            [$transition->from_status, $transition->to_status, $transition->source_kind, (int) $transition->source_id, $transition->actor_role_snapshot, (int) $transition->command_id]);
        $this->assertSame(['approved', 'approved'], [$this->proposal($publicId, 2)->state, $this->change($publicId)->state]);
        $this->assertSame(0, $this->database->table('visa_active_review_guards')->count());

        $notification = $this->changeNotice();
        $this->assertSame([$requestId, 2, (int) $this->staff['department'], $this->employee['id'], 'approved_change', "visa_request:$requestId:v2:approved_change", 'queued', null, $this->initial[$publicId], null],
            [(int) $notification->visa_request_id, (int) $notification->record_version, (int) $notification->department_id, (int) $notification->creator_user_id,
                $notification->event_type, $notification->event_key, $notification->status, $notification->delivered_at, (int) $notification->previous_notification_id, $notification->superseded_by_id]);
        $this->assertSame([['finance-a@example.test', 'queued'], ['finance-b@example.test', 'queued']], $this->database->table('finance_recipients')
            ->where('finance_notification_id', $notification->id)->orderBy('email_snapshot')->get()->map(fn ($row) => [$row->email_snapshot, $row->delivery_status])->all());
        $files = $this->database->table('visa_attachments')->whereIn('id', json_decode($approvedFiles, true))->orderBy('id')->get()->map(fn ($file) => [(int) $file->id, $file->safe_name, $file->sha256])->all();
        $this->assertSame($files, $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notification->id)->orderBy('visa_attachment_id')
            ->get()->map(fn ($file) => [(int) $file->visa_attachment_id, $file->filename_snapshot, $file->sha256_snapshot])->all());
        $payload = json_decode($notification->payload_snapshot, true);
        $this->assertContains('custom_supplier_name', array_keys($payload['changes']));
        $this->assertSame([], array_intersect(['customer_name', 'phone', 'passports', 'sale_amount'], array_keys($payload['changes'])));
        $this->assertSame(['before' => 'submitted', 'after' => 'issued'], $payload['changes']['status']);
        $this->assertSame([$publicId, 2, 1, ['N1234567', 'P7654321'], '100.500'], [$payload['public_id'], $payload['record_version'], $payload['previous_version'], $payload['record']['passports'], $payload['record']['profit_amount']]);
        $this->assertSame(0, $this->database->table('outbox_events')->count());

        // Recipient settings changed later never rewrite the fixed snapshot.
        app(FinanceRoutes::class)->end($this->staffSession, $this->key(), $routeB);
        $this->recipient('finance-c@example.test');
        $this->assertSame(2, $this->database->table('finance_recipients')->where('finance_notification_id', $notification->id)->count());

        // The version is locked: the ordinary employee path and entry correction are closed.
        $this->refused(fn () => $this->changes->propose($this->employee['session'], $publicId, $this->key(), ['expected_version' => 2, 'values' => ['status' => 'cancelled']]), ValidationException::class, 'review');
        $this->refused(fn () => app(VisaEntryCorrection::class)->returnForCorrection($this->staffSession, $publicId, $this->key(),
            ['expected_version' => 2, 'reason' => 'تصحيح', 'fields' => ['phone' => null]]), ValidationException::class, 'review');

        $audits = $this->database->table('audit_events')->where('event_type', 'like', 'visa_change.%')->orderBy('id')->get();
        $this->assertSame(['visa_change.proposed', 'visa_change.claimed', 'visa_change.rejected', 'visa_change.resubmitted', 'visa_change.claimed', 'visa_change.approved'], $audits->pluck('event_type')->all());
        foreach ($audits as $audit) {
            $after = json_decode($audit->after_json, true);
            $this->assertSame([], array_diff(array_keys($after), self::AUDIT_KEYS), $audit->event_type);
            $this->assertStringNotContainsString('ملاحظة', $audit->after_json);
            $this->assertStringNotContainsString('الجواز', $audit->after_json);
            $this->assertStringNotContainsString('عميل', $audit->after_json);
        }
        $this->assertSame((int) $notification->id, json_decode($audits->last()->after_json, true)['finance_notification_id']);
    }

    public function test_refundable_rejection_needs_both_refund_amounts_and_keeps_the_original_sale_and_cost(): void
    {
        $publicId = $this->request();
        $this->recipient('finance@example.test');
        $this->refused(fn () => $this->propose($publicId, ['status' => 'rejected']), ValidationException::class, 'refund_to_customer');
        $this->refused(fn () => $this->propose($publicId, ['status' => 'rejected', 'refund_to_customer' => '80']), ValidationException::class, 'refund_from_supplier');
        $this->refused(fn () => $this->propose($publicId, ['status' => 'rejected', 'refund_to_customer' => '', 'refund_from_supplier' => '5']), ValidationException::class, 'refund_to_customer');
        foreach ([80.5, '-1', '1.2345', '1e3', ' 5'] as $bad) {
            $this->refused(fn () => $this->propose($publicId, ['status' => 'rejected', 'refund_to_customer' => $bad, 'refund_from_supplier' => '5']), ValidationException::class, 'refund_to_customer');
        }
        $this->refused(fn () => $this->propose($publicId, ['status' => 'issued', 'refund_to_customer' => '1', 'refund_from_supplier' => '']), ValidationException::class, 'refund_to_customer');
        $this->assertSame(0, $this->database->table('visa_change_requests')->count());

        $this->awaitingDecision($publicId, ['status' => 'rejected', 'refund_to_customer' => '100', 'refund_from_supplier' => '60.25']);
        $first = json_decode($this->proposal($publicId, 1)->proposed_snapshot, true);
        $this->assertSame(['rejected', '100.500', '0.000', '100.000', '60.250'],
            [$first['status'], $first['sale_amount'], $first['cost_amount'], $first['refund_to_customer'], $first['refund_from_supplier']]);
        $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(1));

        $request = $this->database->table('visa_requests')->where('id', $this->requestId($publicId))->first();
        $this->assertSame(['rejected', '100.500', '0.000', '100.000', '60.250'],
            [$request->status, $request->sale_amount, $request->cost_amount, $request->refund_to_customer, $request->refund_from_supplier]);
        $version = json_decode($this->database->table('visa_request_versions')->where('visa_request_id', $request->id)->where('version_number', 2)->value('approved_snapshot'), true);
        $this->assertSame(['100.500', '0.000', '100.000', '60.250'], [$version['sale_amount'], $version['cost_amount'], $version['refund_to_customer'], $version['refund_from_supplier']]);
        $this->assertArrayNotHasKey('refund_to_customer', json_decode($this->database->table('visa_request_versions')->where('visa_request_id', $request->id)->where('version_number', 1)->value('approved_snapshot'), true));
        $payload = json_decode($this->changeNotice()->payload_snapshot, true);
        $this->assertSame([
            'status' => ['before' => 'submitted', 'after' => 'rejected'], 'refund_to_customer' => ['before' => null, 'after' => '100.000'],
            'refund_from_supplier' => ['before' => null, 'after' => '60.250'], 'refund_result_amount' => ['before' => null, 'after' => '-39.750'],
        ], $payload['changes']);
        $this->assertSame(['100.500', '0.000', '100.500', '-39.750'],
            [$payload['record']['sale_amount'], $payload['record']['cost_amount'], $payload['record']['profit_amount'], $payload['record']['refund_result_amount']]);
    }

    public function test_leaving_a_refundable_rejection_clears_the_pair_while_versions_keep_it(): void
    {
        $publicId = $this->request();
        $this->recipient('finance@example.test');
        $this->awaitingDecision($publicId, ['status' => 'rejected', 'refund_to_customer' => '10', 'refund_from_supplier' => '12']);
        $this->changes->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + ['reason' => 'الحالة خاطئة', 'fields' => ['status' => null]]);
        // A flagged status flags its refund pair so the corrected status can carry or drop it.
        $this->assertSame(['status' => [1, null], 'refund_to_customer' => [1, null], 'refund_from_supplier' => [1, null]], $this->fields($this->proposal($publicId, 1)));
        $this->refused(fn () => $this->changes->resubmit($this->employee['session'], $publicId, $this->key(),
            $this->expected(1) + ['values' => ['status' => 'issued', 'refund_to_customer' => '10']]), ValidationException::class, 'refund_to_customer');
        $this->changes->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['status' => 'issued', 'refund_to_customer' => '', 'refund_from_supplier' => null]]);
        $second = json_decode($this->proposal($publicId, 2)->proposed_snapshot, true);
        $this->assertSame(['issued', null, null], [$second['status'], $second['refund_to_customer'], $second['refund_from_supplier']]);
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(2));
        $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(2));
        $request = $this->database->table('visa_requests')->where('id', $this->requestId($publicId))->first();
        $this->assertSame(['issued', null, null], [$request->status, $request->refund_to_customer, $request->refund_from_supplier]);
        $this->assertArrayNotHasKey('refund_to_customer', json_decode($this->changeNotice()->payload_snapshot, true)['changes']);
    }

    public function test_employee_cannot_propose_refund_alone_but_head_can_return_its_wrong_amount(): void
    {
        $publicId = $this->request();
        $this->refused(fn () => $this->propose($publicId, ['refund_to_customer' => '10']), ValidationException::class, 'refund_to_customer');
        $this->awaitingDecision($publicId, ['status' => 'rejected', 'refund_to_customer' => '10', 'refund_from_supplier' => '12']);
        $this->changes->reject($this->staffSession, $publicId, $this->key(),
            $this->expected(1) + ['reason' => 'راجع الاسترداد', 'fields' => ['refund_to_customer' => null]]);
        $this->assertSame([1, null], $this->fields($this->proposal($publicId, 1))['refund_to_customer']);
    }

    public function test_status_only_flag_lets_the_creator_enter_a_new_refundable_rejection_and_replays_keep_the_outcome(): void
    {
        $publicId = $this->request();
        $this->recipient('finance@example.test');
        $this->awaitingDecision($publicId, ['status' => 'issued']);
        // A review flagged before S15-VISA-FIN has only its status row; the refund pair follows it.
        $this->changes->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + ['reason' => 'مرفوض', 'fields' => ['status' => null]]);
        $this->database->table('visa_review_fields')->where('proposal_id', $this->proposal($publicId, 1)->id)->whereIn('field_key', ['refund_to_customer', 'refund_from_supplier'])->delete();
        $this->refused(fn () => $this->changes->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['status' => 'rejected']]),
            ValidationException::class, 'refund_to_customer');
        $key = $this->key();
        $payload = $this->expected(1) + ['values' => ['status' => 'rejected', 'refund_to_customer' => '7.5', 'refund_from_supplier' => '9']];
        $first = $this->changes->resubmit($this->employee['session'], $publicId, $key, $payload);
        $this->assertTrue($this->changes->resubmit($this->employee['session'], $publicId, $key, $payload)['replayed']);
        $this->assertSame($first['proposal_number'], 2);
        $this->refused(fn () => $this->changes->resubmit($this->employee['session'], $publicId, $key,
            ['values' => ['status' => 'rejected', 'refund_to_customer' => '7.5', 'refund_from_supplier' => '9.1']] + $payload), ValidationException::class, 'idempotency_key');
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(2));
        $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(2));
        $request = $this->database->table('visa_requests')->where('id', $this->requestId($publicId))->first();
        $this->assertSame(['rejected', '7.500', '9.000', '100.500'], [$request->status, $request->refund_to_customer, $request->refund_from_supplier, $request->sale_amount]);
    }

    public function test_a_rejection_approved_before_the_refund_pair_stays_unrecorded_and_the_schema_holds_the_pair_to_the_status(): void
    {
        $publicId = $this->request();
        $this->recipient('finance@example.test');
        $this->awaitingDecision($publicId, ['status' => 'rejected', 'refund_to_customer' => '1', 'refund_from_supplier' => '2']);
        $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $id = $this->requestId($publicId);
        // The shape of a rejection approved before S15-VISA-FIN: no refund keys in its snapshot, no stored pair.
        $version = $this->database->table('visa_request_versions')->where('visa_request_id', $id)->where('version_number', 2);
        $this->database->table('visa_request_versions')->where('visa_request_id', $id)->where('version_number', 2)
            ->update(['approved_snapshot' => json_encode(array_diff_key(json_decode($version->value('approved_snapshot'), true), array_flip(['refund_to_customer', 'refund_from_supplier'])))]);
        $this->database->table('visa_requests')->where('id', $id)->update(['refund_to_customer' => null, 'refund_from_supplier' => null]);
        $before = $this->database->table('visa_requests')->where('id', $id)->first();
        $this->assertSame('rejected', $before->status);

        foreach ([['refund_to_customer' => '1.000', 'refund_from_supplier' => null], ['refund_to_customer' => '-1', 'refund_from_supplier' => '1']] as $bad) {
            try {
                $this->database->table('visa_requests')->where('id', $id)->update($bad);
                $this->fail('The refund CHECK accepted an incoherent pair.');
            } catch (QueryException) {
            }
        }
        $this->database->table('visa_requests')->where('id', $id)->update(['status' => 'issued', 'refund_to_customer' => null, 'refund_from_supplier' => null]);
        try {
            $this->database->table('visa_requests')->where('id', $id)->update(['refund_to_customer' => '1', 'refund_from_supplier' => '1']);
            $this->fail('The refund CHECK accepted a pair on another status.');
        } catch (QueryException) {
        }
        $this->database->table('visa_requests')->where('id', $id)->update(['status' => 'rejected']);
        $this->assertNull($this->database->table('visa_requests')->where('id', $id)->value('refund_to_customer'));
    }

    public function test_currency_only_change_needs_acknowledgement_and_acknowledgement_is_refused_otherwise(): void
    {
        $publicId = $this->request();
        $this->recipient('finance@example.test');
        // S19: an employee can no longer propose a currency or amount change at all, acknowledged or not.
        $this->refused(fn () => $this->propose($publicId, ['currency_code' => 'JOD']), ValidationException::class, 'currency_code');
        $this->refused(fn () => $this->propose($publicId, ['currency_code' => 'JOD', 'sale_amount' => '70'], ['currency_only_confirmed' => true]), ValidationException::class, 'sale_amount');
        $this->refused(fn () => $this->propose($publicId, ['currency_code' => 'JOD'], ['currency_only_confirmed' => 'yes']), ValidationException::class, 'currency_only_confirmed');
        // A currency-only proposal recorded before S19 keeps its acknowledgement rule and stays decidable as stored.
        $this->assertThrows(fn () => $this->legacyProposal($this->employee['session'], $publicId, ['currency_code' => 'JOD']), ValidationException::class);
        $this->legacyProposal($this->employee['session'], $publicId, ['currency_code' => 'JOD'], true);
        $snapshot = json_decode($this->proposal($publicId, 1)->proposed_snapshot, true);
        $this->assertSame(['JOD', '100.500', '0.000'], [$snapshot['currency_code'], $snapshot['sale_amount'], $snapshot['cost_amount']]);
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->assertSame($this->outcome($publicId, 1, 'approved', 2), $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(1)));
        $request = $this->database->table('visa_requests')->where('id', $this->requestId($publicId))->first();
        $this->assertSame(['JOD', '100.500', '0.000', 2], [$request->currency_code, $request->sale_amount, $request->cost_amount, (int) $request->current_version]);
    }

    public static function invalidProposals(): array
    {
        return [
            'same status only' => [['values' => ['status' => 'submitted']], 'values'],
            'unchanged supplier' => [['values' => ['supplier_id' => '#current']], 'values'],
            // S19: every entry field, the file set and the amounts are closed to a new employee proposal, even with a valid value.
            'closed entry field' => [['values' => ['customer_name' => 'عميل آخر']], 'customer_name'],
            'closed field beside an allowed one' => [['values' => ['status' => 'issued', 'passports' => ['N1234567']]], 'passports'],
            'closed file set' => [['values' => ['attachments' => [999999999]]], 'attachments'],
            'closed payment' => [['values' => ['payment_status' => 'on_account']], 'payment_status'],
            'profit is derived' => [['values' => ['profit_amount' => '5']], 'values.profit_amount'],
            'identity is not a field' => [['values' => ['public_id' => 'VIS-000001']], 'values.public_id'],
            'unknown status' => [['values' => ['status' => 'approved']], 'status'],
            'invalid entry value' => [['values' => ['sale_amount' => '1.2345']], 'sale_amount'],
            'inactive new choice' => [['values' => ['supplier_id' => '#inactive']], 'supplier_id'],
            'values as a list' => [['values' => ['issued']], 'values'],
            'empty values' => [['values' => []], 'values'],
            'stale version' => [['expected_version' => 2, 'values' => ['status' => 'issued']], 'expected_version'],
            'note of another type' => [['values' => ['status' => 'issued'], 'employee_note' => ['x']], 'employee_note'],
            'unsafe note' => [['values' => ['status' => 'issued'], 'employee_note' => "ملاحظة\u{202E}"], 'employee_note'],
            'unknown payload key' => [['values' => ['status' => 'issued'], 'attachment_ids' => [1]], 'attachment_ids'],
        ];
    }

    #[DataProvider('invalidProposals')]
    public function test_invalid_proposals_write_nothing(array $payload, string $field): void
    {
        $publicId = $this->request();
        if (($payload['values']['supplier_id'] ?? null) === '#inactive') {
            $this->database->table('visa_suppliers')->where('id', $this->catalog['otherSupplier'])->update(['status' => 'inactive']);
            $payload['values']['supplier_id'] = (string) $this->catalog['otherSupplier'];
        }
        if (($payload['values']['supplier_id'] ?? null) === '#current') {
            $payload['values']['supplier_id'] = (string) $this->catalog['supplier'];
        }
        $this->refused(fn () => $this->changes->propose($this->employee['session'], $publicId, $this->key(), $payload + ['expected_version' => 1]), ValidationException::class, $field);
    }

    public static function brokenFiles(): array
    {
        return ['pending' => ['pending'], 'quarantined' => ['quarantined'], 'removed' => ['removed'], 'foreign' => ['foreign'], 'preparing' => ['preparing']];
    }

    #[DataProvider('brokenFiles')]
    public function test_decisions_require_real_readiness_of_the_retained_files(string $variant): void
    {
        $publicId = $this->request();
        $requestId = $this->requestId($publicId);
        $this->recipient('finance@example.test');
        $this->awaitingDecision($publicId, ['status' => 'issued']);
        $file = $this->database->table('visa_attachments')->where('visa_request_id', $requestId)->orderBy('id')->first();
        match ($variant) {
            'pending' => $this->database->table('visa_attachments')->where('id', $file->id)->update(['scan_status' => 'pending_scan', 'scanned_at' => null, 'available_at' => null]),
            'quarantined' => $this->database->table('visa_attachments')->where('id', $file->id)->update(['scan_status' => 'quarantined']),
            'removed' => $this->database->table('visa_attachments')->where('id', $file->id)
                ->update(['scan_status' => 'removed', 'removed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'removed_by_user_id' => $this->employee['id']]),
            'foreign' => $this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->update(['attachment_ids_snapshot' => json_encode([
                $file->id, $this->database->table('visa_attachments')->where('visa_request_id', $this->requestId($this->request()))->value('id'),
            ])]),
            'preparing' => $this->database->table('visa_requests')->where('id', $requestId)->update(['preparation_status' => 'preparing']),
        };
        $this->refused(fn () => $this->changes->claim($this->headB['session'], $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'attachments');
        $this->refused(fn () => $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'attachments');
        $this->refused(fn () => $this->changes->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + ['reason' => 'سبب', 'fields' => ['status' => null]]),
            ValidationException::class, 'attachments');
    }

    public function test_a_new_request_takes_its_first_update_directly_and_its_approval_notifies_finance_and_locks(): void
    {
        // S14 replaces the D-255 prerequisite: create -> the creator's update -> the head's decision -> finance.
        $this->recipient('finance@example.test');
        $publicId = $this->request(false);
        $requestId = $this->requestId($publicId);
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_head'), $this->propose($publicId, ['status' => 'issued', 'supplier_id' => (string) $this->catalog['otherSupplier']]));
        $this->assertNull($this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->value('locked_at'), 'proposing locks nothing');
        // Pending files keep the head from deciding until they are usable, as for every decision.
        $this->refused(fn () => $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'attachments');
        $this->available($publicId);
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->assertSame($this->outcome($publicId, 1, 'approved', 2), $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(1)));

        $request = $this->database->table('visa_requests')->where('id', $requestId)->first();
        $this->assertSame(['issued', (int) $this->catalog['otherSupplier'], 2], [$request->status, (int) $request->supplier_id, (int) $request->current_version]);
        $versions = $this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->orderBy('version_number')->get();
        $this->assertNull($versions[0]->locked_at, 'the created version stays as recorded');
        $this->assertNotNull($versions[1]->locked_at);
        $notice = $this->changeNotice();
        $this->assertSame([2, null], [(int) $notice->record_version, $notice->previous_notification_id]);
        $this->assertSame(0, $this->database->table('finance_notifications')->where('event_type', 'request')->count(), 'no initial request notice exists');
        $this->assertSame(['status', 'supplier_id'], array_values(array_intersect(['status', 'supplier_id'], array_keys(json_decode($notice->payload_snapshot, true)['changes']))));

        // Locked after the approved change, as in the old flow; the retired initial approval cannot reopen or notify anything.
        $this->refused(fn () => $this->changes->propose($this->employee['session'], $publicId, $this->key(), ['expected_version' => 2, 'values' => ['status' => 'cancelled']]),
            ValidationException::class, 'review');
        $this->refused(fn () => app(VisaInitialApproval::class)->approve($this->staffSession, $publicId, $this->key(), ['expected_version' => 2]), ValidationException::class, 'review');
        $fresh = $this->request(false);
        $this->available($fresh);
        $this->refused(fn () => app(VisaInitialApproval::class)->approve($this->staffSession, $fresh, $this->key(), ['expected_version' => 1]), ValidationException::class, 'review');
    }

    public function test_a_rejected_first_update_returns_to_the_creator_and_the_corrected_one_is_approved_once(): void
    {
        $this->recipient('finance@example.test');
        $publicId = $this->request(false);
        $this->available($publicId);
        $requestId = $this->requestId($publicId);
        $this->awaitingDecision($publicId, ['status' => 'issued', 'supplier_id' => (string) $this->catalog['otherSupplier']]);
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_employee'), $this->changes->reject($this->staffSession, $publicId, $this->key(),
            $this->expected(1) + ['reason' => 'المورد غير صحيح', 'fields' => ['supplier_id' => 'اختر المورد المعتمد']]));
        // Rejection writes no lock or finance notice; only the flagged field may be corrected, against the previous proposal.
        $this->assertNull($this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->value('locked_at'));
        $this->assertSame(0, $this->database->table('finance_notifications')->count());
        $resubmit = fn (array $values) => $this->changes->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => $values]);
        $this->refused(fn () => $resubmit(['supplier_id' => (string) $this->catalog['supplier'], 'status' => 'cancelled']), ValidationException::class, 'status');
        $this->assertSame($this->outcome($publicId, 2, 'awaiting_head'), $resubmit(['supplier_id' => (string) $this->catalog['supplier']]));
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(2));
        $this->assertSame($this->outcome($publicId, 2, 'approved', 2), $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(2)));

        $request = $this->database->table('visa_requests')->where('id', $requestId)->first();
        $this->assertSame(['issued', (int) $this->catalog['supplier'], 2], [$request->status, (int) $request->supplier_id, (int) $request->current_version]);
        $notice = $this->changeNotice();
        $this->assertSame(['status'], array_keys(json_decode($notice->payload_snapshot, true)['changes']), 'the corrected supplier equals the approved one');
        $this->refused(fn () => $this->changes->propose($this->employee['session'], $publicId, $this->key(), ['expected_version' => 2, 'values' => ['status' => 'cancelled']]),
            ValidationException::class, 'review');
    }

    public function test_only_a_never_locked_version_or_the_historical_initial_lock_opens_a_change(): void
    {
        // A lock without the historical request notice (here written directly) stays closed instead of being reopened.
        $stranded = $this->request(false);
        $this->available($stranded);
        $this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($stranded))->update(['locked_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->refused(fn () => $this->propose($stranded, ['status' => 'issued']), ValidationException::class, 'review');

        // The historical D-255 initial lock keeps the one change it opened (request() writes it through the legacy fixture).
        $legacy = $this->request();
        $this->assertSame($this->outcome($legacy, 1, 'awaiting_head'), $this->propose($legacy, ['status' => 'issued']));

        $empty = $this->request(false);
        $this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($empty))->update(['attachment_ids_snapshot' => '[]']);
        $this->refused(fn () => $this->propose($empty, ['status' => 'issued']), ValidationException::class, 'attachments');
    }

    public function test_acceptance_without_effective_recipients_is_refused_atomically_and_links_the_previous_notification(): void
    {
        $publicId = $this->request();
        $requestId = $this->requestId($publicId);
        $this->awaitingDecision($publicId, ['supplier_id' => (string) $this->catalog['otherSupplier']]);
        $accept = fn () => $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->refused($accept, ValidationException::class, 'finance_recipients');
        $this->recipient('request-only@example.test', 'request');
        app(FinanceRoutes::class)->end($this->staffSession, $this->key(), $this->recipient('ended@example.test'));
        $this->refused($accept, ValidationException::class, 'finance_recipients');

        $this->recipient('finance@example.test');
        // Historical delivered baseline: retain the old regression that accepting a change never rewrites an earlier delivery.
        // This service test seeds delivery history; SMTP delivery itself is exercised by FinanceDeliveryTest.
        $earlier = $this->initial[$publicId];
        $this->database->table('finance_notifications')->where('id', $earlier)->update([
            'status' => 'delivered', 'delivered_at' => DB::raw('UTC_TIMESTAMP(6)'), 'next_attempt_at' => null,
        ]);
        $this->assertSame($this->outcome($publicId, 1, 'approved', 2), $accept());
        $notification = $this->database->table('finance_notifications')->where('record_version', 2)->sole();
        $this->assertSame([$earlier, 'queued'], [(int) $notification->previous_notification_id, $notification->status]);
        $this->assertSame(['delivered', null], array_values((array) $this->database->table('finance_notifications')->where('id', $earlier)->first(['status', 'superseded_by_id'])));
        $this->assertSame(['finance@example.test'], $this->database->table('finance_recipients')->where('finance_notification_id', $notification->id)->pluck('email_snapshot')->all());
        // A supplier change is not a status transition.
        $this->assertSame(0, $this->database->table('visa_state_transitions')->where('visa_request_id', $requestId)->where('event_type', 'change_approved')->count());
        $this->assertSame('مورد بديل', $this->database->table('visa_requests')->where('id', $requestId)->value('supplier_name_ar_snapshot'));
    }

    public function test_a_real_notification_insert_failure_rolls_back_the_whole_acceptance(): void
    {
        $publicId = $this->request();
        $requestId = $this->requestId($publicId);
        $other = $this->requestId($this->request());
        $this->recipient('finance@example.test');
        $this->awaitingDecision($publicId, ['status' => 'issued']);
        // An out-of-band row already uses the event key, so the notification insert fails after the version, transition and guard writes.
        $this->database->table('finance_notifications')->insert([
            // approved_change at v1: the other request's real request notice already holds (other, 1, request) since D-255.
            'visa_request_id' => $other, 'record_version' => 1, 'department_id' => $this->staff['department'], 'creator_user_id' => $this->employee['id'],
            'event_type' => 'approved_change', 'event_key' => "visa_request:$requestId:v2:approved_change", 'payload_snapshot' => '{"public_id":"x"}',
            'status' => 'queued', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $before = $this->observed();
        try {
            $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(1));
            $this->fail('The duplicate event key must abort acceptance.');
        } catch (QueryException $error) {
            $this->assertSame('23000', $error->getCode());
        }
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertSame($before, $this->observed());
        $this->assertSame(['awaiting_head', (int) $this->staff['id']], [$this->change($publicId)->state, (int) $this->change($publicId)->claimed_by_user_id]);
    }

    public function test_same_key_replays_the_original_outcome_after_later_decisions_and_changed_payload_conflicts(): void
    {
        $publicId = $this->request();
        $this->recipient('finance@example.test');
        $proposeKey = $this->key();
        $payload = ['expected_version' => 1, 'values' => ['status' => 'issued'], 'employee_note' => 'ملاحظة'];
        $this->changes->propose($this->employee['session'], $publicId, $proposeKey, $payload);
        $claimKey = $this->key();
        $this->changes->claim($this->staffSession, $publicId, $claimKey, $this->expected(1));
        $rejectKey = $this->key();
        $reject = $this->expected(1) + ['reason' => 'سبب', 'fields' => ['status' => null]];
        $this->changes->reject($this->staffSession, $publicId, $rejectKey, $reject);
        $this->changes->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['status' => 'under_review']]);
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(2));
        $acceptKey = $this->key();
        $this->changes->accept($this->staffSession, $publicId, $acceptKey, $this->expected(2));

        $before = $this->observed();
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_head', 1, true), $this->changes->propose($this->employee['session'], $publicId, $proposeKey, $payload));
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_head', 1, true), $this->changes->claim($this->staffSession, $publicId, $claimKey, $this->expected(1)));
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_employee', 1, true), $this->changes->reject($this->staffSession, $publicId, $rejectKey, $reject));
        $this->assertSame($this->outcome($publicId, 2, 'approved', 2, true), $this->changes->accept($this->staffSession, $publicId, $acceptKey, $this->expected(2)));
        $this->assertSame($before, $this->observed());

        $this->refused(fn () => $this->changes->propose($this->employee['session'], $publicId, $proposeKey, ['employee_note' => 'أخرى'] + $payload), ValidationException::class, 'idempotency_key');
        $this->refused(fn () => $this->changes->accept($this->headB['session'], $publicId, $acceptKey, $this->expected(2)), ValidationException::class, 'review');

        // Authorization is always fresh: a replay by someone who is no longer a VISA head is refused. The role is part of the
        // staff session fingerprint, so the session itself is rejected (login) before the head check runs.
        $employeeRole = $this->database->table('users')->where('id', $this->employee['id'])->value('current_role_id');
        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_role_id' => $employeeRole]);
        $this->refused(fn () => $this->changes->accept($this->staffSession, $publicId, $acceptKey, $this->expected(2)), ValidationException::class, 'login');
    }

    public function test_only_the_creator_proposes_and_only_current_visa_heads_decide(): void
    {
        $publicId = $this->request();
        $this->refused(fn () => $this->changes->propose($this->staffSession, $publicId, $this->key(), ['expected_version' => 1, 'values' => ['status' => 'issued']]), AuthorizationException::class);
        $this->refused(fn () => $this->changes->propose($this->employeeB['session'], $publicId, $this->key(), ['expected_version' => 1, 'values' => ['status' => 'issued']]), AuthorizationException::class);
        $this->refused(fn () => $this->propose($publicId, ['status' => 'issued'], [], 'short'), ValidationException::class, 'idempotency_key');
        $this->propose($publicId, ['status' => 'issued']);
        foreach (['claim', 'accept', 'reject'] as $method) {
            $this->refused(fn () => $this->changes->{$method}($this->employee['session'], $publicId, $this->key(), []), AuthorizationException::class);
        }
        $this->refused(fn () => $this->changes->resubmit($this->staffSession, $publicId, $this->key(), []), AuthorizationException::class);
        $this->refused(fn () => $this->changes->claim($this->staffSession, 'VIS-999999', $this->key(), $this->expected(1)), AuthorizationException::class);
    }

    public function test_one_active_review_per_request_stale_views_and_wrong_steps_are_refused(): void
    {
        $publicId = $this->request();
        $this->recipient('finance@example.test');
        $this->propose($publicId, ['status' => 'issued']);
        $this->refused(fn () => $this->propose($publicId, ['status' => 'cancelled']), ValidationException::class, 'review');
        $this->refused(fn () => $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(2)), ValidationException::class, 'expected_proposal');
        $this->refused(fn () => $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(1, 2)), ValidationException::class, 'expected_version');
        $this->refused(fn () => $this->changes->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['status' => 'issued']]), ValidationException::class, 'review');
        $this->refused(fn () => $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'review');
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'visa_change.claimed')->count());
        $this->refused(fn () => $this->changes->claim($this->headB['session'], $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'review');
        $this->refused(fn () => $this->changes->accept($this->headB['session'], $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'review');
        $this->refused(fn () => $this->changes->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + ['reason' => ' ', 'fields' => ['status' => null]]), ValidationException::class, 'reason');
        $this->refused(fn () => $this->changes->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + ['reason' => 'سبب', 'fields' => []]), ValidationException::class, 'fields');
        $this->refused(fn () => $this->changes->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + ['reason' => 'سبب', 'fields' => ['attachment_ids' => null]]), ValidationException::class, 'fields.attachment_ids');

        // An entry correction round on another request (still never locked) leaves no change path there.
        $other = $this->request(false);
        $this->available($other);
        app(VisaEntryCorrection::class)->returnForCorrection($this->staffSession, $other, $this->key(), ['expected_version' => 1, 'reason' => 'تصحيح', 'fields' => ['phone' => null]]);
        $this->refused(fn () => $this->propose($other, ['status' => 'issued']), ValidationException::class, 'review');
        $this->assertSame($this->outcome($publicId, 1, 'approved', 2), $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(1)));
    }

    public function test_a_stored_pre_s19_proposal_is_returned_for_its_supplier_resubmitted_and_accepted_with_its_recorded_values(): void
    {
        $publicId = $this->request();
        $this->recipient('finance@example.test');
        // Recorded before S19: a refundable rejection together with a phone change the employee can no longer propose.
        $this->legacyProposal($this->employee['session'], $publicId, ['status' => 'rejected', 'refund_to_customer' => '80', 'refund_from_supplier' => '95.5', 'phone' => '0999111222']);
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        // The head can return an entry field, while this return opens only the supplier.
        $this->changes->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + ['reason' => 'المورد غير صحيح', 'fields' => ['supplier_id' => null]]);
        $this->assertSame(['phone' => [0, null], 'status' => [0, null], 'refund_to_customer' => [0, null], 'refund_from_supplier' => [0, null],
            'supplier_id' => [1, null], 'custom_supplier_name' => [1, null]], $this->fields($this->proposal($publicId, 1)));
        $this->refused(fn () => $this->changes->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['supplier_id' => (string) $this->catalog['otherSupplier'], 'phone' => null]]),
            ValidationException::class, 'phone');

        $this->assertSame($this->outcome($publicId, 2, 'awaiting_head'), $this->changes->resubmit($this->employee['session'], $publicId, $this->key(),
            $this->expected(1) + ['values' => ['supplier_id' => (string) $this->catalog['otherSupplier']]]));
        $second = $this->proposal($publicId, 2);
        $snapshot = json_decode($second->proposed_snapshot, true);
        // The recorded phone and refunds carry over from the stored proposal unchanged; nothing is reinterpreted.
        $this->assertSame(['rejected', '100.500', '80.000', '95.500', '0999111222', $this->catalog['otherSupplier']],
            [$snapshot['status'], $snapshot['sale_amount'], $snapshot['refund_to_customer'], $snapshot['refund_from_supplier'], $snapshot['phone'], (int) $snapshot['supplier_id']]);

        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(2));
        $this->assertSame($this->outcome($publicId, 2, 'approved', 2), $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(2)));
        $request = $this->database->table('visa_requests')->where('id', $this->requestId($publicId))->first();
        $this->assertSame(['rejected', '0999111222', '100.500', '80.000', '95.500', $this->catalog['otherSupplier']],
            [$request->status, $request->phone, $request->sale_amount, $request->refund_to_customer, $request->refund_from_supplier, (int) $request->supplier_id]);
        $changes = json_decode($this->changeNotice()->payload_snapshot, true)['changes'];
        $this->assertSame(['before' => null, 'after' => '15.500'], $changes['refund_result_amount']);
    }

    public function test_a_head_return_opens_only_the_flagged_entry_field_for_the_creator(): void
    {
        $publicId = $this->request();
        $this->legacyProposal($this->employee['session'], $publicId, ['customer_name' => 'اسم مقترح قديماً']);
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->legacyReturn($this->staffSession, $publicId, 'الاسم غير صحيح', ['customer_name' => 'كما في الجواز']);
        $this->assertSame(['customer_name' => [1, 'كما في الجواز']], $this->fields($this->proposal($publicId, 1)));
        foreach ([['customer_name' => 'اسم جديد', 'phone' => '0999111222'], ['status' => 'issued'], ['supplier_id' => (string) $this->catalog['otherSupplier']]] as $values) {
            $this->refused(fn () => $this->changes->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => $values]),
                ValidationException::class, array_key_exists('phone', $values) ? 'phone' : array_key_first($values));
        }
        // The flagged name alone can be corrected, without reopening the rest of the request.
        $this->assertSame(['rejected', 'الاسم غير صحيح'], [$this->proposal($publicId, 1)->state, $this->proposal($publicId, 1)->decision_reason]);
        $this->assertSame(1, $this->database->table('visa_active_review_guards')->where('visa_request_id', $this->requestId($publicId))->count());
        $this->assertSame($this->outcome($publicId, 2, 'awaiting_head'), $this->changes->resubmit($this->employee['session'], $publicId, $this->key(),
            $this->expected(1) + ['values' => ['customer_name' => 'اسم مصحح']]));
        $snapshot = json_decode($this->proposal($publicId, 2)->proposed_snapshot, true);
        $this->assertSame('اسم مصحح', $snapshot['customer_name']);
    }

    public function test_head_can_return_a_field_unchanged_by_the_employee_proposal(): void
    {
        $publicId = $this->request();
        $this->propose($publicId, ['status' => 'issued']);
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->refused(fn () => $this->changes->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + [
            'reason' => 'ملف خاطئ', 'fields' => ['attachments' => null],
        ]), ValidationException::class, 'fields.attachments');
        $this->changes->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + [
            'reason' => 'رقم الهاتف غير صحيح', 'fields' => ['phone' => 'صحح الرقم'],
        ]);
        $this->refused(fn () => $this->changes->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) +
            ['values' => ['phone' => '0999111222', 'status' => 'cancelled']]), ValidationException::class, 'status');
        $this->changes->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) +
            ['values' => ['phone' => '0999111222']]);
        $snapshot = json_decode($this->proposal($publicId, 2)->proposed_snapshot, true);
        $this->assertSame(['issued', '0999111222'], [$snapshot['status'], $snapshot['phone']]);
    }

    public function test_finance_snapshot_keeps_the_source_proposal_and_its_note_is_due_at_once_and_refuses_outside_a_transaction(): void
    {
        $publicId = $this->request();
        $this->recipient('finance@example.test');
        $this->awaitingDecision($publicId, ['status' => 'issued'], ['employee_note' => 'صدرت التأشيرة اليوم']);
        $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(1));

        $notification = $this->changeNotice();
        $this->assertSame(['queued', $notification->created_at], [$notification->status, $notification->next_attempt_at]);
        $payload = json_decode($notification->payload_snapshot, true);
        $this->assertSame([(int) $this->proposal($publicId, 1)->id, 'صدرت التأشيرة اليوم', (int) $this->staff['id']],
            [$payload['source_proposal_id'], $payload['employee_note'], $payload['approved_by_user_id']]);
        foreach ($this->database->table('audit_events')->where('event_type', 'like', 'visa_change.%')->pluck('after_json') as $after) {
            $this->assertStringNotContainsString('صدرت', $after);
        }
        $this->assertSame(0, $this->database->table('command_attempts')->where('payload_hash', 'not regexp', '^[0-9a-f]{64}$')->count());

        // Called publicly outside the approving transaction, the producer refuses before reading or writing anything.
        $before = $this->observed();
        $request = $this->database->table('visa_requests')->where('public_id', $publicId)->first();
        $actor = $this->database->table('users')->where('id', $this->staff['id'])->first();
        try {
            app(FinanceNotifications::class)->approvedChange($request, 2, $actor, $notification->created_at);
            $this->fail('The producer must refuse to run outside a transaction.');
        } catch (RuntimeException $error) {
            $this->assertSame('An approved change notification is written only inside the approving transaction.', $error->getMessage());
        }
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertSame($before, $this->observed());
    }

    public function test_invalid_utf8_and_non_finite_values_are_refused_and_a_valid_replay_survives_catalog_deactivation(): void
    {
        $publicId = $this->request();
        $this->refused(fn () => $this->propose($publicId, ['custom_supplier_name' => "\xC3\x28"]), ValidationException::class, 'values');
        $this->refused(fn () => $this->propose($publicId, ['status' => 'rejected', 'refund_to_customer' => INF, 'refund_from_supplier' => '1']), ValidationException::class, 'values');
        $this->refused(fn () => $this->propose($publicId, ['status' => 'rejected', 'refund_to_customer' => '1', 'refund_from_supplier' => NAN]), ValidationException::class, 'values');

        $key = $this->key();
        $values = ['supplier_id' => (string) $this->catalog['otherSupplier']];
        $this->propose($publicId, $values, [], $key);
        $this->database->table('visa_suppliers')->where('id', $this->catalog['otherSupplier'])->update(['status' => 'inactive']);
        $before = $this->observed();
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_head', 1, true), $this->propose($publicId, $values, [], $key));
        $this->assertSame($before, $this->observed());
    }

    public function test_a_request_of_another_department_and_owner_sessions_are_refused(): void
    {
        $publicId = $this->request();
        $this->propose($publicId, ['status' => 'issued']);
        $other = $this->database->table('departments')->insertGetId([
            'code' => 'VCROSS', 'name_ar' => 'قسم آخر', 'name_en' => 'Other department', 'status' => 'active', 'display_order' => 2,
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $this->database->table('visa_requests')->where('public_id', $publicId)->update(['department_id' => $other]);
        foreach (['claim', 'accept'] as $method) {
            $this->refused(fn () => $this->changes->{$method}($this->staffSession, $publicId, $this->key(), $this->expected(1)), AuthorizationException::class);
        }
        $this->refused(fn () => $this->changes->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + ['reason' => 'سبب', 'fields' => ['status' => null]]), AuthorizationException::class);
        $this->refused(fn () => $this->changes->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['status' => 'cancelled']]), AuthorizationException::class);
        $this->refused(fn () => $this->changes->propose($this->employee['session'], $publicId, $this->key(), ['expected_version' => 1, 'values' => ['status' => 'cancelled']]), AuthorizationException::class);

        // Owner last: a refused staff check forgets any staff state in the Owner session.
        $this->refused(fn () => $this->changes->propose($this->session, $publicId, $this->key(), ['expected_version' => 1, 'values' => ['status' => 'cancelled']]), ValidationException::class, 'login');
        $this->refused(fn () => $this->changes->claim($this->session, $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'login');
    }

    public function test_concurrent_claims_by_two_heads_record_one_claim_while_another_request_proceeds(): void
    {
        $contended = $this->request();
        $this->propose($contended, ['status' => 'issued']);
        $free = $this->request(true, $this->employeeB);

        $this->database->beginTransaction();
        try {
            $this->database->table('visa_requests')->where('public_id', $contended)->lockForUpdate()->first();
            $claims = [$this->worker($this->staffSession, 'claim', $contended, $this->expected(1)), $this->worker($this->headB['session'], 'claim', $contended, $this->expected(1))];
            foreach ($claims as $process) {
                $this->waitUntilReady($process);
            }
            $other = $this->worker($this->employeeB['session'], 'propose', $free, ['expected_version' => 1, 'values' => ['status' => 'issued']]);
            $other->wait();
            $this->assertSame($this->outcome($free, 1, 'awaiting_head'), json_decode($other->getOutput(), true), $other->getErrorOutput());
            usleep(500000);
            foreach ($claims as $process) {
                $this->assertTrue($process->isRunning(), 'Both claims wait for the request lock: '.$process->getErrorOutput().$process->getOutput());
            }
        } finally {
            $this->database->rollBack();
        }

        $results = [];
        foreach ($claims as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        }
        $won = array_values(array_filter($results, fn (array $result): bool => isset($result['state'])));
        $lost = array_values(array_filter($results, fn (array $result): bool => isset($result['errors'])));
        $this->assertSame([$this->outcome($contended, 1, 'awaiting_head')], $won);
        $this->assertCount(1, $lost);
        $this->assertArrayHasKey('review', $lost[0]['errors']);
        $this->assertContains((int) $this->change($contended)->claimed_by_user_id, [(int) $this->staff['id'], $this->headB['id']]);
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'visa_change.claimed')->count());
    }

    /** A real PHP worker using the given saved staff session on its own connection. */
    private function worker(Store $session, string $method, string $publicId, array $payload): Process
    {
        $session->save();
        $script = <<<'PHP'
            require getcwd().'/vendor/autoload.php';
            $app = require getcwd().'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            [, $sessionId, $directory, $timestamp, $method, $publicId, $key, $payload] = $argv;
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
                'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            ]));
            config()->set('session.driver', 'file');
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = '.(int) $timestamp);
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, $directory, 120));
            $session->setId($sessionId);
            $session->start();
            fwrite(STDERR, "READY\n");
            try {
                echo json_encode(app(App\Visa\VisaChangeRequests::class)->{$method}($session, $publicId, $key, json_decode($payload, true)));
            } catch (Illuminate\Validation\ValidationException $error) {
                echo json_encode(['errors' => $error->errors()]);
            }
            PHP;
        $timestamp = (string) $this->database->selectOne('SELECT UNIX_TIMESTAMP() AS now')->now;
        $process = new Process([PHP_BINARY, '-r', $script, $session->getId(), $this->sessionDirectory, $timestamp, $method, $publicId, $this->key(),
            json_encode($payload, JSON_THROW_ON_ERROR)], base_path(), ['APP_KEY' => config('app.key')], null, 60);
        $process->start();

        return $process;
    }

    private function waitUntilReady(Process $process): void
    {
        $deadline = microtime(true) + 20;
        while (! str_contains($process->getErrorOutput(), 'READY')) {
            if (! $process->isRunning() || microtime(true) >= $deadline) {
                $this->fail('Change worker did not become ready: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(10000);
        }
    }

    public function test_s14b_historical_cash_snapshot_changes_without_payment_edit_and_finance_sees_no_fabricated_cash_difference(): void
    {
        $publicId = $this->request();
        $requestId = $this->requestId($publicId);
        $this->recipient('finance-a@example.test');
        // History before S14-B: the row has no cash detail and the frozen version 1 snapshot has neither key.
        $this->database->table('visa_requests')->where('id', $requestId)->update(['cash_method' => null, 'cash_channel' => null]);
        $snapshot = json_decode($this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->value('approved_snapshot'), true);
        unset($snapshot['cash_method'], $snapshot['cash_channel']);
        $this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->update(['approved_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE)]);
        $this->assertSame('cash_customer', $snapshot['payment_status']);

        // S19: the employee cannot touch the payment group at all; the shared rules still infer nothing for stored history.
        $this->refused(fn () => $this->propose($publicId, ['cash_location' => 'erbil']), ValidationException::class, 'cash_location');
        $this->assertThrows(fn () => $this->legacyProposal($this->employee['session'], $publicId, ['cash_location' => 'erbil', 'cash_method' => 'transfer']), ValidationException::class);
        $this->assertSame(0, $this->database->table('visa_change_requests')->where('visa_request_id', $requestId)->count());

        // A status change that leaves the payment alone is still possible.
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_head'), $this->propose($publicId, ['status' => 'issued']));
        $this->changes->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->assertSame($this->outcome($publicId, 1, 'approved', 2), $this->changes->accept($this->staffSession, $publicId, $this->key(), $this->expected(1)));

        $request = $this->database->table('visa_requests')->where('id', $requestId)->first();
        $this->assertSame(['issued', 'cash_customer', null, null], [$request->status, $request->payment_status, $request->cash_method, $request->cash_channel]);
        $payload = json_decode($this->changeNotice()->payload_snapshot, true);
        $this->assertSame(['status'], array_keys($payload['changes']));
        $this->assertSame([null, null], [$payload['record']['cash_method'], $payload['record']['cash_channel']]);
        // The historical version 1 snapshot stays byte-for-byte as it was frozen.
        $this->assertSame(json_encode($snapshot, JSON_UNESCAPED_UNICODE), $this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->where('version_number', 1)->value('approved_snapshot'));
    }

    /**
     * S14-B3: change requests opened before S14-B (first proposal stored without cash detail) finish their old payment edit with
     * method and channel unrecorded and their flags unchanged; a new rejection flags the whole payment group before any write.
     */
    public function test_s14b3_pre_s14b_change_requests_finish_their_payment_edit_and_new_flags_take_the_whole_group(): void
    {
        $this->recipient('finance-a@example.test');
        $awaiting = $this->request();
        $this->legacyProposal($this->employee['session'], $awaiting, ['cash_location' => 'erbil', 'cash_method' => 'cash']);
        $this->legacyCashShape($this->requestId($awaiting));
        $this->assertSame(['cash_location'], array_keys($this->fields($this->proposal($awaiting, 1))));
        $this->changes->claim($this->staffSession, $awaiting, $this->key(), $this->expected(1));
        $this->assertSame($this->outcome($awaiting, 1, 'approved', 2), $this->changes->accept($this->staffSession, $awaiting, $this->key(), $this->expected(1)));
        $request = $this->database->table('visa_requests')->where('public_id', $awaiting)->sole();
        $this->assertSame(['cash_customer', 'erbil', null, null], [$request->payment_status, $request->cash_location, $request->cash_method, $request->cash_channel]);

        $rejected = $this->request();
        $this->legacyProposal($this->employee['session'], $rejected, ['cash_location' => 'erbil', 'cash_method' => 'cash']);
        $this->legacyCashShape($this->requestId($rejected));
        $this->changes->claim($this->staffSession, $rejected, $this->key(), $this->expected(1));
        $this->refused(fn () => $this->changes->reject($this->staffSession, $rejected, $this->key(), $this->expected(1) + ['reason' => 'خطأ', 'fields' => ['cash_location' => null]]),
            ValidationException::class, 'fields');
        $this->legacyChangeRejection($this->staffSession, $rejected, 'مكان الاستلام خاطئ', ['cash_location' => 'راجع المكان']);
        // An old return remains answerable when the head explicitly flagged it; S19 still blocks a new employee proposal of payment fields.
        $this->assertSame($this->outcome($rejected, 2, 'awaiting_head'),
            $this->changes->resubmit($this->employee['session'], $rejected, $this->key(), $this->expected(1) + ['values' => ['cash_location' => 'uae']]));
        $this->assertSame([1, 'راجع المكان'], $this->fields($this->proposal($rejected, 1))['cash_location']);
        $this->assertSame('uae', json_decode($this->proposal($rejected, 2)->proposed_snapshot, true)['cash_location']);

        // A new proposal on old history is judged in full: no allowance carries over to it.
        $fresh = $this->request();
        $this->legacyCashShape($this->requestId($fresh));
        $this->refused(fn () => $this->propose($fresh, ['cash_location' => 'uae', 'cash_method' => '']), ValidationException::class, 'cash_location');
        $this->assertThrows(fn () => $this->legacyProposal($this->employee['session'], $fresh, ['cash_location' => 'uae', 'cash_method' => '']), ValidationException::class);
    }
}
