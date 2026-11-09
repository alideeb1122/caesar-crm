<?php

namespace Tests\Feature;

use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Visa\EmployeeVisaRequests;
use App\Visa\VisaPendingUploads;
use App\Visa\VisaRequestCreation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

/**
 * Real MariaDB read scope of the employee screens: creator + current department, active-only paginated picker,
 * named inactive selections and metadata-only details. No outer transaction (VIS reservation commits on its own).
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class EmployeeVisaRequestsTest extends StaffSetupTestCase
{
    private const CHILDREN = ['visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests'];

    private const TABLES = [...self::CHILDREN, 'visa_services', 'visa_types', 'visa_suppliers', 'visa_countries'];

    private EmployeeVisaRequests $requests;

    private string $files;

    private array $catalog = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-visa-read-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        $this->requests = app(EmployeeVisaRequests::class);
    }

    protected function tearDown(): void
    {
        // Request children and catalog rows go first; the shared fixture then removes staff, sessions and departments.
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

    private function item(string $table, string $ar, array $extra = []): int
    {
        return (int) $this->database->table($table)->insertGetId(array_replace(['name_ar' => $ar, 'name_en' => null, 'normalized_name' => $ar, 'status' => 'active',
            'display_order' => 1, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')], $extra));
    }

    private function createRequest(): string
    {
        $this->catalog['country'] = $this->item('visa_countries', 'الأردن');
        $this->catalog['type'] = $this->item('visa_types', 'سياحية', ['country_id' => $this->catalog['country']]);
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, VisaPendingUploadsTest::bytes('pdf'));

        return app(VisaRequestCreation::class)->create($this->staffSession, 'read-scope-key-0001', VisaRequestInputTest::valid([
            'country_id' => (string) $this->catalog['country'], 'visa_type_id' => (string) $this->catalog['type'], 'passports' => ['N1234567'], 'custom_supplier_name' => 'مورد خارجي',
        ]), [new UploadedFile($path, 'form.pdf', null, UPLOAD_ERR_OK, true)])['public_id'];
    }

    public function test_own_list_and_detail_are_limited_to_the_creator_and_current_department(): void
    {
        $this->signedIn();
        $publicId = $this->createRequest();
        $this->assertSame([$publicId], array_column($this->requests->own($this->staffSession, 25)->items(), 'public_id'));
        $detail = $this->requests->detail($this->staffSession, $publicId);
        $this->assertSame(['N1234567'], $detail->travelers);
        $this->assertSame(['cash_customer', 'syria', 'regular_customer'], [$detail->payment_status, $detail->cash_location, $detail->customer_type]);
        // A historical row keeps its legacy values and an unknown (NULL) location and cash detail; the read side returns them unchanged.
        $this->database->table('visa_requests')->update(['payment_status' => 'installment', 'cash_location' => null, 'cash_method' => null, 'cash_channel' => null, 'customer_type' => 'agent_representative']);
        $legacy = $this->requests->detail($this->staffSession, $publicId);
        $this->assertSame(['installment', null, 'agent_representative'], [$legacy->payment_status, $legacy->cash_location, $legacy->customer_type]);
        $this->assertSame([['form.pdf', 'application/pdf', 'pending_scan']], array_map(fn (object $file): array => [$file->original_name, $file->mime_type, $file->scan_status], $detail->attachments));
        foreach (['id', 'storage_key', 'sha256', 'creator_user_id'] as $hidden) {
            $this->assertObjectNotHasProperty($hidden, $detail);
        }
        foreach ($detail->attachments as $file) {
            // Scoped download IDs and explicit file-state hints are public metadata; storage identities stay private.
            $this->assertSame(['id', 'original_name', 'mime_type', 'size_bytes', 'scan_status', 'removed_at', 'context', 'usable', 'downloadable'], array_keys((array) $file));
            foreach (['storage_key', 'sha256', 'released_sha256', 'uploaded_by_user_id'] as $hidden) {
                $this->assertObjectNotHasProperty($hidden, $file);
            }
        }
        $this->assertSame([[null, 'submitted', 'created', 'employee']], array_map(fn (object $event): array => [$event->from_status, $event->to_status, $event->event_type, $event->actor_role_snapshot], $detail->transitions));

        // Another creator (the Owner row stands in for any other user): invisible.
        $owner = (int) $this->database->table('users')->where('id', '<>', $this->staff['id'])->value('id');
        $this->database->table('visa_requests')->update(['creator_user_id' => $owner]);
        $this->assertSame(0, $this->requests->own($this->staffSession, 25)->total());
        $this->assertNull($this->requests->detail($this->staffSession, $publicId));

        // Own creator but another department: also invisible.
        $other = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد', 'name_en' => 'HR', 'display_order' => 2]);
        $this->database->table('visa_requests')->update(['creator_user_id' => $this->staff['id'], 'department_id' => $other]);
        $this->assertSame(0, $this->requests->own($this->staffSession, 25)->total());
        $this->assertNull($this->requests->detail($this->staffSession, $publicId));
    }

    public function test_page_sizes_follow_d094_with_25_default(): void
    {
        $this->signedIn();
        foreach ([10 => 10, 25 => 25, 50 => 50, 100 => 100, 20 => 25, 0 => 25, 1000 => 25] as $asked => $used) {
            $this->assertSame($used, $this->requests->own($this->staffSession, $asked)->perPage());
        }
    }

    public function test_picker_lists_only_active_entries_25_per_page_with_literal_search_and_country_scope(): void
    {
        $this->signedIn();
        $countries = [];
        for ($i = 1; $i <= 30; $i++) {
            $countries[] = $this->item('visa_countries', 'بلد '.$i.($i === 7 ? '%' : ''));
        }
        $inactive = $this->item('visa_countries', 'بلد مغلق', ['status' => 'inactive']);
        $page = $this->requests->options($this->staffSession, 'country', null, null);
        $this->assertSame([30, 25, 2], [$page->total(), count($page->items()), $page->lastPage()]);
        $this->assertNotContains($inactive, array_map(fn (object $row): int => (int) $row->id, $page->items()));
        $this->assertSame(['بلد 7%'], array_column($this->requests->options($this->staffSession, 'country', null, '%')->items(), 'name_ar'));

        $type = $this->item('visa_types', 'سياحية', ['country_id' => $countries[0]]);
        $this->item('visa_types', 'عمل', ['country_id' => $countries[1]]);
        $this->assertSame([$type], array_map(fn (object $row): int => (int) $row->id, $this->requests->options($this->staffSession, 'type', $countries[0], null)->items()));
        $this->assertSame(0, $this->requests->options($this->staffSession, 'type', null, null)->total(), 'No country means no types.');

        $selection = $this->requests->selection($this->staffSession, ['country' => $inactive, 'type' => 999999, 'service' => null, 'supplier' => null]);
        $this->assertSame(['بلد مغلق', 'inactive'], [$selection['country']->name_ar, $selection['country']->status], 'An inactive choice stays named.');
        $this->assertNull($selection['type']);

        try {
            $this->requests->options($this->staffSession, 'users', null, null);
            $this->fail('Unknown kinds are refused.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('picker', $error->errors());
        }
        try {
            $this->requests->options($this->staffSession, 'country', null, "bad\u{202E}");
            $this->fail('Unsafe search is refused.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('q', $error->errors());
        }
    }

    public function test_other_roles_are_refused_before_any_malformed_input_is_examined(): void
    {
        $this->signedIn('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        foreach ([
            fn () => $this->requests->options($this->staffSession, 'users', null, "bad\u{202E}"),
            fn () => $this->requests->selection($this->staffSession, []),
            fn () => $this->requests->own($this->staffSession, 25),
            fn () => $this->requests->detail($this->staffSession, 'VIS-000001'),
        ] as $read) {
            try {
                $read();
                $this->fail('Only the VISA employee may read.');
            } catch (AuthorizationException) {
                $this->assertSame(0, $this->database->transactionLevel());
            }
        }
    }
}
