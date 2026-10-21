<?php

namespace Tests\Feature;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Organization\StaffAccountCreation;
use App\Visa\VisaEntryCorrection;
use App\Visa\VisaPendingUploads;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * Real HTTP employee entry correction over MariaDB: the employee signs in and creates the request over HTTP; the head
 * returns it through the real VisaEntryCorrection service. No service double, no fixture marks anything as resubmitted.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaEntryResubmitHttpTest extends StaffSetupTestCase
{
    private const TABLES = [
        'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_requests', 'visa_state_transitions',
        'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
        'visa_services', 'visa_types', 'visa_suppliers', 'visa_countries',
    ];

    private string $files;

    private array $catalog = [];

    private array $head;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-visa-resubmit-http-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        $this->activeStaff('employee');
        $this->head = $this->member('department_head', 'head@example.test');
        $this->catalog['country'] = $this->item('visa_countries', 'الأردن');
        $this->catalog['otherCountry'] = $this->item('visa_countries', 'مصر');
        $this->catalog['type'] = $this->item('visa_types', 'سياحية', ['country_id' => $this->catalog['country']]);
        $this->catalog['supplier'] = $this->item('visa_suppliers', 'مورد');
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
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

    private function member(string $role, string $email): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'رئيس', 'display_name_en' => 'Head', 'recovery_email' => $email,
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

    private function item(string $table, string $ar, array $extra = []): int
    {
        return (int) $this->database->table($table)->insertGetId(array_replace(['name_ar' => $ar, 'name_en' => null, 'normalized_name' => $ar, 'status' => 'active',
            'display_order' => 1, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')], $extra));
    }

    private function key(): string
    {
        return 'resubmit-http-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    /** Creates a request over HTTP and has the head return the given fields (ready only by the scanner fixture). */
    private function returned(array $fields): string
    {
        $html = $this->httpRequest('/staff/visa/requests/create?lang=ar')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, VisaPendingUploadsTest::bytes('png'));
        $this->httpRequest('/staff/visa/requests?lang=ar', [
            'idempotency_key' => $match[1], 'request_mode' => 'visa', 'country_id' => (string) $this->catalog['country'], 'visa_type_id' => (string) $this->catalog['type'],
            'supplier_id' => (string) $this->catalog['supplier'], 'payment_status' => 'on_account', 'customer_type' => 'regular_customer',
            'customer_name' => 'عميل أصلي', 'phone' => '+963 11 000', 'submission_date' => '2026-10-18', 'currency_code' => 'USD', 'sale_amount' => '100',
            'cost_amount' => '1', 'initial_notes' => 'ملاحظة', 'passport_lines' => "N1234567\nP7654321", 'attachments' => [new UploadedFile($path, 'p.png', null, UPLOAD_ERR_OK, true)],
        ])->assertStatus(303);
        $publicId = (string) $this->database->table('visa_requests')->orderByDesc('id')->value('public_id');
        $id = (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
        $this->database->table('visa_requests')->where('id', $id)->update(['preparation_status' => 'ready']);
        $this->database->table('visa_attachments')->where('visa_request_id', $id)
            ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(VisaEntryCorrection::class)->returnForCorrection($this->head['session'], $publicId, $this->key(),
            ['expected_version' => 1, 'reason' => 'سبب <script>r</script>', 'fields' => $fields]);

        return $publicId;
    }

    private function form(string $publicId): array
    {
        $html = $this->httpRequest('/staff/visa/requests/'.$publicId.'/correction?lang=ar')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));

        return [$html, $match[1]];
    }

    private function submit(string $publicId, array $data)
    {
        return $this->httpRequest('/staff/visa/requests/'.$publicId.'/correction?lang=ar', $data + ['expected_round' => '1', 'expected_version' => '1']);
    }

    private function rows(): array
    {
        $rows = [];
        foreach (['visa_requests', 'visa_entry_correction_rounds', 'visa_review_fields', 'command_attempts', 'audit_events'] as $table) {
            $rows[$table] = $this->database->table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    public function test_only_selected_fields_are_named_and_resubmit_posts_a_nullable_clear_once(): void
    {
        $publicId = $this->returned(['customer_name' => 'الاسم <b>خطأ</b>', 'phone' => null, 'supplier_id' => null]);
        $this->httpRequest('/staff/visa/requests/'.$publicId.'?lang=ar')->assertOk()
            ->assertSee('/staff/visa/requests/'.$publicId.'/correction?lang=ar', false)->assertSee(e('سبب <script>r</script>'), false)->assertDontSee('<script>r</script>', false);
        [$html, $key] = $this->form($publicId);
        $this->assertSame(3, preg_match_all('/name="values\[/', $html));
        $this->assertMatchesRegularExpression('/name="values\[supplier_id\]" data-keep-empty/', $html);
        $this->assertStringContainsString(e('الاسم <b>خطأ</b>'), $html);
        $this->assertStringContainsString('N1234567', $html, 'Unselected travelers are shown read-only.');
        $this->assertStringNotContainsString('name="values[passports]"', $html);

        $data = ['idempotency_key' => $key, 'intent' => 'save', 'values' => ['customer_name' => 'عميل مصحح', 'phone' => '', 'supplier_id' => '']];
        $this->submit($publicId, $data)->assertStatus(303)->assertRedirect(route('staff.visa-requests.show', ['publicId' => $publicId, 'lang' => 'ar']));
        $proposed = $this->database->table('visa_review_fields')->orderBy('field_key')->pluck('proposed_value', 'field_key')->all();
        $this->assertSame(['customer_name' => '"عميل مصحح"', 'phone' => 'null', 'supplier_id' => 'null'], $proposed);
        $this->assertSame('awaiting_head', $this->database->table('visa_entry_correction_rounds')->value('state'));
        $this->submit($publicId, $data)->assertStatus(303);
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'visa_entry.resubmit')->count());
        $this->httpRequest('/staff/visa/requests/'.$publicId.'/correction?lang=ar')->assertOk()->assertSee(e(trans('visa_review_ui.correction_none', [], 'ar')), false);
    }

    public function test_422_keeps_key_values_and_expected_numbers_and_unselected_or_stale_input_changes_nothing(): void
    {
        $publicId = $this->returned(['customer_name' => null]);
        [, $key] = $this->form($publicId);
        $before = $this->rows();
        $html = $this->submit($publicId, ['idempotency_key' => $key, 'values' => ['customer_name' => 'اسم مكتوب', 'sale_amount' => '5']])->assertStatus(422)->getContent();
        $this->assertSame($before, $this->rows());
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertStringContainsString('value="اسم مكتوب"', $html);
        $this->assertStringContainsString(e(trans('visa_review_ui.unselected_error', [], 'ar')), $html);
        $html = $this->httpRequest('/staff/visa/requests/'.$publicId.'/correction?lang=ar',
            ['idempotency_key' => $key, 'expected_round' => '2', 'expected_version' => '1', 'values' => ['customer_name' => 'اسم مكتوب']])->assertStatus(422)->getContent();
        $this->assertStringContainsString('name="expected_round" value="2"', $html);
        $this->assertStringContainsString(e(trans('visa_review_ui.reload', [], 'ar')), $html);
        $this->assertSame($before, $this->rows());
        $this->assertSessionsFreeOf('اسم مكتوب');
    }

    public function test_no_javascript_picker_redraws_without_saving_and_only_for_selected_fields(): void
    {
        $publicId = $this->returned(['country_id' => null, 'visa_type_id' => null, 'customer_name' => null]);
        [$html, $key] = $this->form($publicId);
        $this->assertStringContainsString('name="intent" value="search:country"', $html);
        $values = ['country_id' => (string) $this->catalog['country'], 'visa_type_id' => (string) $this->catalog['type'], 'customer_name' => 'اسم محفوظ في النموذج'];
        $before = $this->rows();
        $search = $this->submit($publicId, ['idempotency_key' => $key, 'intent' => 'search:country', 'q' => 'مصر', 'values' => $values])->assertOk()->getContent();
        $this->assertStringContainsString('value="pick:country:'.$this->catalog['otherCountry'].'"', $search);
        $this->assertStringNotContainsString('value="pick:country:'.$this->catalog['country'].'"', $search);
        $this->assertStringContainsString('value="اسم محفوظ في النموذج"', $search);
        $picked = $this->submit($publicId, ['idempotency_key' => $key, 'intent' => 'pick:country:'.$this->catalog['otherCountry'], 'values' => $values])->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="request-country_id" value="'.$this->catalog['otherCountry'].'"\s+name="values\[country_id\]"/', $picked);
        $this->assertMatchesRegularExpression('/id="request-visa_type_id" value=""\s+name="values\[visa_type_id\]"/', $picked, 'A selected type of the old country is cleared.');
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $picked);
        $this->submit($publicId, ['idempotency_key' => $key, 'intent' => 'search:supplier', 'values' => $values])->assertStatus(422);
        $this->submit($publicId, ['idempotency_key' => $key, 'intent' => 'drop table', 'values' => $values])->assertStatus(422);
        $this->assertSame($before, $this->rows(), 'Picker posts never save.');
    }

    public function test_uncertain_503_keeps_the_key_and_retry_replays_and_other_requests_are_invisible(): void
    {
        $publicId = $this->returned(['customer_name' => null]);
        [, $key] = $this->form($publicId);
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`')) {
                $armed = false;
                $this->database->afterCommit(fn () => throw new RuntimeException('Injected acknowledgement failure.'));
            }
        });
        $data = ['idempotency_key' => $key, 'values' => ['customer_name' => 'اسم جديد']];
        $html = $this->submit($publicId, $data)->assertStatus(503)->getContent();
        $this->assertStringContainsString(e(trans('visa_review_ui.uncertain', [], 'ar')), $html);
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertStringContainsString('value="اسم جديد"', $html);
        $this->submit($publicId, $data)->assertStatus(303);
        $this->httpRequest('/staff/visa/requests/'.$publicId.'?lang=ar')->assertSee(trans('visa_review_ui.done.replayed', ['id' => $publicId], 'ar'));

        // Another creator's request: neither the correction page nor its post reveal or change anything.
        $this->database->table('visa_requests')->where('public_id', $publicId)->update(['creator_user_id' => $this->head['id']]);
        $this->httpRequest('/staff/visa/requests/'.$publicId.'/correction?lang=ar')->assertNotFound();
        $before = $this->rows();
        $this->submit($publicId, ['idempotency_key' => str_repeat('f', 32), 'values' => ['customer_name' => 'x']])->assertNotFound();
        $this->assertSame($before, $this->rows());
    }

    public function test_lost_response_replays_after_later_accept_and_a_new_key_on_the_closed_round_changes_nothing(): void
    {
        $publicId = $this->returned(['customer_name' => null]);
        [, $key] = $this->form($publicId);
        $data = ['idempotency_key' => $key, 'intent' => 'save', 'values' => ['customer_name' => 'اسم مقبول']];
        $this->submit($publicId, $data)->assertStatus(303);
        // The head decides before the employee retries the lost response: no round waits for the employee any more.
        $correction = app(VisaEntryCorrection::class);
        $correction->claim($this->head['session'], $publicId, $this->key(), ['expected_round' => 1, 'expected_version' => 1]);
        $correction->accept($this->head['session'], $publicId, $this->key(), ['expected_round' => 1, 'expected_version' => 1]);
        $this->assertSame(2, (int) $this->database->table('visa_requests')->value('current_version'));

        $before = $this->rows();
        $this->submit($publicId, $data)->assertStatus(303)->assertRedirect(route('staff.visa-requests.show', ['publicId' => $publicId, 'lang' => 'ar']));
        $this->httpRequest('/staff/visa/requests/'.$publicId.'?lang=ar')->assertOk()->assertSee(trans('visa_review_ui.done.replayed', ['id' => $publicId], 'ar'));
        $this->assertSame($before, $this->rows(), 'The replay reports the original result and writes nothing.');
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'visa_entry.resubmit')->count());

        // A new key against the closed round is refused by the service, and a picker post needs an open form.
        $html = $this->submit($publicId, ['idempotency_key' => str_repeat('e', 32)] + $data)->assertStatus(422)->getContent();
        $this->assertStringContainsString(e(trans('visa_review_ui.correction_none', [], 'ar')), $html);
        $this->assertStringContainsString(e(trans('visa_review_ui.errors_title', [], 'ar')), $html, 'A closed round still explains the refused save.');
        $this->submit($publicId, ['intent' => 'search:country'] + $data)->assertStatus(409);
        $this->assertSame($before, $this->rows());
        $this->assertSame(2, (int) $this->database->table('visa_requests')->value('current_version'));
    }

    private function assertSessionsFreeOf(string ...$values): void
    {
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            foreach ($values as $value) {
                $this->assertStringNotContainsString($value, file_get_contents($file));
            }
        }
    }
}
