<?php

namespace Tests\Feature;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Visa\VisaEntryCorrection;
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
use Symfony\Component\Process\Process;
use Tests\Support\LegacyVisaCashHistory;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

/**
 * Real MariaDB entry correction: requests are created by the real create service, then made ready by fixture only
 * (no application path marks files available). Head A is the staff fixture; the employee and head B join the same department.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaEntryCorrectionTest extends StaffSetupTestCase
{
    use LegacyVisaCashHistory;

    private const CHILDREN = [
        'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_requests',
        'visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
    ];

    private const CATALOG = ['visa_services', 'visa_types', 'visa_suppliers', 'visa_countries'];

    /** Rows compared before and after every refused command. */
    private const OBSERVED = [
        'visa_requests' => 'id', 'visa_travelers' => 'id', 'visa_request_versions' => 'id', 'visa_entry_correction_rounds' => 'id',
        'visa_review_fields' => 'id', 'visa_active_review_guards' => 'visa_request_id', 'command_attempts' => 'id', 'audit_events' => 'id',
    ];

    private const AUDIT_KEYS = ['public_id', 'round_number', 'round_state', 'base_version', 'field_keys', 'version', 'claimed_at', 'next_round_number'];

    private VisaEntryCorrection $entry;

    private string $files;

    private array $catalog = [];

    private array $employee;

    private array $headB;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([...self::CHILDREN, ...self::CATALOG] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-visa-entry-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);

        $this->activeStaff('department_head');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->employee = $this->member('employee', 'employee@example.test');
        $this->headB = $this->member('department_head', 'second-head@example.test');
        $this->seedCatalog();
        $this->entry = app(VisaEntryCorrection::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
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
        $this->catalog['otherCountry'] = $this->database->table('visa_countries')->insertGetId($item('مصر', null));
        $this->catalog['type'] = $this->database->table('visa_types')->insertGetId($item('سياحية', 'Tourist', ['country_id' => $this->catalog['country']]));
        $this->catalog['secondType'] = $this->database->table('visa_types')->insertGetId($item('زيارة', 'Visit', ['country_id' => $this->catalog['country']]));
        $this->catalog['foreignType'] = $this->database->table('visa_types')->insertGetId($item('عمل', null, ['country_id' => $this->catalog['otherCountry']]));
        $this->catalog['route'] = $this->database->table('visa_services')->insertGetId($item('نقل بري', 'Land transport', ['country_id' => $this->catalog['country'], 'requires_transport_route' => 1]));
        $this->catalog['supplier'] = $this->database->table('visa_suppliers')->insertGetId($item('مورد معتمد', 'Supplier'));
        $this->catalog['inactiveSupplier'] = $this->database->table('visa_suppliers')->insertGetId(['status' => 'inactive'] + $item('مورد متوقف', null));
    }

    /** A real employee-created request; ready() is the only fixture that stands in for the future scanner. */
    private function request(bool $ready = true): string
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
        if ($ready) {
            $this->ready($publicId);
        }

        return $publicId;
    }

    private function ready(string $publicId): void
    {
        $id = $this->requestId($publicId);
        $this->database->table('visa_requests')->where('id', $id)->update(['preparation_status' => 'ready']);
        $this->database->table('visa_attachments')->where('visa_request_id', $id)
            ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    private function requestId(string $publicId): int
    {
        return (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
    }

    private function key(): string
    {
        return 'entry-key-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    private function returnPayload(array $overrides = []): array
    {
        return array_replace(['expected_version' => 1, 'reason' => 'يرجى تصحيح الحقول', 'fields' => ['customer_name' => 'الاسم غير مطابق']], $overrides);
    }

    private function expected(int $round, int $version = 1): array
    {
        return ['expected_round' => $round, 'expected_version' => $version];
    }

    private function outcome(string $publicId, int $round, string $state, int $version = 1, bool $replayed = false): array
    {
        return ['public_id' => $publicId, 'round_number' => $round, 'state' => $state, 'version' => $version, 'replayed' => $replayed];
    }

    /** Returned with the given fields, resubmitted with the given values and claimed by head A. */
    private function awaitingDecision(string $publicId, array $values, int $round = 1, int $version = 1): void
    {
        $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(),
            $this->returnPayload(['expected_version' => $version, 'fields' => array_fill_keys(array_keys($values), null)]));
        $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected($round, $version) + ['values' => $values]);
        $this->entry->claim($this->staffSession, $publicId, $this->key(), $this->expected($round, $version));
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

    private function round(string $publicId, int $number): object
    {
        return $this->database->table('visa_entry_correction_rounds')->where('visa_request_id', $this->requestId($publicId))->where('round_number', $number)->sole();
    }

    /** @return array<string, array{before: mixed, proposed: mixed, note: ?string}> */
    private function fields(object $round): array
    {
        $fields = [];
        foreach ($this->database->table('visa_review_fields')->where('entry_round_id', $round->id)->orderBy('display_order')->get() as $row) {
            $this->assertNull($row->proposal_id);
            $this->assertSame(1, (int) $row->is_flagged);
            $fields[$row->field_key] = [
                'before' => json_decode($row->before_value, true), 'proposed' => $row->proposed_value === null ? 'SQL NULL' : json_decode($row->proposed_value, true),
                'note' => $row->reviewer_note,
            ];
        }

        return $fields;
    }

    private function snapshot(string $publicId, int $version): array
    {
        $row = $this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($publicId))->where('version_number', $version)->sole();

        return ['row' => $row, 'snapshot' => json_decode($row->approved_snapshot, true), 'travelers' => json_decode($row->traveler_passports_snapshot, true)];
    }

    public function test_return_resubmit_reject_reopen_and_accept_keep_history_and_create_one_new_version(): void
    {
        $publicId = $this->request();
        $requestId = $this->requestId($publicId);
        $originalVersion = $this->snapshot($publicId, 1)['row'];
        $originalTravelers = $this->database->table('visa_travelers')->where('visa_request_id', $requestId)->orderBy('display_order')->pluck('passport_number')->all();
        // The unchanged country is renamed and deactivated later; its recorded name must survive acceptance.
        $this->database->table('visa_countries')->where('id', $this->catalog['country'])->update(['name_ar' => 'اسم جديد', 'status' => 'inactive']);

        $this->assertSame($this->outcome($publicId, 1, 'awaiting_employee'), $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(),
            $this->returnPayload(['fields' => ['sale_amount' => null, 'customer_name' => '  الاسم   ناقص ']])));
        $first = $this->round($publicId, 1);
        $this->assertSame(['awaiting_employee', (int) $this->staff['id'], 'يرجى تصحيح الحقول', 1], [$first->state, (int) $first->returned_by_user_id, $first->return_reason, (int) $first->base_version]);
        $this->assertSame([
            'customer_name' => ['before' => 'عميل تجريبي', 'proposed' => 'SQL NULL', 'note' => 'الاسم ناقص'],
            'sale_amount' => ['before' => '100.500', 'proposed' => 'SQL NULL', 'note' => null],
        ], $this->fields($first));
        $this->assertSame((int) $first->id, (int) $this->database->table('visa_active_review_guards')->where('visa_request_id', $requestId)->value('entry_round_id'));

        $this->assertSame($this->outcome($publicId, 1, 'awaiting_head'), $this->entry->resubmit($this->employee['session'], $publicId, $this->key(),
            $this->expected(1) + ['values' => ['customer_name' => 'عميل  مصحح', 'sale_amount' => '250']]));
        $this->assertSame(['عميل مصحح', '250.000'],
            [$this->fields($this->round($publicId, 1))['customer_name']['proposed'], $this->fields($this->round($publicId, 1))['sale_amount']['proposed']]);
        $this->assertSame(['عميل تجريبي', '100.500', 1], [
            $this->database->table('visa_requests')->where('id', $requestId)->value('customer_name'),
            $this->database->table('visa_requests')->where('id', $requestId)->value('sale_amount'),
            (int) $this->database->table('visa_requests')->where('id', $requestId)->value('current_version'),
        ], 'Proposed values stay apart from the approved request until acceptance.');

        $this->entry->claim($this->headB['session'], $publicId, $this->key(), $this->expected(1));
        $this->refused(fn () => $this->entry->claim($this->staffSession, $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'review');
        $this->refused(fn () => $this->entry->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + ['reason' => 'خطأ', 'fields' => ['sale_amount' => null]]), ValidationException::class, 'review');
        $this->assertSame($this->outcome($publicId, 2, 'awaiting_employee'), $this->entry->reject($this->headB['session'], $publicId, $this->key(),
            $this->expected(1) + ['reason' => 'المبلغ ما يزال خاطئاً', 'fields' => ['passports' => null, 'sale_amount' => 'راجع الفاتورة']]));

        $rejected = $this->round($publicId, 1);
        $this->assertSame(['rejected', (int) $this->headB['id'], 'المبلغ ما يزال خاطئاً', null, null],
            [$rejected->state, (int) $rejected->decided_by_user_id, $rejected->decision_reason, $rejected->claimed_by_user_id, $rejected->claimed_at]);
        $this->assertSame('250.000', $this->fields($rejected)['sale_amount']['proposed'], 'A rejected round keeps its proposed values.');
        $second = $this->round($publicId, 2);
        $this->assertSame(['awaiting_employee', (int) $this->headB['id'], 1], [$second->state, (int) $second->returned_by_user_id, (int) $second->base_version]);
        $this->assertSame(['before' => $originalTravelers, 'proposed' => 'SQL NULL', 'note' => null], $this->fields($second)['passports']);
        $this->assertSame((int) $second->id, (int) $this->database->table('visa_active_review_guards')->where('visa_request_id', $requestId)->value('entry_round_id'));

        $this->entry->resubmit($this->employee['session'], $publicId, $this->key(),
            $this->expected(2) + ['values' => ['sale_amount' => '300', 'passports' => ['A1111111', 'b 222 2222', 'C3333333']]]);
        $this->entry->claim($this->staffSession, $publicId, $this->key(), $this->expected(2));
        $this->assertSame($this->outcome($publicId, 2, 'accepted', 2), $this->entry->accept($this->staffSession, $publicId, $this->key(), $this->expected(2)));

        $request = $this->database->table('visa_requests')->where('id', $requestId)->sole();
        $this->assertSame(['submitted', 2, '300.000', 'عميل تجريبي', 'الأردن'], [$request->status, (int) $request->current_version, $request->sale_amount, $request->customer_name, $request->country_name_ar_snapshot]);
        $this->assertSame(['A1111111', 'b 222 2222', 'C3333333'], $this->database->table('visa_travelers')->where('visa_request_id', $requestId)->orderBy('display_order')->pluck('passport_number')->all());
        $version = $this->snapshot($publicId, 2);
        $this->assertSame(['entry_correction', (int) $second->id, (int) $this->staff['id']], [$version['row']->source_kind, (int) $version['row']->source_id, (int) $version['row']->approved_by_user_id]);
        $this->assertSame(['A1111111', 'B2222222', 'C3333333'], $version['travelers']);
        $this->assertSame(json_decode($originalVersion->attachment_ids_snapshot, true), json_decode($version['row']->attachment_ids_snapshot, true));
        $this->assertSame(['300.000', 'submitted', 'الأردن', 0], [$version['snapshot']['sale_amount'], $version['snapshot']['status'], $version['snapshot']['country_name_ar_snapshot'], $version['snapshot']['requires_transport_route_snapshot']]);
        $this->assertSame(array_keys(json_decode($originalVersion->approved_snapshot, true)), array_keys($version['snapshot']));
        $this->assertSame((array) $originalVersion, (array) $this->snapshot($publicId, 1)['row'], 'The earlier approved version is never rewritten.');
        $accepted = $this->round($publicId, 2);
        $this->assertSame(['accepted', (int) $this->staff['id'], null, null], [$accepted->state, (int) $accepted->decided_by_user_id, $accepted->claimed_by_user_id, $accepted->claimed_at]);
        $this->assertSame(0, $this->database->table('visa_active_review_guards')->count());
        $this->assertSame(1, $this->database->table('visa_state_transitions')->count(), 'Entry correction never writes a same-status transition.');
        $this->assertSame(7, $this->database->table('command_attempts')->where('command_type', 'like', 'visa_entry.%')->count());

        $events = $this->database->table('audit_events')->where('event_type', 'like', 'visa_entry.%')->orderBy('id')->get();
        $this->assertSame(['visa_entry.returned', 'visa_entry.resubmitted', 'visa_entry.claimed', 'visa_entry.rejected', 'visa_entry.resubmitted', 'visa_entry.claimed', 'visa_entry.accepted'],
            $events->pluck('event_type')->all());
        foreach ($events as $event) {
            $after = json_decode($event->after_json, true);
            $this->assertSame([], array_diff(array_keys($after), self::AUDIT_KEYS));
            $this->assertSame(['visa_request', $requestId, $publicId, null], [$event->subject_type, (int) $event->subject_id, $after['public_id'], $event->reason]);
            foreach (['عميل', 'المبلغ', 'A1111111', 'الاسم', 'الفاتورة', 'يرجى'] as $private) {
                $this->assertStringNotContainsString($private, $event->after_json);
            }
        }
        $this->assertSame(['version' => 2, 'field_keys' => ['sale_amount', 'passports']], array_intersect_key(json_decode($events->last()->after_json, true), ['version' => 0, 'field_keys' => 0]));
    }

    public function test_a_payment_return_or_rejection_selects_the_whole_group_before_any_write_and_the_whole_group_switches_to_account(): void
    {
        $publicId = $this->request();
        $group = ['payment_status' => null, 'cash_location' => null, 'cash_method' => null, 'cash_channel' => null];
        foreach ([['payment_status' => null], ['payment_status' => null, 'cash_location' => null], ['cash_method' => null, 'customer_name' => null]] as $partial) {
            $this->refused(fn () => $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(), $this->returnPayload(['fields' => $partial])),
                ValidationException::class, 'fields');
        }

        $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(), $this->returnPayload(['fields' => $group]));
        $this->assertSame(array_keys($group), array_keys($this->fields($this->round($publicId, 1))));
        $this->refused(fn () => $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1)
            + ['values' => ['payment_status' => 'on_account', 'cash_location' => 'syria', 'cash_method' => null, 'cash_channel' => null]]), ValidationException::class, 'cash_location');
        $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1)
            + ['values' => ['payment_status' => 'on_account', 'cash_location' => null, 'cash_method' => null, 'cash_channel' => null]]);
        $this->entry->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->refused(fn () => $this->entry->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + ['reason' => 'خطأ', 'fields' => ['cash_location' => null]]),
            ValidationException::class, 'fields');
        $this->entry->accept($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $request = $this->database->table('visa_requests')->where('public_id', $publicId)->sole();
        $this->assertSame(['on_account', null, null, null], [$request->payment_status, $request->cash_location, $request->cash_method, $request->cash_channel]);
        $this->assertSame(['on_account', null, null], array_values(array_intersect_key($this->snapshot($publicId, 2)['snapshot'], ['payment_status' => 0, 'cash_location' => 0, 'cash_method' => 0])));
    }

    /**
     * S14-B3: a round opened before S14-B with part of the payment group (stored rows only) finishes with exactly its selection,
     * method and channel unrecorded; its completed commands still replay. A new round on an old version gets no such allowance.
     */
    public function test_a_pre_s14b_partial_payment_round_finishes_as_opened_and_a_new_round_on_old_history_needs_the_whole_payment(): void
    {
        $publicId = $this->request();
        $requestId = $this->requestId($publicId);
        $this->legacyCashShape($requestId);
        $returnKey = $this->key();
        $this->legacyEntryReturn($this->staffSession, $publicId, $returnKey, 'يرجى تصحيح الحقول', ['cash_location' => 'مكان الاستلام خاطئ']);
        $versionOne = $this->snapshot($publicId, 1)['row'];
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_employee', 1, true), $this->entry->returnForCorrection($this->staffSession, $publicId, $returnKey,
            $this->returnPayload(['fields' => ['cash_location' => 'مكان الاستلام خاطئ']])));

        // The selection is not widened: the method stays unselectable in this round.
        $this->refused(fn () => $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['cash_location' => 'erbil', 'cash_method' => 'cash']]),
            ValidationException::class, 'cash_method');
        $resubmit = ['values' => ['cash_location' => 'erbil']];
        $resubmitKey = $this->key();
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_head'), $this->entry->resubmit($this->employee['session'], $publicId, $resubmitKey, $this->expected(1) + $resubmit));
        $this->entry->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->assertSame($this->outcome($publicId, 1, 'accepted', 2), $this->entry->accept($this->staffSession, $publicId, $this->key(), $this->expected(1)));

        $this->assertSame(['cash_location' => ['before' => 'syria', 'proposed' => 'erbil', 'note' => 'مكان الاستلام خاطئ']], $this->fields($this->round($publicId, 1)));
        $request = $this->database->table('visa_requests')->where('id', $requestId)->sole();
        $this->assertSame(['cash_customer', 'erbil', null, null, 2], [$request->payment_status, $request->cash_location, $request->cash_method, $request->cash_channel, (int) $request->current_version]);
        $snapshot = $this->snapshot($publicId, 2)['snapshot'];
        $this->assertSame(['erbil', null, null], [$snapshot['cash_location'], $snapshot['cash_method'], $snapshot['cash_channel']]);
        $this->assertSame((array) $versionOne, (array) $this->snapshot($publicId, 1)['row'], 'The historical version stays as it was stored.');
        $attempts = $this->database->table('command_attempts')->count();
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_head', 1, true), $this->entry->resubmit($this->employee['session'], $publicId, $resubmitKey, $this->expected(1) + $resubmit));
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_employee', 1, true), $this->entry->returnForCorrection($this->staffSession, $publicId, $returnKey,
            $this->returnPayload(['fields' => ['cash_location' => 'مكان الاستلام خاطئ']])));
        $this->assertSame([$attempts, 1], [$this->database->table('command_attempts')->count(), $this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->where('version_number', 2)->count()]);

        // A new round on another pre-S14-B version: partial refused, the whole group must name the method.
        $other = $this->request();
        $this->legacyCashShape($this->requestId($other));
        $this->refused(fn () => $this->entry->returnForCorrection($this->staffSession, $other, $this->key(), $this->returnPayload(['fields' => ['cash_location' => null]])),
            ValidationException::class, 'fields');
        $this->entry->returnForCorrection($this->staffSession, $other, $this->key(),
            $this->returnPayload(['fields' => ['payment_status' => null, 'cash_location' => null, 'cash_method' => null, 'cash_channel' => null]]));
        $this->refused(fn () => $this->entry->resubmit($this->employee['session'], $other, $this->key(), $this->expected(1)
            + ['values' => ['payment_status' => 'cash_customer', 'cash_location' => 'erbil', 'cash_method' => '', 'cash_channel' => null]]), ValidationException::class, 'cash_method');
        $this->entry->resubmit($this->employee['session'], $other, $this->key(), $this->expected(1)
            + ['values' => ['payment_status' => 'cash_customer', 'cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'fib']]);
        $this->assertSame(['erbil', 'transfer', 'fib'], array_values(array_intersect_key(
            array_map(fn (array $field): mixed => $field['proposed'], $this->fields($this->round($other, 1))), ['cash_location' => 0, 'cash_method' => 0, 'cash_channel' => 0])));
    }

    public static function invalidCandidates(): array
    {
        return [
            'type of another country' => [['visa_type_id' => '@foreignType'], 'visa_type_id'],
            'country without selecting its type' => [['country_id' => '@otherCountry'], 'visa_type_id'],
            'inactive changed supplier' => [['supplier_id' => '@inactiveSupplier'], 'supplier_id'],
            'route service without its transport fields' => [['request_mode' => 'service', 'service_id' => '@route', 'visa_type_id' => null], 'transport_from'],
            'duplicate travelers' => [['passports' => ['A12345', 'a 12345']], 'passports.1'],
            'no travelers' => [['passports' => []], 'passports'],
            'negative amount' => [['cost_amount' => '-1'], 'cost_amount'],
            'unknown currency' => [['currency_code' => 'EUR'], 'currency_code'],
        ];
    }

    #[DataProvider('invalidCandidates')]
    public function test_the_complete_candidate_is_validated_and_nothing_is_written_when_it_fails(array $values, string $field): void
    {
        $publicId = $this->request();
        $values = array_map(fn (mixed $value): mixed => is_string($value) && str_starts_with($value, '@') ? (string) $this->catalog[substr($value, 1)] : $value, $values);
        $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(), $this->returnPayload(['fields' => array_fill_keys(array_keys($values), null)]));
        $this->refused(fn () => $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => $values]), ValidationException::class, $field);
        $this->assertSame('awaiting_employee', $this->round($publicId, 1)->state);
    }

    public function test_only_and_all_selected_fields_are_accepted_and_changed_choices_take_fresh_catalog_snapshots(): void
    {
        $publicId = $this->request();
        $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(), $this->returnPayload(['fields' => ['visa_type_id' => null, 'phone' => null]]));
        $this->refused(fn () => $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['visa_type_id' => (string) $this->catalog['secondType']]]),
            ValidationException::class, 'phone');
        $this->refused(fn () => $this->entry->resubmit($this->employee['session'], $publicId, $this->key(),
            $this->expected(1) + ['values' => ['visa_type_id' => (string) $this->catalog['secondType'], 'phone' => '', 'customer_name' => 'تغيير']]), ValidationException::class, 'customer_name');
        $this->refused(fn () => $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['visa_type_id', 'phone']]),
            ValidationException::class, 'values');

        $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['visa_type_id' => (string) $this->catalog['secondType'], 'phone' => null]]);
        $this->assertSame(['visa_type_id' => $this->catalog['secondType'], 'phone' => null],
            array_map(fn (array $field): mixed => $field['proposed'], $this->fields($this->round($publicId, 1))), 'A submitted null is an explicit JSON null.');
        $this->database->table('visa_types')->where('id', $this->catalog['secondType'])->update(['name_ar' => 'زيارة عائلية']);
        $this->entry->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->entry->accept($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $request = $this->database->table('visa_requests')->where('public_id', $publicId)->sole();
        $this->assertSame([$this->catalog['secondType'], 'زيارة عائلية', 'Visit', 'الأردن'],
            [(int) $request->visa_type_id, $request->visa_type_name_ar_snapshot, $request->visa_type_name_en_snapshot, $request->country_name_ar_snapshot]);
    }

    public static function invalidReturns(): array
    {
        return [
            // V-BASIC2 contract change: the whole file set ('attachments') is now returnable; raw file IDs stay unknown fields.
            'raw attachment ids' => [['fields' => ['attachment_ids_snapshot' => null]], 'fields.attachment_ids_snapshot'],
            'derived profit' => [['fields' => ['profit_amount' => null]], 'fields.profit_amount'],
            'operational status' => [['fields' => ['status' => null]], 'fields.status'],
            'public identity' => [['fields' => ['public_id' => null]], 'fields.public_id'],
            'creator' => [['fields' => ['creator_user_id' => null]], 'fields.creator_user_id'],
            'empty selection' => [['fields' => []], 'fields'],
            'list instead of map' => [['fields' => ['customer_name']], 'fields.0'],
            'blank reason' => [['reason' => " \n\t "], 'reason'],
            'unsafe note' => [['fields' => ['customer_name' => "a\u{202E}b"]], 'fields.customer_name'],
            'unknown command key' => [['status' => 'issued'], 'status'],
            'invalid expected version' => [['expected_version' => '0'], 'expected_version'],
            'stale expected version' => [['expected_version' => 2], 'expected_version'],
        ];
    }

    #[DataProvider('invalidReturns')]
    public function test_invalid_return_commands_write_nothing(array $overrides, string $field): void
    {
        $publicId = $this->request();
        $this->refused(fn () => $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(), $this->returnPayload($overrides)), ValidationException::class, $field);
    }

    public static function notReady(): array
    {
        return [['preparing'], ['pending_scan'], ['quarantined'], ['removed'], ['empty'], ['foreign']];
    }

    #[DataProvider('notReady')]
    public function test_return_requires_real_readiness_of_the_whole_base_version(string $variant): void
    {
        $publicId = $this->request();
        $this->makeNotReady($variant, $publicId);
        $this->refused(fn () => $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(), $this->returnPayload()), ValidationException::class, 'attachments');
    }

    private function makeNotReady(string $variant, string $publicId): void
    {
        $id = $this->requestId($publicId);
        $file = $this->database->table('visa_attachments')->where('visa_request_id', $id)->min('id');
        $files = $this->database->table('visa_attachments')->where('id', $file);
        $version = $this->database->table('visa_request_versions')->where('visa_request_id', $id)->where('version_number', 1);
        match ($variant) {
            'preparing' => $this->database->table('visa_requests')->where('id', $id)->update(['preparation_status' => 'preparing']),
            'pending_scan' => $files->update(['scan_status' => 'pending_scan', 'scanned_at' => null, 'available_at' => null]),
            'quarantined' => $files->update(['scan_status' => 'quarantined']),
            'removed' => $files->update(['scan_status' => 'removed', 'removed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'removed_by_user_id' => $this->employee['id']]),
            'empty' => $version->update(['attachment_ids_snapshot' => '[]']),
            'foreign' => $version->update(['attachment_ids_snapshot' => json_encode($this->database->table('visa_attachments')
                ->where('visa_request_id', $this->requestId($this->request()))->orderBy('id')->pluck('id')->all())]),
        };
    }

    public function test_pending_files_do_not_block_resubmission_but_block_claim_and_both_decisions(): void
    {
        $publicId = $this->request();
        $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(), $this->returnPayload());
        $this->makeNotReady('pending_scan', $publicId);
        $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['customer_name' => 'عميل مصحح']]);
        $this->refused(fn () => $this->entry->claim($this->staffSession, $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'attachments');

        $this->ready($publicId);
        $this->entry->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $this->makeNotReady('pending_scan', $publicId);
        $this->refused(fn () => $this->entry->accept($this->staffSession, $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'attachments');
        $this->refused(fn () => $this->entry->reject($this->staffSession, $publicId, $this->key(), $this->expected(1) + ['reason' => 'خطأ', 'fields' => ['phone' => null]]),
            ValidationException::class, 'attachments');

        $this->ready($publicId);
        $this->assertSame($this->outcome($publicId, 1, 'accepted', 2), $this->entry->accept($this->staffSession, $publicId, $this->key(), $this->expected(1)));
    }

    public function test_only_current_heads_in_the_request_department_and_only_the_creator_can_act(): void
    {
        $publicId = $this->request();
        $this->refused(fn () => $this->entry->returnForCorrection($this->employee['session'], $publicId, $this->key(), $this->returnPayload()), AuthorizationException::class);
        $this->refused(fn () => $this->entry->returnForCorrection($this->staffSession, 'VIS-999999', $this->key(), $this->returnPayload()), AuthorizationException::class);
        $this->refused(fn () => $this->entry->returnForCorrection($this->staffSession, 'not-a-request', $this->key(), $this->returnPayload()), AuthorizationException::class);

        $returnKey = $this->key();
        $this->entry->returnForCorrection($this->staffSession, $publicId, $returnKey, $this->returnPayload());
        $values = $this->expected(1) + ['values' => ['customer_name' => 'عميل مصحح']];
        $outsider = $this->member('employee', 'outsider@example.test');
        $this->refused(fn () => $this->entry->resubmit($outsider['session'], $publicId, $this->key(), $values), AuthorizationException::class);
        $this->refused(fn () => $this->entry->resubmit($this->staffSession, $publicId, $this->key(), $values), AuthorizationException::class);
        $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $values);
        $this->refused(fn () => $this->entry->claim($this->employee['session'], $publicId, $this->key(), $this->expected(1)), AuthorizationException::class);

        // Scope is checked before any replay: once the request is outside the head's department, even the same key is refused.
        $elsewhere = app(Departments::class)->createForOwner($this->session, ['code' => 'RES', 'name_ar' => 'حجوزات', 'name_en' => 'Reservations', 'display_order' => 2]);
        $this->database->table('visa_requests')->where('public_id', $publicId)->update(['department_id' => $elsewhere]);
        $this->refused(fn () => $this->entry->returnForCorrection($this->staffSession, $publicId, $returnKey, $this->returnPayload()), AuthorizationException::class);
        $this->refused(fn () => $this->entry->claim($this->staffSession, $publicId, $this->key(), $this->expected(1)), AuthorizationException::class);
        // The staff boundary invalidates this Owner-only store; run it after the fixture's remaining Owner setup.
        $this->refused(fn () => $this->entry->returnForCorrection($this->session, $publicId, $this->key(), $this->returnPayload()), ValidationException::class, 'login');
    }

    public function test_same_key_replays_the_original_result_after_later_rounds_and_versions_and_changed_payload_conflicts(): void
    {
        $publicId = $this->request();
        $returnKey = $this->key();
        $payload = $this->returnPayload(['fields' => ['customer_name' => null, 'phone' => 'أضف الهاتف']]);
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_employee'), $this->entry->returnForCorrection($this->staffSession, $publicId, $returnKey, $payload));
        $reordered = ['expected_version' => '1', 'reason' => '  يرجى   تصحيح الحقول ', 'fields' => ['phone' => ' أضف  الهاتف', 'customer_name' => '']];
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_employee', 1, true), $this->entry->returnForCorrection($this->staffSession, $publicId, $returnKey, $reordered));
        $this->refused(fn () => $this->entry->returnForCorrection($this->staffSession, $publicId, $returnKey, $this->returnPayload(['reason' => 'سبب آخر'])),
            ValidationException::class, 'idempotency_key');
        $this->assertSame(1, $this->database->table('visa_entry_correction_rounds')->count());

        $resubmitKey = $this->key();
        $values = ['customer_name' => 'عميل مصحح', 'phone' => '0999 000'];
        $this->entry->resubmit($this->employee['session'], $publicId, $resubmitKey, $this->expected(1) + ['values' => $values]);
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_head', 1, true), $this->entry->resubmit($this->employee['session'], $publicId, $resubmitKey,
            $this->expected(1) + ['values' => ['phone' => ' 0999  000 ', 'customer_name' => 'عميل   مصحح']]));
        $this->refused(fn () => $this->entry->resubmit($this->employee['session'], $publicId, $resubmitKey, $this->expected(1) + ['values' => ['customer_name' => 'آخر', 'phone' => null]]),
            ValidationException::class, 'idempotency_key');

        $this->entry->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $acceptKey = $this->key();
        $this->entry->accept($this->staffSession, $publicId, $acceptKey, $this->expected(1));

        // A later round on version 2; old keys still report what they did, stale targets refuse new keys.
        $this->refused(fn () => $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(), $this->returnPayload()), ValidationException::class, 'expected_version');
        $this->assertSame($this->outcome($publicId, 2, 'awaiting_employee', 2), $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(), $this->returnPayload(['expected_version' => 2])));
        $this->refused(fn () => $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['customer_name' => 'س']]),
            ValidationException::class, 'expected_round');
        $this->refused(fn () => $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(2) + ['values' => ['customer_name' => 'س']]),
            ValidationException::class, 'expected_version');
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_employee', 1, true), $this->entry->returnForCorrection($this->staffSession, $publicId, $returnKey, $payload));
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_head', 1, true), $this->entry->resubmit($this->employee['session'], $publicId, $resubmitKey, $this->expected(1) + ['values' => $values]));
        $this->assertSame($this->outcome($publicId, 1, 'accepted', 2, true), $this->entry->accept($this->staffSession, $publicId, $acceptKey, $this->expected(1)));
        $this->assertSame(2, $this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($publicId))->count());
    }

    public function test_claim_is_exclusive_and_repeating_it_has_no_side_effects(): void
    {
        $publicId = $this->request();
        $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(), $this->returnPayload());
        $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['customer_name' => 'عميل مصحح']]);
        $this->refused(fn () => $this->entry->accept($this->staffSession, $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'review');
        $this->refused(fn () => $this->entry->resubmit($this->employee['session'], $publicId, $this->key(), $this->expected(1) + ['values' => ['customer_name' => 'مرة ثانية']]),
            ValidationException::class, 'review');

        $this->entry->claim($this->staffSession, $publicId, $this->key(), $this->expected(1));
        $claimed = $this->round($publicId, 1);
        $audits = $this->database->table('audit_events')->count();
        $this->assertSame($this->outcome($publicId, 1, 'awaiting_head'), $this->entry->claim($this->staffSession, $publicId, $this->key(), $this->expected(1)));
        $this->assertSame((array) $claimed, (array) $this->round($publicId, 1));
        $this->assertSame($audits, $this->database->table('audit_events')->count());
        $this->assertSame(2, $this->database->table('command_attempts')->where('command_type', 'visa_entry.claim')->count());

        $this->refused(fn () => $this->entry->claim($this->headB['session'], $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'review');
        $this->refused(fn () => $this->entry->accept($this->headB['session'], $publicId, $this->key(), $this->expected(1)), ValidationException::class, 'review');
        $this->entry->accept($this->staffSession, $publicId, $this->key(), $this->expected(1));
    }

    public function test_one_active_review_per_request_includes_change_requests_and_other_requests_proceed(): void
    {
        $publicId = $this->request();
        $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(), $this->returnPayload());
        $this->refused(fn () => $this->entry->returnForCorrection($this->headB['session'], $publicId, $this->key(), $this->returnPayload()), ValidationException::class, 'review');

        $changed = $this->request();
        $changedId = $this->requestId($changed);
        $change = $this->database->table('visa_change_requests')->insertGetId([
            'visa_request_id' => $changedId, 'requested_by_user_id' => $this->employee['id'], 'state' => 'awaiting_head',
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'submitted_at' => DB::raw('UTC_TIMESTAMP(6)'), 'base_version' => 1,
        ]);
        $this->database->table('visa_active_review_guards')->insert([
            'visa_request_id' => $changedId, 'change_request_id' => $change, 'created_by_user_id' => $this->employee['id'], 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $this->refused(fn () => $this->entry->returnForCorrection($this->staffSession, $changed, $this->key(), $this->returnPayload()), ValidationException::class, 'review');
        $this->refused(fn () => $this->entry->claim($this->staffSession, $changed, $this->key(), $this->expected(1)), ValidationException::class, 'expected_round');

        $free = $this->request();
        $this->assertSame($this->outcome($free, 1, 'awaiting_employee'), $this->entry->returnForCorrection($this->staffSession, $free, $this->key(), $this->returnPayload()));
    }

    public function test_unsupported_history_is_refused_explicitly_instead_of_being_converted(): void
    {
        $missing = $this->request();
        $this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($missing))
            ->update(['approved_snapshot' => DB::raw("JSON_REMOVE(approved_snapshot, '$.cash_location')")]);
        $this->refused(fn () => $this->entry->returnForCorrection($this->staffSession, $missing, $this->key(), $this->returnPayload()), ValidationException::class, 'request');

        // An installment snapshot predates S14-B, so it also has no cash method or channel keys.
        $legacy = $this->request();
        $this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($legacy))
            ->update(['approved_snapshot' => DB::raw("JSON_REMOVE(JSON_SET(approved_snapshot, '$.payment_status', 'installment', '$.cash_location', NULL), '$.cash_method', '$.cash_channel')")]);
        $this->entry->returnForCorrection($this->staffSession, $legacy, $this->key(), $this->returnPayload());
        $this->refused(fn () => $this->entry->resubmit($this->employee['session'], $legacy, $this->key(), $this->expected(1) + ['values' => ['customer_name' => 'عميل مصحح']]),
            ValidationException::class, 'payment_status');
    }

    public function test_a_real_constraint_failure_during_acceptance_rolls_back_every_change(): void
    {
        $publicId = $this->request();
        $this->awaitingDecision($publicId, ['passports' => ['Z9999999'], 'customer_name' => 'عميل مصحح']);
        $original = $this->snapshot($publicId, 1)['row'];
        // An out-of-band version 2 makes the version insert hit the (request, version) unique key after the request and travelers changed.
        $this->database->table('visa_request_versions')->insert(['version_number' => 2] + array_diff_key((array) $original, ['id' => true]));
        $before = $this->observed();
        try {
            $this->entry->accept($this->staffSession, $publicId, $this->key(), $this->expected(1));
            $this->fail('The duplicate version must abort acceptance.');
        } catch (QueryException $error) {
            $this->assertSame('23000', $error->getCode());
        }
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertSame($before, $this->observed());
        $this->assertSame(['awaiting_head', (int) $this->staff['id']], [$this->round($publicId, 1)->state, (int) $this->round($publicId, 1)->claimed_by_user_id]);
    }

    public static function nonEditableRequests(): array
    {
        $cases = [];
        foreach (['returnForCorrection', 'resubmit', 'claim', 'accept', 'reject'] as $method) {
            foreach (['locked', 'status'] as $restriction) {
                $cases["$method $restriction"] = [$method, $restriction];
            }
        }

        return $cases;
    }

    #[DataProvider('nonEditableRequests')]
    public function test_entry_commands_cannot_bypass_the_locked_correction_or_operational_status_boundary(string $method, string $restriction): void
    {
        $publicId = $this->request();
        $payload = $this->expected(1);
        $session = $this->staffSession;
        if ($method === 'returnForCorrection') {
            $payload = $this->returnPayload();
        } elseif ($method === 'resubmit') {
            $this->entry->returnForCorrection($this->staffSession, $publicId, $this->key(), $this->returnPayload());
            $payload['values'] = ['customer_name' => 'عميل مصحح'];
            $session = $this->employee['session'];
        } else {
            $this->awaitingDecision($publicId, ['customer_name' => 'عميل مصحح']);
            if ($method === 'reject') {
                $payload += ['reason' => 'تصحيح مطلوب', 'fields' => ['phone' => null]];
            }
        }
        $requestId = $this->requestId($publicId);
        if ($restriction === 'locked') {
            $this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->where('version_number', 1)
                ->update(['locked_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        } else {
            $this->database->table('visa_requests')->where('id', $requestId)->update(['status' => 'under_review']);
        }
        $this->refused(fn () => $this->entry->{$method}($session, $publicId, $this->key(), $payload), ValidationException::class, 'review');
    }

    public function test_authorization_precedes_payload_validation_and_completed_replays_survive_a_later_version_lock(): void
    {
        $publicId = $this->request();
        $this->refused(fn () => $this->entry->returnForCorrection($this->staffSession, $publicId, 'short', $this->returnPayload()), ValidationException::class, 'idempotency_key');
        foreach (['returnForCorrection', 'claim', 'accept', 'reject'] as $method) {
            $this->refused(fn () => $this->entry->{$method}($this->employee['session'], $publicId, 'bad-key', []), AuthorizationException::class);
        }
        $this->refused(fn () => $this->entry->resubmit($this->staffSession, $publicId, 'bad-key', []), AuthorizationException::class);

        $this->awaitingDecision($publicId, ['customer_name' => 'عميل مصحح']);
        $key = $this->key();
        $this->entry->accept($this->staffSession, $publicId, $key, $this->expected(1));
        $this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($publicId))->where('version_number', 2)
            ->update(['locked_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $before = $this->observed();
        $this->assertSame($this->outcome($publicId, 1, 'accepted', 2, true), $this->entry->accept($this->staffSession, $publicId, $key, $this->expected(1)));
        $this->assertSame($before, $this->observed());
    }

    public function test_concurrent_claims_by_two_heads_record_one_claim_while_another_request_proceeds(): void
    {
        $contended = $this->request();
        $this->entry->returnForCorrection($this->staffSession, $contended, $this->key(), $this->returnPayload());
        $this->entry->resubmit($this->employee['session'], $contended, $this->key(), $this->expected(1) + ['values' => ['customer_name' => 'عميل مصحح']]);
        $free = $this->request();
        // A third head: each claiming worker holds its own staff user row while it waits for the request lock.
        $headC = $this->member('department_head', 'third-head@example.test');

        $this->database->beginTransaction();
        try {
            $this->database->table('visa_requests')->where('public_id', $contended)->lockForUpdate()->first();
            $claims = [$this->worker($this->staffSession, 'claim', $contended, $this->expected(1)), $this->worker($this->headB['session'], 'claim', $contended, $this->expected(1))];
            foreach ($claims as $process) {
                $this->waitUntilReady($process);
            }
            $other = $this->worker($headC['session'], 'returnForCorrection', $free, $this->returnPayload());
            $other->wait();
            $this->assertSame($this->outcome($free, 1, 'awaiting_employee'), json_decode($other->getOutput(), true), $other->getErrorOutput());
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
        $this->assertContains((int) $this->round($contended, 1)->claimed_by_user_id, [(int) $this->staff['id'], $this->headB['id']]);
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'visa_entry.claimed')->count());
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
                echo json_encode(app(App\Visa\VisaEntryCorrection::class)->{$method}($session, $publicId, $key, json_decode($payload, true)));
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
                $this->fail('Entry worker did not become ready: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(10000);
        }
    }
}
