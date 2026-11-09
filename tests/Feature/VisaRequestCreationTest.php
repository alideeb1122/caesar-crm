<?php

namespace Tests\Feature;

use App\Identity\StaffLogin;
use App\Identity\StaffSessions;
use App\Identity\UserSessionRows;
use App\Organization\Departments;
use App\Visa\VisaPendingUploads;
use App\Visa\VisaRequestCreation;
use App\Visa\VisaRequestInput;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PDOException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

/**
 * Real MariaDB creation without an outer test transaction: VIS reservation commits independently.
 * New child rows are removed before the shared staff/Owner fixture cleanup.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaRequestCreationTest extends StaffSetupTestCase
{
    private const CHILDREN = ['visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests'];

    private const CATALOG = ['visa_services', 'visa_types', 'visa_suppliers', 'visa_countries'];

    private const TABLES = [...self::CHILDREN, ...self::CATALOG];

    private VisaRequestCreation $creation;

    private string $files;

    private array $catalog = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->assertSame('1', (string) $this->database->table('visa_request_sequences')->where('id', 1)->value('next_value'));
        $this->files = sys_get_temp_dir().'/crm-visa-create-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        $this->creation = app(VisaRequestCreation::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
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

    private function signedIn(string $role = 'employee'): void
    {
        $this->activeStaff($role);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
    }

    private function seedCatalog(): void
    {
        $times = ['created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')];
        $item = fn (string $ar, ?string $en, array $extra = []) => ['name_ar' => $ar, 'name_en' => $en, 'normalized_name' => $ar, 'status' => 'active', 'display_order' => 1] + $extra + $times;
        $this->catalog['country'] = $this->database->table('visa_countries')->insertGetId($item('الأردن', 'Jordan'));
        $this->catalog['otherCountry'] = $this->database->table('visa_countries')->insertGetId($item('مصر', null));
        $this->catalog['type'] = $this->database->table('visa_types')->insertGetId($item('سياحية', 'Tourist', ['country_id' => $this->catalog['country']]));
        $this->catalog['foreignType'] = $this->database->table('visa_types')->insertGetId($item('عمل', null, ['country_id' => $this->catalog['otherCountry']]));
        $this->catalog['service'] = $this->database->table('visa_services')->insertGetId($item('تصديق', null, ['country_id' => $this->catalog['country'], 'requires_transport_route' => 0]));
        $this->catalog['route'] = $this->database->table('visa_services')->insertGetId($item('نقل بري', 'Land transport', ['country_id' => $this->catalog['country'], 'requires_transport_route' => 1]));
        $this->catalog['supplier'] = $this->database->table('visa_suppliers')->insertGetId($item('مورد معتمد', 'Supplier'));
    }

    private function employee(): void
    {
        $this->signedIn();
        $this->seedCatalog();
    }

    private function input(array $overrides = []): array
    {
        return VisaRequestInputTest::valid(array_replace([
            'country_id' => (string) $this->catalog['country'], 'visa_type_id' => (string) $this->catalog['type'],
            'supplier_id' => (string) $this->catalog['supplier'], 'passports' => ['n1234567', 'P 765 4321'],
        ], $overrides));
    }

    private function upload(string $name, string $type): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, VisaPendingUploadsTest::bytes($type));

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }

    private function uploads(): array
    {
        return [$this->upload('passport.png', 'png'), $this->upload('form.pdf', 'pdf')];
    }

    private function key(string $suffix = '1'): string
    {
        return 'create-key-'.str_pad($suffix, 8, '0', STR_PAD_LEFT);
    }

    private function counts(): array
    {
        return array_map(fn (string $table): int => $this->database->table($table)->count(), array_combine(self::CHILDREN, self::CHILDREN))
            + ['audit' => $this->database->table('audit_events')->where('event_type', 'visa_request.created')->count(), 'files' => count($this->diskFiles())];
    }

    private function diskFiles(): array
    {
        return is_dir($this->files.'/disk') ? Storage::disk(VisaPendingUploads::DISK)->files() : [];
    }

    private function nextNumber(): string
    {
        return (string) $this->database->table('visa_request_sequences')->where('id', 1)->value('next_value');
    }

    private function refused(callable $action, string $exception, ?string $field = null): void
    {
        $counts = $this->counts();
        $next = $this->nextNumber();
        try {
            $action();
            $this->fail('Creation must be refused.');
        } catch (AuthorizationException|ValidationException $error) {
            $this->assertInstanceOf($exception, $error);
            if ($field !== null) {
                $this->assertArrayHasKey($field, $error->errors(), json_encode($error->errors(), JSON_UNESCAPED_UNICODE));
                $this->assertStringNotContainsStringIgnoringCase('sql', implode(' ', $error->errors()[$field]));
            }
        }
        $this->assertSame($counts, $this->counts());
        $this->assertSame($next, $this->nextNumber(), 'A refused precheck must not consume a VIS number.');
        $this->assertSame(0, $this->database->transactionLevel());
    }

    public function test_employee_creates_one_complete_preparing_request_with_pending_private_files(): void
    {
        $this->employee();
        $result = $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads());

        $this->assertSame(['public_id' => 'VIS-000001', 'replayed' => false], $result);
        $request = $this->database->table('visa_requests')->first();
        $this->assertSame(
            ['VIS-000001', $this->staff['id'], (int) $this->staff['department'], 'visa', 'submitted', 'preparing', '1', 'الأردن', 'Jordan', 'سياحية', 'Tourist', 'مورد معتمد', 'Supplier', '0', '100.500', '0.000', 'عميل تجريبي'],
            [$request->public_id, (int) $request->creator_user_id, (int) $request->department_id, $request->request_mode, $request->status, $request->preparation_status,
                (string) $request->current_version, $request->country_name_ar_snapshot, $request->country_name_en_snapshot, $request->visa_type_name_ar_snapshot,
                $request->visa_type_name_en_snapshot, $request->supplier_name_ar_snapshot, $request->supplier_name_en_snapshot,
                (string) $request->requires_transport_route_snapshot, $request->sale_amount, $request->cost_amount, $request->customer_name],
        );
        $this->assertNull($request->service_id);
        $this->assertSame([['n1234567', 'N1234567', 1], ['P 765 4321', 'P7654321', 2]], $this->database->table('visa_travelers')->orderBy('display_order')->get()
            ->map(fn ($row) => [$row->passport_number, $row->normalized_passport_number, (int) $row->display_order])->all());

        $attachments = $this->database->table('visa_attachments')->orderBy('id')->get();
        $this->assertSame(['passport.png', 'form.pdf'], $attachments->pluck('original_name')->all());
        $this->assertSame(['pending_scan', 'pending_scan'], $attachments->pluck('scan_status')->all());
        $this->assertSame([null, null, null, null], [...$attachments->pluck('scanned_at')->all(), ...$attachments->pluck('available_at')->all()]);
        $stored = $this->diskFiles();
        sort($stored);
        $keys = $attachments->pluck('storage_key')->all();
        sort($keys);
        $this->assertSame($keys, $stored);
        foreach ($attachments as $attachment) {
            $this->assertSame($attachment->sha256, hash_file('sha256', Storage::disk(VisaPendingUploads::DISK)->path($attachment->storage_key)));
            $this->assertSame((int) $this->staff['id'], (int) $attachment->uploaded_by_user_id);
        }

        $version = $this->database->table('visa_request_versions')->first();
        $this->assertSame(['1', 'employee_create', null, $this->staff['id'], null], [(string) $version->version_number, $version->source_kind, $version->source_id, (int) $version->approved_by_user_id, $version->locked_at]);
        $this->assertSame(['N1234567', 'P7654321'], json_decode($version->traveler_passports_snapshot, true));
        $this->assertSame($attachments->pluck('id')->map(fn ($id) => (int) $id)->all(), json_decode($version->attachment_ids_snapshot, true));
        $snapshot = json_decode($version->approved_snapshot, true);
        $this->assertSame(['submitted', 'سياحية', '100.500', 0], [$snapshot['status'], $snapshot['visa_type_name_ar_snapshot'], $snapshot['sale_amount'], $snapshot['requires_transport_route_snapshot']]);
        $this->assertArrayNotHasKey('profit_amount', $snapshot);
        $this->assertSame(['cash_customer', 'syria', 'regular_customer'], [$request->payment_status, $request->cash_location, $request->customer_type]);
        $this->assertSame(['cash_customer', 'syria', 'regular_customer'], [$snapshot['payment_status'], $snapshot['cash_location'], $snapshot['customer_type']]);

        $command = $this->database->table('command_attempts')->first();
        $this->assertSame([$this->staff['id'], 'visa_request.create', 'new', $this->key(), 'completed', 'visa_request', (int) $request->id],
            [(int) $command->actor_user_id, $command->command_type, $command->scope_key, $command->idempotency_key, $command->state, $command->result_kind, (int) $command->result_id]);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $command->payload_hash);
        $transition = $this->database->table('visa_state_transitions')->first();
        $this->assertSame([null, 'submitted', 'created', 'employee', (int) $command->id, (int) $request->id],
            [$transition->from_status, $transition->to_status, $transition->event_type, $transition->actor_role_snapshot, (int) $transition->command_id, (int) $transition->visa_request_id]);

        $audit = $this->database->table('audit_events')->where('event_type', 'visa_request.created')->sole();
        $this->assertSame(['visa_request', (int) $request->id, (int) $this->staff['department']], [$audit->subject_type, (int) $audit->subject_id, (int) $audit->department_id]);
        $this->assertSame(['public_id' => 'VIS-000001', 'request_mode' => 'visa', 'status' => 'submitted', 'preparation_status' => 'preparing',
            'traveler_count' => 2, 'attachment_count' => 2, 'version' => 1], json_decode($audit->after_json, true));
        foreach (['عميل', 'N1234567', 'passport.png', '100.5', $this->key()] as $private) {
            $this->assertStringNotContainsString($private, $audit->after_json.$command->payload_hash);
        }
        $this->assertSame('2', $this->nextNumber());
    }

    public function test_on_account_agency_is_stored_with_null_location_and_legacy_or_mismatched_payment_is_refused_without_a_number(): void
    {
        $this->employee();
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key('1'), $this->input(['payment_status' => 'installment']), $this->uploads()),
            ValidationException::class, 'payment_status');
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key('1'), $this->input(['customer_type' => 'agent_representative']), $this->uploads()),
            ValidationException::class, 'customer_type');
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key('1'), $this->input(['cash_location' => '']), $this->uploads()),
            ValidationException::class, 'cash_location');
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key('1'), $this->input(['payment_status' => 'on_account']), $this->uploads()),
            ValidationException::class, 'cash_location');

        $result = $this->creation->create($this->staffSession, $this->key('1'),
            $this->input(['payment_status' => 'on_account', 'cash_location' => '', 'cash_method' => '', 'customer_type' => 'agency', 'customer_name' => 'وكالة السفر']), $this->uploads());
        $this->assertSame(['public_id' => 'VIS-000001', 'replayed' => false], $result);
        $request = $this->database->table('visa_requests')->sole();
        $this->assertSame(['on_account', null, 'agency', 'وكالة السفر'], [$request->payment_status, $request->cash_location, $request->customer_type, $request->customer_name]);
        $snapshot = json_decode($this->database->table('visa_request_versions')->sole()->approved_snapshot, true);
        $this->assertArrayHasKey('cash_location', $snapshot);
        $this->assertSame(['on_account', null, 'agency'], [$snapshot['payment_status'], $snapshot['cash_location'], $snapshot['customer_type']]);

        // The same key with a cash location added is different data: refused, never a second request.
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key('1'),
            $this->input(['payment_status' => 'cash_customer', 'cash_location' => 'uae', 'customer_type' => 'agency', 'customer_name' => 'وكالة السفر']), $this->uploads()),
            ValidationException::class, 'idempotency_key');
        $this->assertSame(1, $this->database->table('visa_requests')->count());
    }

    public function test_same_key_and_payload_replays_without_new_rows_numbers_or_files(): void
    {
        $this->employee();
        $first = $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads());
        $counts = $this->counts();

        $replay = $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads());

        $this->assertSame(['public_id' => $first['public_id'], 'replayed' => true], $replay);
        $this->assertSame($counts, $this->counts());
        $this->assertSame('2', $this->nextNumber());
    }

    public function test_same_key_with_different_data_or_file_identity_is_refused(): void
    {
        $this->employee();
        $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads());

        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(['customer_name' => 'عميل آخر']), $this->uploads()),
            ValidationException::class, 'idempotency_key');
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(), [$this->upload('renamed.png', 'png'), $this->upload('form.pdf', 'pdf')]),
            ValidationException::class, 'idempotency_key');
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(), array_reverse($this->uploads())),
            ValidationException::class, 'idempotency_key');
    }

    public function test_a_new_key_is_an_intended_new_request(): void
    {
        $this->employee();
        $this->creation->create($this->staffSession, $this->key('1'), $this->input(), $this->uploads());
        $second = $this->creation->create($this->staffSession, $this->key('2'), $this->input(), $this->uploads());

        $this->assertSame(['public_id' => 'VIS-000002', 'replayed' => false], $second);
        $this->assertSame(2, $this->database->table('visa_requests')->count());
    }

    public function test_route_flag_is_copied_from_the_live_service_and_later_catalog_edits_do_not_reinterpret_it(): void
    {
        $this->employee();
        $route = ['request_mode' => 'service', 'visa_type_id' => '', 'service_id' => (string) $this->catalog['route'], 'transport_from' => 'دمشق', 'transport_to' => 'عمان'];
        $this->creation->create($this->staffSession, $this->key(), $this->input($route), $this->uploads());
        $this->database->table('visa_services')->where('id', $this->catalog['route'])->update(['requires_transport_route' => 0]);

        $request = $this->database->table('visa_requests')->first();
        $this->assertSame(['1', 'دمشق', 'عمان', 'نقل بري', 'Land transport'], [(string) $request->requires_transport_route_snapshot, $request->transport_from, $request->transport_to, $request->service_name_ar_snapshot, $request->service_name_en_snapshot]);
    }

    public function test_route_rules_are_field_errors_before_any_number_is_reserved(): void
    {
        $this->employee();
        $route = ['request_mode' => 'service', 'visa_type_id' => '', 'service_id' => (string) $this->catalog['route']];
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input($route + ['transport_from' => 'دمشق']), $this->uploads()), ValidationException::class, 'transport_to');
        // The stored CHECK compares with utf8mb4_unicode_ci: case, accents and trailing spaces do not make endpoints different.
        foreach ([['Amman', 'amman'], ['Amman', 'Ammán'], ['Amman', 'AMMAN']] as [$from, $to]) {
            $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input($route + ['transport_from' => $from, 'transport_to' => $to]), $this->uploads()), ValidationException::class, 'transport_to');
        }
        $plain = ['request_mode' => 'service', 'visa_type_id' => '', 'service_id' => (string) $this->catalog['service'], 'transport_from' => 'دمشق', 'transport_to' => 'عمان'];
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input($plain), $this->uploads()), ValidationException::class, 'transport_from');
    }

    public function test_catalog_must_be_active_and_belong_to_the_selected_country(): void
    {
        $this->employee();
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(['visa_type_id' => (string) $this->catalog['foreignType']]), $this->uploads()), ValidationException::class, 'visa_type_id');
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(['request_mode' => 'service', 'visa_type_id' => '', 'service_id' => '999999999']), $this->uploads()), ValidationException::class, 'service_id');
        $this->database->table('visa_suppliers')->update(['status' => 'inactive']);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads()), ValidationException::class, 'supplier_id');
        $this->database->table('visa_countries')->where('id', $this->catalog['country'])->update(['status' => 'inactive']);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(['supplier_id' => '']), $this->uploads()), ValidationException::class, 'country_id');
    }

    public function test_other_mode_without_country_and_twenty_travelers_with_custom_supplier(): void
    {
        $this->employee();
        $passports = array_map(fn (int $n): string => sprintf('X%07d', $n), range(1, 20));
        $this->creation->create($this->staffSession, $this->key(), $this->input(['request_mode' => 'other', 'country_id' => '', 'visa_type_id' => '', 'supplier_id' => '',
            'custom_supplier_name' => 'مورد خارجي', 'passports' => $passports]), $this->uploads());

        $request = $this->database->table('visa_requests')->first();
        $this->assertSame([null, null, 'مورد خارجي'], [$request->country_id, $request->supplier_id, $request->custom_supplier_name]);
        $this->assertSame(20, $this->database->table('visa_travelers')->count());
        $this->assertCount(20, json_decode($this->database->table('visa_request_versions')->value('traveler_passports_snapshot'), true));
    }

    public function test_invalid_key_input_or_files_are_refused_without_numbers_or_storage(): void
    {
        $this->employee();
        $this->refused(fn () => $this->creation->create($this->staffSession, 'short', $this->input(), $this->uploads()), ValidationException::class, 'idempotency_key');
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(['status' => 'issued']), $this->uploads()), ValidationException::class, 'status');
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(), []), ValidationException::class, 'attachments');
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(), [$this->upload('fake.pdf', 'png')]), ValidationException::class, 'attachments.0');
    }

    public function test_visa_head_hr_and_owner_cannot_create_even_with_malformed_input(): void
    {
        $this->signedIn('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->refused(fn () => $this->creation->create($this->staffSession, 'bad', ['status' => 'issued'], 'not files'), AuthorizationException::class);
        $this->refused(fn () => $this->creation->create($this->session, 'bad', [], []), ValidationException::class, 'login');
    }

    public function test_hr_cannot_create(): void
    {
        $this->signedIn('hr');
        $this->refused(fn () => $this->creation->create($this->staffSession, 'bad', [], []), AuthorizationException::class);
    }

    public function test_employee_outside_visa_or_with_stale_or_revoked_session_is_refused(): void
    {
        $this->employee();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'VISX']);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads()), AuthorizationException::class);
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'VISA', 'status' => 'inactive']);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads()), ValidationException::class, 'login');
    }

    public function test_changed_role_and_logged_out_sessions_are_refused(): void
    {
        $this->employee();
        $headRole = $this->database->table('roles')->where('key', 'department_head')->value('id') ?? $this->database->table('roles')->insertGetId([
            'key' => 'department_head', 'name_ar' => 'رئيس قسم', 'name_en' => 'Department head', 'is_system' => 1,
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $employeeRole = $this->database->table('users')->where('id', $this->staff['id'])->value('current_role_id');
        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_role_id' => $headRole]);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads()), ValidationException::class, 'login');

        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_role_id' => $employeeRole]);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        app(StaffSessions::class)->logout($this->staffSession);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads()), ValidationException::class, 'login');
    }

    public function test_audit_failure_rolls_back_every_row_removes_staged_files_and_burns_the_number(): void
    {
        $this->employee();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`')) {
                $armed = false;
                throw new QueryException('mariadb', $query, [], new RuntimeException('Injected audit failure.'));
            }
        });
        try {
            $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads());
            $this->fail('An audit failure must propagate.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('Injected audit failure.', $error->getMessage());
        }
        $this->assertSame(0, $this->database->transactionLevel());
        foreach (self::CHILDREN as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->assertSame([], $this->diskFiles());
        $this->assertSame('2', $this->nextNumber());

        $this->assertSame(['public_id' => 'VIS-000002', 'replayed' => false], $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads()));
    }

    public function test_deadlock_retry_reuses_the_single_staged_file_set(): void
    {
        $this->employee();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `visa_state_transitions`')) {
                $armed = false;
                throw new QueryException('mariadb', $query, [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
            }
        });

        $this->assertSame(['public_id' => 'VIS-000001', 'replayed' => false], $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads()));
        $this->assertFalse($armed);
        $this->assertSame(1, $this->database->table('visa_requests')->count());
        $stored = $this->diskFiles();
        sort($stored);
        $keys = $this->database->table('visa_attachments')->pluck('storage_key')->all();
        sort($keys);
        $this->assertSame($keys, $stored);
    }

    public function test_concurrent_identical_commands_create_exactly_one_request(): void
    {
        $this->employee();
        $results = $this->concurrently([$this->input(), $this->input()]);

        // Either reserved number may commit first; both callers must report the one stored winner.
        usort($results, fn (array $a, array $b): int => (int) $a['replayed'] <=> (int) $b['replayed']);
        $winner = $this->database->table('visa_requests')->sole()->public_id;
        $this->assertContains($winner, ['VIS-000001', 'VIS-000002']);
        $this->assertSame([['public_id' => $winner, 'replayed' => false], ['public_id' => $winner, 'replayed' => true]], $results);
        $this->assertExactlyOneCommittedRequest();
        $this->assertContains($this->nextNumber(), ['2', '3']);
    }

    private function assertExactlyOneCommittedRequest(): void
    {
        foreach (['visa_requests', 'command_attempts', 'visa_request_versions', 'visa_state_transitions'] as $table) {
            $this->assertSame(1, $this->database->table($table)->count(), $table);
        }
        $keys = $this->database->table('visa_attachments')->pluck('storage_key')->all();
        $stored = $this->diskFiles();
        sort($keys);
        sort($stored);
        $this->assertCount(2, $keys);
        $this->assertSame($keys, $stored, 'Only the committed file set remains; the other worker removed its own copies.');
    }

    public function test_failure_after_commit_keeps_committed_rows_and_bytes_and_retry_replays(): void
    {
        $this->employee();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`')) {
                $armed = false;
                $this->database->afterCommit(fn () => throw new RuntimeException('Injected acknowledgement failure.'));
            }
        });
        try {
            $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads());
            $this->fail('An after-commit failure must propagate, not report success.');
        } catch (RuntimeException $error) {
            $this->assertSame('Injected acknowledgement failure.', $error->getMessage());
        }
        $this->assertFalse($armed);
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertExactlyOneCommittedRequest();
        $this->assertSame('VIS-000001', $this->database->table('visa_requests')->value('public_id'));
        foreach ($this->database->table('visa_attachments')->get() as $attachment) {
            $this->assertSame($attachment->sha256, hash_file('sha256', Storage::disk(VisaPendingUploads::DISK)->path($attachment->storage_key)));
        }

        $this->assertSame(['public_id' => 'VIS-000001', 'replayed' => true], $this->creation->create($this->staffSession, $this->key(), $this->input(), $this->uploads()));
        $this->assertExactlyOneCommittedRequest();
        $this->assertSame('2', $this->nextNumber());
    }

    public function test_concurrent_same_key_with_different_payload_creates_one_and_refuses_the_other(): void
    {
        $this->employee();
        $results = $this->concurrently([$this->input(), $this->input(['customer_name' => 'عميل مختلف'])]);

        $created = array_values(array_filter($results, fn (array $result): bool => isset($result['public_id'])));
        $refused = array_values(array_filter($results, fn (array $result): bool => isset($result['errors'])));
        $this->assertCount(1, $created);
        $this->assertCount(1, $refused);
        $this->assertArrayHasKey('idempotency_key', $refused[0]['errors']);
        $this->assertSame($this->database->table('visa_requests')->sole()->public_id, $created[0]['public_id']);
        $this->assertFalse($created[0]['replayed']);
        $this->assertExactlyOneCommittedRequest();
    }

    /** Two real PHP workers share the employee session and key; the sequence lock holds both after their prechecks. */
    private function concurrently(array $inputs): array
    {
        $this->staffSession->save();
        $script = <<<'PHP'
            require getcwd().'/vendor/autoload.php';
            $app = require getcwd().'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            [, $sessionId, $directory, $disk, $timestamp, $key, $payload] = $argv;
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
                'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            ]));
            config()->set('session.driver', 'file');
            config()->set('filesystems.disks.visa_attachments.root', $disk);
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = '.(int) $timestamp);
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, $directory, 120));
            $session->setId($sessionId);
            $session->start();
            $data = json_decode($payload, true);
            $files = array_map(fn (array $file) => new Illuminate\Http\UploadedFile($file[0], $file[1], null, UPLOAD_ERR_OK, true), $data['files']);
            fwrite(STDERR, "READY\n");
            try {
                echo json_encode(app(App\Visa\VisaRequestCreation::class)->create($session, $key, $data['input'], $files));
            } catch (Illuminate\Validation\ValidationException $error) {
                echo json_encode(['errors' => $error->errors()]);
            }
            PHP;
        $timestamp = (string) $this->database->selectOne('SELECT UNIX_TIMESTAMP() AS now')->now;
        $processes = [];
        foreach ($inputs as $input) {
            $files = array_map(fn (UploadedFile $file): array => [$file->getRealPath(), $file->getClientOriginalName()], $this->uploads());
            $processes[] = new Process([PHP_BINARY, '-r', $script, $this->staffSession->getId(), $this->sessionDirectory, $this->files.'/disk', $timestamp, $this->key(),
                json_encode(['input' => $input, 'files' => $files], JSON_THROW_ON_ERROR)], base_path(), ['APP_KEY' => config('app.key')], null, 60);
        }
        $this->database->beginTransaction();
        $this->database->table('visa_request_sequences')->where('id', 1)->lockForUpdate()->first();
        try {
            foreach ($processes as $process) {
                $process->start();
            }
            foreach ($processes as $process) {
                $this->waitUntilReady($process);
            }
            usleep(1000000);
            foreach ($processes as $process) {
                $this->assertTrue($process->isRunning(), $process->getErrorOutput().$process->getOutput());
            }
        } finally {
            $this->database->rollBack();
        }
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    private function waitUntilReady(Process $process): void
    {
        $deadline = microtime(true) + 20;
        while (! str_contains($process->getErrorOutput(), 'READY')) {
            if (! $process->isRunning() || microtime(true) >= $deadline) {
                $this->fail('Create worker did not become ready: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(10000);
        }
    }

    public function test_v_ux3a_new_request_needs_a_supplier_while_a_completed_supplierless_replay_still_replays(): void
    {
        $this->employee();
        // Neither a catalog supplier nor an other name: refused before any number, file or row (VisaRequestInput itself still accepts it).
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key('1'), $this->input(['supplier_id' => '']), $this->uploads()), ValidationException::class, 'supplier_id');
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key('1'), $this->input(['supplier_id' => '', 'custom_supplier_name' => " \u{00A0} "]), $this->uploads()), ValidationException::class, 'supplier_id');

        // The other-name escape alone is enough.
        $custom = $this->creation->create($this->staffSession, $this->key('2'), $this->input(['supplier_id' => '', 'custom_supplier_name' => 'مورد خارجي']), $this->uploads());
        $this->assertSame(['VIS-000001', false], [$custom['public_id'], $custom['replayed']]);

        // A command completed before the rule (its recorded payload had no supplier) replays to its request; nothing new is created.
        // Same names and bytes give the same file part of the payload, as in the existing replay tests.
        $first = $this->creation->create($this->staffSession, $this->key('3'), $this->input(), $this->uploads());
        $old = $this->input(['supplier_id' => '']);
        $hash = (new \ReflectionMethod(VisaRequestCreation::class, 'payloadHash'))->invoke($this->creation,
            app(VisaRequestInput::class)->normalize($old), app(VisaPendingUploads::class)->inspect($this->uploads()));
        $this->database->table('command_attempts')->where('idempotency_key', $this->key('3'))->update(['payload_hash' => $hash]);
        $counts = $this->counts();
        $this->assertSame(['public_id' => $first['public_id'], 'replayed' => true], $this->creation->create($this->staffSession, $this->key('3'), $old, $this->uploads()));
        $this->assertSame($counts, $this->counts());
    }

    public function test_s14b_completed_historical_cash_command_replays_while_new_cash_without_detail_is_refused(): void
    {
        $this->employee();
        // A cash form submitted before S14-B carries no method or channel keys at all.
        $legacy = $this->input();
        unset($legacy['cash_method'], $legacy['cash_channel']);

        // A new command with that old form is refused before any number, file or row.
        $counts = $this->counts();
        $number = $this->nextNumber();
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key('5'), $legacy, $this->uploads()), ValidationException::class, 'cash_method');
        $this->assertSame([$counts, $number], [$this->counts(), $this->nextNumber()]);

        // A command that completed before S14-B: its row has no cash detail, and its recorded hash is the pre-S14-B digest,
        // computed here from the old canonical shape (the request values without the two keys), not through payloadHash.
        $first = $this->creation->create($this->staffSession, $this->key('6'), $this->input(), $this->uploads());
        $this->database->table('visa_requests')->where('public_id', $first['public_id'])->update(['cash_method' => null, 'cash_channel' => null]);
        $values = app(VisaRequestInput::class)->normalize($legacy, true);
        unset($values['cash_method'], $values['cash_channel']);
        $files = array_map(fn (array $file): array => [$file['original_name'], $file['mime_type'], $file['size_bytes'], $file['sha256']],
            app(VisaPendingUploads::class)->inspect($this->uploads()));
        $canonical = json_encode(['request' => $values, 'files' => $files], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('cash_method', $canonical);
        $historical = app(UserSessionRows::class)->digest('caesar:command:'.VisaRequestCreation::COMMAND.':v1', $canonical);
        $this->database->table('command_attempts')->where('idempotency_key', $this->key('6'))->update(['payload_hash' => $historical]);

        $counts = $this->counts();
        $number = $this->nextNumber();
        $this->assertSame(['public_id' => $first['public_id'], 'replayed' => true], $this->creation->create($this->staffSession, $this->key('6'), $legacy, $this->uploads()));
        $this->assertSame([$counts, $number], [$this->counts(), $this->nextNumber()]);
        $this->assertNull($this->database->table('visa_requests')->where('public_id', $first['public_id'])->value('cash_method'));

        // The same key with a method now added is different data: refused, never a second request.
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key('6'), $this->input(), $this->uploads()), ValidationException::class, 'idempotency_key');
        $this->assertSame($counts, $this->counts());
    }

    public function test_s14b_new_cash_records_its_exact_detail_in_row_and_version_snapshot(): void
    {
        $this->employee();
        $result = $this->creation->create($this->staffSession, $this->key('7'),
            $this->input(['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'super_qi']), $this->uploads());
        $row = $this->database->table('visa_requests')->where('public_id', $result['public_id'])->first();
        $this->assertSame(['erbil', 'transfer', 'super_qi'], [$row->cash_location, $row->cash_method, $row->cash_channel]);
        $snapshot = json_decode($this->database->table('visa_request_versions')->where('visa_request_id', $row->id)->value('approved_snapshot'), true);
        $this->assertSame(['erbil', 'transfer', 'super_qi'], [$snapshot['cash_location'], $snapshot['cash_method'], $snapshot['cash_channel']]);
        // A mismatched combination sent directly is refused before any number or row.
        $counts = $this->counts();
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key('8'),
            $this->input(['cash_location' => 'uae', 'cash_method' => 'transfer', 'cash_channel' => 'hawala']), $this->uploads()), ValidationException::class, 'cash_method');
        $this->assertSame($counts, $this->counts());
    }
}
