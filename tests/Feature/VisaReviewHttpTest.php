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
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

/**
 * Real HTTP head review screens over MariaDB: the head signs in over HTTP; the employee and a second head act through
 * the real services. Requests come from the real create service; ready() is the only fixture standing in for the scanner.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaReviewHttpTest extends StaffSetupTestCase
{
    private const TABLES = [
        'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_requests', 'visa_state_transitions',
        'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
        'visa_services', 'visa_types', 'visa_suppliers', 'visa_countries',
    ];

    private const CUSTOMER = 'عميل <b>سري</b>';

    private string $files;

    private array $catalog = [];

    private array $employee;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-visa-review-http-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->employee = $this->member('employee', 'employee@example.test');
        $this->catalog['country'] = $this->item('visa_countries', 'الأردن');
        $this->catalog['type'] = $this->item('visa_types', 'سياحية', ['country_id' => $this->catalog['country']]);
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

    private function item(string $table, string $ar, array $extra = []): int
    {
        return (int) $this->database->table($table)->insertGetId(array_replace(['name_ar' => $ar, 'name_en' => null, 'normalized_name' => $ar, 'status' => 'active',
            'display_order' => 1, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')], $extra));
    }

    private function key(): string
    {
        return 'review-http-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    private function request(bool $ready = true): string
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, VisaPendingUploadsTest::bytes('png'));
        $publicId = app(VisaRequestCreation::class)->create($this->employee['session'], $this->key(), VisaRequestInputTest::valid([
            'country_id' => (string) $this->catalog['country'], 'visa_type_id' => (string) $this->catalog['type'], 'customer_name' => self::CUSTOMER, 'custom_supplier_name' => 'مورد خارجي',
        ]), [new UploadedFile($path, 'passport.png', null, UPLOAD_ERR_OK, true)])['public_id'];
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

    /** The server-issued key of one command form on the head detail page. */
    private function formKey(string $html, string $command): string
    {
        $this->assertSame(1, preg_match('~/'.$command.'\?lang=\w+"[^>]*>.*?name="idempotency_key" value="([0-9a-f]{32})"~s', $html, $match), $command);

        return $match[1];
    }

    private function detail(string $publicId): string
    {
        return $this->httpRequest('/staff/visa/reviews/'.$publicId.'?lang=ar')->assertOk()->getContent();
    }

    private function submit(string $publicId, string $command, array $data)
    {
        return $this->httpRequest('/staff/visa/reviews/'.$publicId.'/'.$command.'?lang=ar', $data);
    }

    private function rows(): array
    {
        $rows = [];
        foreach (['visa_requests', 'visa_request_versions', 'visa_entry_correction_rounds', 'visa_review_fields', 'visa_active_review_guards', 'command_attempts'] as $table) {
            $rows[$table] = $this->database->table($table)->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    public function test_queue_matches_current_version_readiness_exactly_and_keeps_pending_files_out(): void
    {
        $ready = $this->request();
        $pending = $this->request(false);
        $withRemoved = $this->request();
        $missing = $this->request();
        // A removed file outside the current version must not hide an otherwise ready request.
        $file = (array) $this->database->table('visa_attachments')->where('visa_request_id', $this->requestId($withRemoved))->first();
        unset($file['id']);
        $this->database->table('visa_attachments')->insert(array_replace($file, ['storage_key' => bin2hex(random_bytes(32)), 'scan_status' => 'removed',
            'removed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'removed_by_user_id' => $this->staff['id']]));
        // A current version that lists an unknown file ID never enters the queue, even with every real file available.
        $this->database->table('visa_request_versions')->where('visa_request_id', $this->requestId($missing))->update(['attachment_ids_snapshot' => '[999999999]']);

        $queue = $this->httpRequest('/staff/visa/reviews?lang=ar&per_page=10')->assertOk()->assertHeader('Cache-Control')->getContent();
        foreach ([$ready, $withRemoved] as $id) {
            $this->assertStringContainsString('/staff/visa/reviews/'.$id.'?lang=ar', $queue);
        }
        foreach ([$pending, $missing] as $id) {
            $this->assertStringNotContainsString($id, $queue);
        }
        $this->assertStringContainsString(e(trans('visa_request_ui.page_of', ['current' => 1, 'last' => 1, 'total' => 2], 'ar')), $queue);
        $this->assertStringContainsString(e(self::CUSTOMER), $queue);
        $this->assertStringNotContainsString(self::CUSTOMER, $queue);

        // A direct current-department read is allowed and honest: no command form before readiness.
        foreach ([$pending, $missing] as $id) {
            $html = $this->detail($id);
            $this->assertStringContainsString(e(trans('visa_review_ui.not_ready', [], 'ar')), $html);
            $this->assertStringNotContainsString('/staff/visa/reviews/'.$id.'/', $html);
        }
        $this->assertStringContainsString('/staff/visa/reviews/'.$withRemoved.'/return', $this->detail($withRemoved));
        // A forged post on the pending request is refused by the service and changes nothing.
        $before = $this->rows();
        $this->submit($pending, 'return', ['idempotency_key' => str_repeat('a', 32), 'expected_version' => '1', 'reason' => 'سبب', 'select' => ['phone']])
            ->assertStatus(422)->assertSee(e(trans('visa_entry.not_ready', [], 'ar')), false);
        $this->assertSame($before, $this->rows());
        foreach ($this->database->table('visa_attachments')->pluck('storage_key') as $storageKey) {
            $this->assertStringNotContainsString($storageKey, $this->detail($ready));
        }
    }

    public function test_scope_is_the_current_department_head_only(): void
    {
        $publicId = $this->request();
        $other = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد', 'name_en' => 'HR', 'display_order' => 2]);
        $this->database->table('visa_requests')->where('public_id', $publicId)->update(['department_id' => $other]);
        $this->assertStringNotContainsString($publicId, $this->httpRequest('/staff/visa/reviews?lang=ar')->assertOk()->getContent());
        $this->httpRequest('/staff/visa/reviews/'.$publicId.'?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/visa/reviews/VIS-999999?lang=ar')->assertNotFound();
        // A changed role invalidates the old session; a fresh employee session still cannot enter the head screen.
        $this->database->table('users')->where('id', $this->staff['id'])
            ->update(['current_role_id' => $this->database->table('roles')->where('key', 'employee')->value('id')]);
        $this->httpRequest('/staff/visa/reviews?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->httpRequest('/staff/visa/reviews?lang=ar')->assertForbidden()->assertSee(e(trans('visa_entry.forbidden', [], 'ar')), false);
        $this->assertStringNotContainsString('/staff/visa/reviews', $this->httpRequest('/staff?lang=ar')->getContent());
    }

    public function test_return_claim_accept_lifecycle_with_replays_keeps_submitted_and_emits_no_financial_event(): void
    {
        $publicId = $this->request();
        $this->assertStringContainsString('/staff/visa/reviews?lang=ar', $this->httpRequest('/staff?lang=ar')->getContent());
        $key = $this->formKey($this->detail($publicId), 'return');
        $return = ['idempotency_key' => $key, 'expected_version' => '1', 'reason' => "سبب\n<script>x</script>", 'select' => ['customer_name', 'phone'],
            'notes' => ['customer_name' => 'الاسم <i>خطأ</i>', 'phone' => '']];
        $this->submit($publicId, 'return', $return)->assertStatus(303)->assertRedirect(route('staff.visa-reviews.show', ['publicId' => $publicId, 'lang' => 'ar']));
        $this->assertSame(1, $this->database->table('visa_entry_correction_rounds')->count());
        $this->assertSame([null], $this->database->table('visa_review_fields')->where('field_key', 'phone')->pluck('reviewer_note')->all());
        $this->submit($publicId, 'return', $return)->assertStatus(303);
        $this->assertSame(1, $this->database->table('visa_entry_correction_rounds')->count(), 'Same key and payload replays.');
        $this->submit($publicId, 'return', ['reason' => 'آخر'] + $return)->assertStatus(422)->assertSee(e(trans('visa_entry.idempotency_conflict', [], 'ar')), false);

        app(VisaEntryCorrection::class)->resubmit($this->employee['session'], $publicId, $this->key(),
            ['expected_round' => 1, 'expected_version' => 1, 'values' => ['customer_name' => 'اسم صحيح', 'phone' => '']]);
        $html = $this->detail($publicId);
        $this->assertStringContainsString(e("سبب\n<script>x</script>"), $html);
        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringNotContainsString('/accept', $html, 'No decision before claiming.');
        $this->submit($publicId, 'claim', ['idempotency_key' => $this->formKey($html, 'claim'), 'expected_round' => '1', 'expected_version' => '1'])->assertStatus(303);
        // A second head cannot take over or decide.
        $headB = $this->member('department_head', 'second-head@example.test');
        try {
            app(VisaEntryCorrection::class)->claim($headB['session'], $publicId, $this->key(), ['expected_round' => 1, 'expected_version' => 1]);
            $this->fail('Another head must not claim.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('review', $error->errors());
        }

        $html = $this->detail($publicId);
        $this->assertStringContainsString(e(trans('visa_review_ui.accept', [], 'ar')), $html);
        $accept = ['idempotency_key' => $this->formKey($html, 'accept'), 'expected_round' => '1', 'expected_version' => '1'];
        $this->submit($publicId, 'accept', $accept)->assertStatus(303);
        $this->httpRequest('/staff/visa/reviews/'.$publicId.'?lang=ar')->assertOk()
            ->assertSee(trans('visa_review_ui.done.accept', ['id' => $publicId, 'version' => 2], 'ar'))->assertSee('اسم صحيح');
        $this->submit($publicId, 'accept', $accept)->assertStatus(303);
        $this->assertSame(['submitted', 2], array_values((array) $this->database->table('visa_requests')->first(['status', 'current_version'])));
        $this->assertSame(2, $this->database->table('visa_request_versions')->count());
        $this->assertSame(1, $this->database->table('visa_state_transitions')->count(), 'No invented status transition.');
        $this->assertSame(0, $this->database->table('outbox_events')->count(), 'No notification or financial event.');
    }

    public function test_stale_422_and_uncertain_503_keep_key_expected_values_and_typed_input(): void
    {
        $publicId = $this->request();
        $key = $this->formKey($this->detail($publicId), 'return');
        $data = ['idempotency_key' => $key, 'expected_version' => '2', 'reason' => 'سبب مكتوب', 'select' => ['phone'], 'notes' => ['phone' => 'ملاحظة مكتوبة']];
        $before = $this->rows();
        $html = $this->submit($publicId, 'return', $data)->assertStatus(422)->getContent();
        $this->assertSame($before, $this->rows());
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertStringContainsString('name="expected_version" value="2"', $html, 'The stale value is not silently refreshed.');
        $this->assertStringContainsString('سبب مكتوب</textarea>', $html);
        $this->assertStringContainsString('ملاحظة مكتوبة</textarea>', $html);
        $this->assertStringContainsString(e(trans('visa_review_ui.reload', [], 'ar')), $html);

        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`')) {
                $armed = false;
                $this->database->afterCommit(fn () => throw new RuntimeException('Injected acknowledgement failure.'));
            }
        });
        $data['expected_version'] = '1';
        $html = $this->submit($publicId, 'return', $data)->assertStatus(503)->getContent();
        $this->assertStringContainsString(e(trans('visa_review_ui.uncertain', [], 'ar')), $html);
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertStringNotContainsString('Injected', $html);
        $this->submit($publicId, 'return', $data)->assertStatus(303);
        $this->assertSame(1, $this->database->table('visa_entry_correction_rounds')->count());
        $this->assertStringContainsString(e(trans('visa_review_ui.done.replayed', ['id' => $publicId], 'ar')), $this->detail($publicId));
    }
}
