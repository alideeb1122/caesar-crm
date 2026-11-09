<?php

namespace Tests\Feature;

use App\Organization\Departments;
use App\Visa\VisaPendingUploads;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * Real HTTP employee request screens over MariaDB: real staff login, session/CSRF, the real read service and the real
 * VisaRequestCreation with private pending files. Faults are injected with real database hooks, never a service double.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaRequestHttpTest extends StaffSetupTestCase
{
    private const CHILDREN = ['visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests'];

    private const TABLES = [...self::CHILDREN, 'visa_services', 'visa_types', 'visa_suppliers', 'visa_countries'];

    private const CUSTOMER = 'عميل <script>alert(1)</script> فريد';

    private string $files;

    private array $catalog = [];

    /** Set by a fault test to make every later query fail, as if the database went away. */
    private bool $databaseDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->assertSame('1', (string) $this->database->table('visa_request_sequences')->where('id', 1)->value('next_value'));
        $this->files = sys_get_temp_dir().'/crm-visa-http-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
    }

    protected function tearDown(): void
    {
        $this->databaseDown = false;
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

    private function signIn(string $role = 'employee'): void
    {
        $this->activeStaff($role);
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        }
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function item(string $table, string $ar, array $extra = []): int
    {
        return (int) $this->database->table($table)->insertGetId(array_replace(['name_ar' => $ar, 'name_en' => null, 'normalized_name' => $ar, 'status' => 'active',
            'display_order' => 1, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')], $extra));
    }

    private function seedCatalog(): void
    {
        $this->catalog['country'] = $this->item('visa_countries', 'الأردن');
        $this->catalog['type'] = $this->item('visa_types', 'سياحية', ['country_id' => $this->catalog['country']]);
    }

    private function upload(string $name = 'passport.png', string $type = 'png'): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, VisaPendingUploadsTest::bytes($type));

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }

    /** Opens the one-page form with a real GET selection and returns its server-issued key. */
    private function formKey(): string
    {
        $html = $this->httpRequest('/staff/visa/requests/create?lang=ar&mode=visa&country_id='.$this->catalog['country'].'&visa_type_id='.$this->catalog['type'])
            ->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));

        return $match[1];
    }

    private function fields(string $key, array $overrides = []): array
    {
        return array_replace([
            'idempotency_key' => $key, 'request_mode' => 'visa', 'country_id' => (string) $this->catalog['country'], 'visa_type_id' => (string) $this->catalog['type'],
            'custom_supplier_name' => 'مورد خارجي', 'payment_status' => 'cash_customer', 'cash_location' => 'syria', 'cash_method' => 'cash', 'customer_type' => 'regular_customer', 'customer_name' => self::CUSTOMER,
            'phone' => '+963 11 000', 'submission_date' => '2026-10-18', 'currency_code' => 'USD', 'sale_amount' => '100.5', 'cost_amount' => '0',
            'initial_notes' => "ملاحظة سرية\nسطر", 'passport_lines' => "N1234567\nP 765 4321\n", 'attachments' => [$this->upload(), $this->upload('form.pdf', 'pdf')],
        ], $overrides);
    }

    private function requestCount(): int
    {
        return $this->database->table('visa_requests')->count();
    }

    /** No personal value may reach the server-side session files. */
    private function assertSessionsFreeOf(string ...$values): void
    {
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            foreach ($values as $value) {
                $this->assertStringNotContainsString($value, file_get_contents($file));
            }
        }
    }

    private function asXhr(): void
    {
        $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
    }

    public function test_create_is_one_complete_page_then_native_post_creates_and_reads_a_private_pending_detail_with_real_timeline(): void
    {
        $this->signIn();
        $this->seedCatalog();
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee('/staff/visa/requests?lang=ar', false);
        $this->httpRequest('/staff/visa/requests?lang=ar')->assertOk()->assertSee(trans('visa_request_ui.empty', [], 'ar'));
        // The default page is already the whole form: choices, customer, amounts and files, with the no-JS fallback warning.
        $blank = $this->httpRequest('/staff/visa/requests/create?lang=ar')->assertOk()->getContent();
        foreach (['name="idempotency_key"', 'name="customer_name"', 'name="passport_lines"', 'name="sale_amount"', 'name="attachments[]"', 'data-visa-request-choices',
            'data-choices-fallback', 'js/visa-request-choices.js?v=', '/staff/visa/requests/options'] as $part) {
            $this->assertStringContainsString($part, $blank);
        }
        $this->assertStringContainsString(e(trans('visa_request_ui.fallback_warning', [], 'ar')), $blank);
        $this->assertMatchesRegularExpression('/name="request_mode" value="" id="request-request_mode"\s+disabled/', $blank, 'An empty choice is never posted.');
        // A partial GET selection keeps the chosen country on the same complete page.
        $partial = $this->httpRequest('/staff/visa/requests/create?lang=ar&mode=visa&country_id='.$this->catalog['country'])->assertOk()->getContent();
        $this->assertStringContainsString('name="country_id" value="'.$this->catalog['country'].'"', $partial);
        $this->assertStringContainsString('name="idempotency_key"', $partial);
        $key = $this->formKey();
        $this->assertNotSame($key, $this->formKey(), 'Every deliberate page load issues a new key.');

        $response = $this->httpRequest('/staff/visa/requests?lang=ar', $this->fields($key));
        $response->assertStatus(303)->assertRedirect(route('staff.visa-requests.show', ['publicId' => 'VIS-000001', 'lang' => 'ar']));
        $this->assertSame(1, $this->requestCount());
        $this->assertSame(['submitted', 'preparing'], array_values((array) $this->database->table('visa_requests')->first(['status', 'preparation_status'])));
        $this->assertCount(2, Storage::disk(VisaPendingUploads::DISK)->allFiles());

        $html = $this->httpRequest('/staff/visa/requests/VIS-000001?lang=ar')->assertOk()
            ->assertSee(trans('visa_request_ui.created', ['id' => 'VIS-000001'], 'ar'))->assertSee(e(self::CUSTOMER), false)->assertDontSee(self::CUSTOMER, false)
            ->assertSee(trans('visa_request_ui.scan_statuses.pending_scan', [], 'ar'))->assertSee('N1234567')->getContent();
        $this->assertSame(1, substr_count($html, 'class="timeline-item'));
        foreach ($this->database->table('visa_attachments')->pluck('storage_key') as $storageKey) {
            $this->assertStringNotContainsString($storageKey, $html);
        }
        $this->assertDoesNotMatchRegularExpression('/<a [^>]*href="[^"]*(storage|download)/i', $html);
        $this->httpRequest('/staff/visa/requests?lang=ar')->assertOk()->assertSee('VIS-000001');
        $this->assertSessionsFreeOf('فريد', 'N1234567', 'ملاحظة سرية');
    }

    public function test_xhr_creation_and_same_key_replay_create_exactly_one_request(): void
    {
        $this->signIn();
        $this->seedCatalog();
        $key = $this->formKey();
        $this->asXhr();
        $first = $this->httpRequest('/staff/visa/requests?lang=en', $this->fields($key))->assertCreated()->json();
        $this->assertSame(['VIS-000001', false], [$first['public_id'], $first['replayed']]);
        $this->assertStringEndsWith('/staff/visa/requests/VIS-000001?lang=en', $first['redirect']);
        $again = $this->httpRequest('/staff/visa/requests?lang=en', $this->fields($key))->assertOk()->json();
        $this->assertSame(['VIS-000001', true], [$again['public_id'], $again['replayed']]);
        $this->assertSame(1, $this->requestCount());
        $this->assertSame(2, $this->database->table('visa_attachments')->count());
    }

    public function test_native_422_redraws_allowlisted_input_and_the_same_key_without_saving_or_session_pii(): void
    {
        $this->signIn();
        $this->seedCatalog();
        $key = $this->formKey();
        $html = $this->httpRequest('/staff/visa/requests?lang=ar', $this->fields($key, ['customer_name' => '', 'passport_lines' => "N1234567\nبالعربي"]))
            ->assertStatus(422)->getContent();
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertStringContainsString('value="+963 11 000"', $html);
        $this->assertStringContainsString("ملاحظة سرية\nسطر</textarea>", $html);
        $this->assertStringContainsString('href="#request-customer_name"', $html);
        $this->assertStringContainsString(e(trans('visa_request_ui.passport_line', ['number' => 2], 'ar')), $html);
        $this->assertStringContainsString(e(trans('visa_request_ui.reselect_files', [], 'ar')), $html);
        $this->assertSame(0, $this->requestCount());
        $this->assertSame('1', (string) $this->database->table('visa_request_sequences')->value('next_value'), 'Validation precedes any VIS reservation.');
        $this->assertSessionsFreeOf('ملاحظة سرية', '+963 11 000');

        // Corrected retry with the retained key saves once.
        $this->httpRequest('/staff/visa/requests?lang=ar', $this->fields($key))->assertStatus(303);
        $this->assertSame(1, $this->requestCount());
    }

    public function test_native_cash_location_failures_keep_values_link_the_error_and_old_form_values_never_save(): void
    {
        $this->signIn();
        $this->seedCatalog();
        $key = $this->formKey();
        // A no-JavaScript on-account submission that still carries a location is refused and redrawn as typed.
        $html = $this->httpRequest('/staff/visa/requests?lang=en', $this->fields($key, ['payment_status' => 'on_account', 'cash_location' => 'erbil', 'cash_method' => '', 'customer_type' => 'agency']))
            ->assertStatus(422)->getContent();
        $this->assertStringContainsString('<option value="erbil" selected', $html);
        $this->assertStringContainsString('<option value="on_account" selected', $html);
        $this->assertStringContainsString('<option value="agency" selected', $html);
        $this->assertStringContainsString('href="#request-cash_location"', $html);
        $this->assertStringContainsString('id="request-cash_location-error"', $html);
        // Cash without a location, and the legacy values an old form could still post, are refused before any VIS reservation.
        $this->httpRequest('/staff/visa/requests?lang=en', $this->fields($key, ['cash_location' => '']))->assertStatus(422)->assertSee('href="#request-cash_location"', false);
        $this->httpRequest('/staff/visa/requests?lang=en', $this->fields($key, ['payment_status' => 'installment', 'cash_location' => '']))->assertStatus(422)->assertSee('href="#request-payment_status"', false);
        $this->httpRequest('/staff/visa/requests?lang=en', $this->fields($key, ['customer_type' => 'agent_representative']))->assertStatus(422)->assertSee('href="#request-customer_type"', false);
        $this->assertSame(0, $this->requestCount());
        $this->assertSame('1', (string) $this->database->table('visa_request_sequences')->value('next_value'));

        $this->httpRequest('/staff/visa/requests?lang=en', $this->fields($key, ['payment_status' => 'on_account', 'cash_location' => '', 'cash_method' => '', 'customer_type' => 'agency']))->assertStatus(303);
        $this->assertSame([1, null], [$this->requestCount(), $this->database->table('visa_requests')->value('cash_location')]);
        $detail = $this->httpRequest('/staff/visa/requests/VIS-000001?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString('On account', $detail);
        $this->assertStringContainsString('<dt>Agency name</dt>', $detail);
    }

    public function test_same_account_new_session_can_renew_csrf_without_changing_the_command_key(): void
    {
        $this->signIn();
        $this->seedCatalog();
        $key = $this->formKey();
        $this->httpRequest('/staff/visa/requests?lang=ar', $this->fields($key))->assertStatus(303);
        $this->httpRequest('/staff/logout', [])->assertRedirect();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect();
        $fresh = $this->httpRequest('/staff/visa/requests/create?lang=ar&mode=other&stage=form')->assertOk()->getContent();
        $this->assertStringContainsString('data-account-code="'.$this->staff['account_code'].'"', $fresh);
        $this->assertStringContainsString('meta name="csrf-token"', $fresh);
        $this->assertStringNotContainsString(self::CUSTOMER, $fresh);
        $this->httpRequest('/staff/visa/requests?lang=ar', $this->fields($key))
            ->assertStatus(303)->assertRedirect(route('staff.visa-requests.show', ['publicId' => 'VIS-000001', 'lang' => 'ar']));
        $this->assertSame(1, $this->requestCount());
        $this->assertSame(2, $this->database->table('visa_attachments')->count());
    }

    public function test_unknown_body_and_file_keys_are_refused_not_silently_dropped(): void
    {
        $this->signIn();
        $this->seedCatalog();
        $key = $this->formKey();
        $this->asXhr();
        $this->httpRequest('/staff/visa/requests', $this->fields($key, ['status' => 'issued', 'profit' => '5']))->assertStatus(422)
            ->assertJsonPath('errors.form.0', trans('visa_request.unknown_field', [], 'ar'));
        $this->httpRequest('/staff/visa/requests', $this->fields($key, ['extra_file' => $this->upload()]))->assertStatus(422)
            ->assertJsonStructure(['errors' => ['form']]);
        $this->httpRequest('/staff/visa/requests', $this->fields($key, ['attachments' => ['text-not-a-file']]))->assertStatus(422)
            ->assertJsonStructure(['errors' => ['attachments']]);
        $this->httpRequest('/staff/visa/requests', $this->fields($key, ['request_mode' => 'nonsense']))->assertStatus(422)
            ->assertJsonStructure(['errors' => ['request_mode']]);
        $this->assertSame(0, $this->requestCount());
        $this->flushHeaders();
        // Native: the submitted invalid mode is echoed for correction, never replaced.
        $this->httpRequest('/staff/visa/requests', $this->fields($key, ['request_mode' => 'nonsense']))->assertStatus(422)
            ->assertSee('name="request_mode" value="nonsense"', false);
    }

    public function test_after_commit_fault_is_an_uncertain_503_that_keeps_the_key_and_a_same_key_retry_replays(): void
    {
        $this->signIn();
        $this->seedCatalog();
        $key = $this->formKey();
        Log::spy();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`')) {
                $armed = false;
                $this->database->afterCommit(fn () => throw new RuntimeException('Injected acknowledgement failure.'));
            }
        });
        $html = $this->httpRequest('/staff/visa/requests?lang=ar', $this->fields($key))->assertStatus(503)->getContent();
        $this->assertFalse($armed);
        $this->assertStringContainsString(e(trans('visa_request_ui.uncertain', [], 'ar')), $html);
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertStringContainsString('value="+963 11 000"', $html);
        $this->assertSame(1, $this->requestCount(), 'The save committed even though the response could not say so.');
        Log::shouldHaveReceived('warning')->with('visa_request_create_uncertain', ['exception' => RuntimeException::class])->once();

        // Same key, same data and the same file bytes reselected: the committed request is returned, nothing is duplicated.
        $this->httpRequest('/staff/visa/requests?lang=ar', $this->fields($key))
            ->assertStatus(303)->assertRedirect(route('staff.visa-requests.show', ['publicId' => 'VIS-000001', 'lang' => 'ar']));
        $this->assertSame(1, $this->requestCount());
        $this->assertSame('2', (string) $this->database->table('visa_request_sequences')->value('next_value'));
    }

    public function test_rolled_back_save_with_database_gone_redraws_from_memory_without_querying(): void
    {
        $this->signIn();
        $this->seedCatalog();
        $key = $this->formKey();
        $this->database->beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'insert into `audit_events`')) {
                $this->databaseDown = true;
            }
            if ($this->databaseDown) {
                throw new RuntimeException('Injected database outage.');
            }
        });
        $this->asXhr();
        $this->httpRequest('/staff/visa/requests', $this->fields($key))->assertStatus(503)->assertJsonPath('outcome', 'uncertain');
        $this->flushHeaders();
        $this->databaseDown = false;
        $html = $this->httpRequest('/staff/visa/requests/create?lang=ar&mode=visa&country_id='.$this->catalog['country'].'&visa_type_id='.$this->catalog['type'].'&stage=form')->getContent();
        $this->assertStringContainsString('name="idempotency_key"', $html);
        $this->assertSame(0, $this->requestCount());

        // Native: the same hook takes the database away again, so the redraw happens while every query would fail.
        $html = $this->httpRequest('/staff/visa/requests?lang=ar', $this->fields($key))->assertStatus(503)->getContent();
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertStringContainsString('الأردن', $html, 'Chosen labels come from the pre-read, not a new query.');
        $this->databaseDown = false;
        $this->assertSame(0, $this->requestCount());
    }

    public function test_csrf_is_enforced_on_store(): void
    {
        $this->signIn();
        $this->seedCatalog();
        $key = $this->formKey();
        $this->httpRequest('/staff/visa/requests', $this->fields($key, ['_token' => 'invalid']))->assertStatus(419);
        $this->assertSame(0, $this->requestCount());
    }

    public function test_visa_head_is_refused_on_every_screen_before_malformed_input(): void
    {
        $this->signIn('department_head');
        $this->seedCatalog();
        foreach (['/staff/visa/requests', '/staff/visa/requests/create?mode=visa&picker=users&q=%E2%80%AE', '/staff/visa/requests/VIS-000001'] as $path) {
            $this->httpRequest($path)->assertForbidden()->assertSee(trans('visa_request.forbidden', [], 'ar'));
        }
        $this->httpRequest('/staff/visa/requests', ['idempotency_key' => 'x', 'status' => 'issued'])->assertForbidden();
        $this->asXhr();
        $this->httpRequest('/staff/visa/requests', ['idempotency_key' => 'x'])->assertForbidden()->assertJsonPath('message', trans('visa_request.forbidden', [], 'ar'));
        // The lookup refuses before judging any parameter, including a short supplier search that reads nothing.
        foreach (['kind=country', 'kind=supplier&q=a', 'kind=bogus&page=0', 'kind=type'] as $query) {
            $this->httpRequest('/staff/visa/requests/options?'.$query)->assertForbidden()
                ->assertJsonPath('message', trans('visa_request.forbidden', [], 'ar'))->assertJsonMissingPath('items');
        }
        $this->assertSame(0, $this->requestCount());
        $this->assertSame('1', (string) $this->database->table('visa_request_sequences')->value('next_value'));
    }

    public function test_other_creator_or_department_gets_404_and_logged_out_session_is_sent_to_sign_in(): void
    {
        $this->signIn();
        $this->seedCatalog();
        $this->httpRequest('/staff/visa/requests?lang=ar', $this->fields($this->formKey()))->assertStatus(303);
        $owner = (int) $this->database->table('users')->where('id', '<>', $this->staff['id'])->value('id');
        $this->database->table('visa_requests')->update(['creator_user_id' => $owner]);
        $this->httpRequest('/staff/visa/requests/VIS-000001?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/visa/requests?lang=ar')->assertOk()->assertDontSee('VIS-000001');
        $other = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد', 'name_en' => 'HR', 'display_order' => 2]);
        $this->database->table('visa_requests')->update(['creator_user_id' => $this->staff['id'], 'department_id' => $other]);
        $this->httpRequest('/staff/visa/requests/VIS-000001?lang=ar')->assertNotFound();

        $this->httpRequest('/staff/logout', [])->assertRedirect();
        $this->httpRequest('/staff/visa/requests?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->asXhr();
        $this->httpRequest('/staff/visa/requests', $this->fields('stale-key-000000001'))->assertStatus(401);
        $this->httpRequest('/staff/visa/requests/options?kind=country')->assertStatus(401)->assertJsonMissingPath('items');
        $this->assertSame(1, $this->requestCount());
    }

    public static function deniedStaff(): array
    {
        return [['hr'], ['other_department'], ['inactive_department']];
    }

    #[DataProvider('deniedStaff')]
    public function test_other_staff_scopes_cannot_read_or_submit_even_malformed_requests(string $case): void
    {
        $this->signIn($case === 'hr' ? 'hr' : 'employee');
        if ($case !== 'hr') {
            $this->database->table('departments')->where('id', $this->staff['department'])->update(
                $case === 'other_department' ? ['code' => 'RES'] : ['status' => 'inactive']
            );
        }
        foreach (['/staff/visa/requests/create?mode=invalid', '/staff/visa/requests'] as $path) {
            $response = $this->httpRequest($path, $path === '/staff/visa/requests' ? ['idempotency_key' => 'bad', 'status' => 'issued'] : null);
            if ($case === 'inactive_department') {
                $response->assertRedirect(route('login', ['lang' => 'ar']));
            } else {
                $response->assertForbidden();
            }
        }
        $this->assertSame(0, $this->requestCount());
        $this->assertSame('1', (string) $this->database->table('visa_request_sequences')->value('next_value'));
    }

    public function test_picker_pages_all_active_entries_and_keeps_an_inactive_choice_named_without_offering_the_form(): void
    {
        $this->signIn();
        for ($i = 1; $i <= 30; $i++) {
            $this->item('visa_countries', 'بلد '.$i);
        }
        $inactive = $this->item('visa_countries', 'بلد مغلق', ['status' => 'inactive']);
        $first = $this->httpRequest('/staff/visa/requests/create?lang=ar&mode=other&picker=country')->assertOk()->getContent();
        $this->assertSame(25, substr_count($first, 'class="visa-request-option"'));
        $this->assertStringContainsString(e(trans('visa_request_ui.page_of', ['current' => 1, 'last' => 2, 'total' => 30], 'ar')), $first);
        $this->assertStringNotContainsString('بلد مغلق', $first);
        $second = $this->httpRequest('/staff/visa/requests/create?lang=ar&mode=other&picker=country&page=2')->assertOk()->getContent();
        $this->assertSame(5, substr_count($second, 'class="visa-request-option"'));

        // The inactive choice stays named and flagged on the complete page; the save itself still refuses it.
        $chosen = $this->httpRequest('/staff/visa/requests/create?lang=ar&mode=other&country_id='.$inactive)->assertOk()->getContent();
        $this->assertStringContainsString('بلد مغلق', $chosen);
        $this->assertStringContainsString(e(trans('visa_request_ui.inactive_choice', [], 'ar')), $chosen);
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $chosen, $match));
        $this->seedCatalog();
        $this->asXhr();
        $this->httpRequest('/staff/visa/requests', $this->fields($match[1], ['request_mode' => 'other', 'country_id' => (string) $inactive, 'visa_type_id' => '']))
            ->assertStatus(422)->assertJsonStructure(['errors' => ['country_id']]);
        $this->assertSame(0, $this->requestCount());
    }

    public function test_options_lookup_pages_every_active_entry_searches_both_names_and_scopes_types_to_their_country(): void
    {
        $this->signIn();
        for ($i = 1; $i <= 30; $i++) {
            $this->item('visa_countries', 'بلد '.$i, ['display_order' => $i]);
        }
        $iraq = $this->item('visa_countries', 'العراق', ['name_en' => 'Iraq', 'normalized_name' => 'العراق', 'display_order' => 99]);
        $this->item('visa_countries', 'بلد مغلق', ['status' => 'inactive']);
        $this->asXhr();
        $first = $this->httpRequest('/staff/visa/requests/options?kind=country&lang=en')->assertOk();
        $this->assertStringContainsString('no-store', (string) $first->headers->get('Cache-Control'));
        $this->assertSame([25, 1, 2, 31], [count($first->json('items')), $first->json('page'), $first->json('last_page'), $first->json('total')]);
        $second = $this->httpRequest('/staff/visa/requests/options?kind=country&page=2')->assertOk()->json();
        $this->assertCount(6, $second['items']);
        $this->assertSame(['id' => $iraq, 'name_ar' => 'العراق', 'name_en' => 'Iraq'], end($second['items']), 'The last page reaches the last entry.');
        $this->assertNotContains('بلد مغلق', array_column([...$first->json('items'), ...$second['items']], 'name_ar'));
        foreach (['Iraq', 'raq', 'العراق', 'عراق'] as $term) {
            $this->assertSame([$iraq], array_column($this->httpRequest('/staff/visa/requests/options?kind=country&q='.rawurlencode($term))->assertOk()->json('items'), 'id'), $term);
        }

        $other = $this->item('visa_countries', 'تركيا', ['display_order' => 100]);
        $own = $this->item('visa_services', 'نقل', ['country_id' => $iraq, 'requires_transport_route' => 1]);
        $this->item('visa_services', 'نقل آخر', ['country_id' => $other, 'requires_transport_route' => 0]);
        $this->assertSame([['id' => $own, 'name_ar' => 'نقل', 'name_en' => null, 'route' => true]],
            $this->httpRequest('/staff/visa/requests/options?kind=service&country_id='.$iraq)->assertOk()->json('items'));
        $this->httpRequest('/staff/visa/requests/options?kind=service')->assertStatus(422)->assertJsonStructure(['errors' => ['country_id']]);
        foreach (['kind=bogus' => 'kind', 'kind=country&page=0' => 'page', 'kind=country&page=x' => 'page', 'kind=type&country_id=-1' => 'country_id',
            'kind=country&q=%E2%80%AE' => 'q', 'kind=country&q='.str_repeat('a', 121) => 'q', 'kind=country&q[]=x' => 'q'] as $query => $field) {
            $this->httpRequest('/staff/visa/requests/options?'.$query)->assertStatus(422)->assertJsonStructure(['errors' => [$field]])->assertJsonMissingPath('items');
        }
    }

    public function test_supplier_lookup_starts_at_two_characters_and_finds_entries_beyond_the_first_page(): void
    {
        $this->signIn();
        for ($i = 1; $i <= 30; $i++) {
            $this->item('visa_suppliers', 'مورد '.$i, ['display_order' => $i]);
        }
        $late = $this->item('visa_suppliers', 'شركة النخبة', ['name_en' => 'Elite Travel', 'display_order' => 500]);
        $this->asXhr();
        foreach (['', 'a', ' E ', 'ن'] as $short) {
            $this->httpRequest('/staff/visa/requests/options?kind=supplier&q='.rawurlencode($short))->assertOk()
                ->assertJsonPath('items', [])->assertJsonPath('short', true);
        }
        foreach (['El', 'elite', 'النخبة'] as $term) {
            $this->assertSame([$late], array_column($this->httpRequest('/staff/visa/requests/options?kind=supplier&q='.rawurlencode($term))->assertOk()->json('items'), 'id'), $term);
        }
        $all = $this->httpRequest('/staff/visa/requests/options?kind=supplier&q='.rawurlencode('مورد').'&page=2')->assertOk()->json();
        $this->assertSame([2, 2, 30, 5], [$all['page'], $all['last_page'], $all['total'], count($all['items'])]);
    }

    public function test_one_page_native_post_saves_service_with_route_and_supplier_choices(): void
    {
        $this->signIn();
        $this->seedCatalog();
        $service = $this->item('visa_services', 'نقل', ['country_id' => $this->catalog['country'], 'requires_transport_route' => 1]);
        $supplier = $this->item('visa_suppliers', 'مورد', ['name_en' => 'Supplier']);
        $html = $this->httpRequest('/staff/visa/requests/create?lang=en&mode=service&country_id='.$this->catalog['country'].'&service_id='.$service.'&supplier_id='.$supplier)
            ->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));
        $this->assertMatchesRegularExpression('/name="transport_from" value="" maxlength="120"\s+required/', $html);
        $this->assertMatchesRegularExpression('/name="custom_supplier_name" value="" maxlength="120"\s+disabled/', $html);
        $this->assertMatchesRegularExpression('/name="visa_type_id" value="" id="request-visa_type_id"\s+disabled/', $html);
        $fields = $this->fields($match[1], ['request_mode' => 'service', 'service_id' => (string) $service, 'supplier_id' => (string) $supplier,
            'transport_from' => 'عمان', 'transport_to' => 'دمشق']);
        unset($fields['visa_type_id'], $fields['custom_supplier_name']);
        $this->httpRequest('/staff/visa/requests?lang=en', $fields)->assertStatus(303);
        $this->assertSame(['service', 'عمان', 'مورد'], array_values((array) $this->database->table('visa_requests')
            ->first(['request_mode', 'transport_from', 'supplier_name_ar_snapshot'])));
    }
}
