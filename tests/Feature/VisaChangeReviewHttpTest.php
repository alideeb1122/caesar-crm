<?php

namespace Tests\Feature;

use App\Finance\FinanceRoutes;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Visa\VisaChangeRequests;
use App\Visa\VisaPendingUploads;
use App\Visa\VisaRequestCreation;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\Support\LegacyVisaInitialApproval;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

/**
 * Real HTTP head change review over MariaDB: the head signs in over HTTP; the employee creates and proposes through the real
 * services. No service double; ready files only through the scanner fixture that stands in for the future scanner.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaChangeReviewHttpTest extends StaffSetupTestCase
{
    use LegacyVisaInitialApproval;

    private const TABLES = [
        'finance_recipients', 'finance_notification_attachments', 'finance_notifications', 'finance_routes',
        'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_proposals', 'visa_change_requests',
        'visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
        'visa_services', 'visa_types', 'visa_suppliers', 'visa_countries',
    ];

    private VisaChangeRequests $changes;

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
        $this->files = sys_get_temp_dir().'/crm-visa-change-review-http-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->employee = $this->member('employee', 'employee@example.test');
        $this->headB = $this->member('department_head', 'second-head@example.test');
        $times = ['created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')];
        $item = fn (string $ar, array $extra = []) => ['name_ar' => $ar, 'name_en' => null, 'normalized_name' => $ar, 'status' => 'active', 'display_order' => 1] + $extra + $times;
        $this->catalog['country'] = $this->database->table('visa_countries')->insertGetId($item('الأردن'));
        $this->catalog['type'] = $this->database->table('visa_types')->insertGetId($item('سياحية', ['country_id' => $this->catalog['country']]));
        $this->catalog['supplier'] = $this->database->table('visa_suppliers')->insertGetId($item('مورد معتمد'));
        $this->changes = app(VisaChangeRequests::class);
        // D-255 (V-BASIC2): a real request route, so every request passes the historical initial approval (legacy fixture) before its proposal.
        app(FinanceRoutes::class)->add($this->headB['session'], $this->key(), ['event_type' => 'request', 'email' => 'request-baseline@example.test']);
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
            $this->database->table('finance_notifications')->update(['previous_notification_id' => null]);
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
        return 'change-review-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    /**
     * A real employee request with a pending proposal: ready by the scanner fixture and initially approved by head B (D-255)
     * before the proposal. Without $ready its file is pending again afterwards, so decisions wait for readiness.
     */
    private function proposed(array $values, bool $ready = true): string
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, VisaPendingUploadsTest::bytes('png'));
        $publicId = app(VisaRequestCreation::class)->create($this->employee['session'], $this->key(), VisaRequestInputTest::valid([
            'country_id' => (string) $this->catalog['country'], 'visa_type_id' => (string) $this->catalog['type'], 'supplier_id' => (string) $this->catalog['supplier'],
            'phone' => '+963 11 000',
        ]), [new UploadedFile($path, 'passport.png', null, UPLOAD_ERR_OK, true)])['public_id'];
        $id = (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
        $this->database->table('visa_requests')->where('id', $id)->update(['preparation_status' => 'ready']);
        $this->database->table('visa_attachments')->where('visa_request_id', $id)
            ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->legacyInitialApproval($this->headB['session'], $publicId, $this->key(), 1);
        // S19: a proposal names the supplier (here a custom name) and/or the status only.
        $values = isset($values['custom_supplier_name']) ? ['supplier_id' => ''] + $values : $values;
        $this->changes->propose($this->employee['session'], $publicId, $this->key(), ['expected_version' => 1, 'values' => $values, 'employee_note' => 'ملاحظة <i>موظف</i>']);
        if (! $ready) {
            $this->database->table('visa_attachments')->where('visa_request_id', $id)->update(['scan_status' => 'pending_scan', 'scanned_at' => null, 'available_at' => null]);
        }

        return $publicId;
    }

    /** The detail page and the key of one command form. */
    private function detail(string $publicId, string $command): array
    {
        $html = $this->httpRequest('/staff/visa/changes/'.$publicId.'?lang=ar')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#/change[s]?/'.$publicId.'/'.$command.'\?lang=ar">.*?name="idempotency_key" value="([0-9a-f]{32})"#s', $html, $match), $command);

        return [$html, $match[1]];
    }

    private function command(string $publicId, string $command, array $data)
    {
        return $this->httpRequest('/staff/visa/changes/'.$publicId.'/'.$command.'?lang=ar', $data + ['expected_proposal' => '1', 'expected_version' => '1']);
    }

    private function rows(): array
    {
        $rows = [];
        foreach (['visa_requests', 'visa_request_versions', 'visa_change_requests', 'visa_change_proposals', 'visa_review_fields', 'visa_active_review_guards',
            'visa_state_transitions', 'command_attempts', 'audit_events', 'finance_notifications', 'finance_recipients', 'outbox_events'] as $table) {
            $rows[$table] = $this->database->table($table)->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    public function test_ready_queue_claim_reject_with_selected_fields_then_accept_locks_the_version_and_queues_finance_once(): void
    {
        $ready = $this->proposed(['custom_supplier_name' => 'اسم <b>مقترح</b>', 'status' => 'issued']);
        $pending = $this->proposed(['custom_supplier_name' => 'طلب بملفات معلقة'], false);
        $queue = $this->httpRequest('/staff/visa/changes?lang=ar')->assertOk()->getContent();
        $this->assertStringContainsString($ready, $queue);
        $this->assertStringNotContainsString($pending, $queue, 'D-163: pending files never enter the queue.');
        $this->httpRequest('/staff/visa/changes/'.$pending.'?lang=ar')->assertOk()->assertSee(trans('visa_change_ui.not_ready', [], 'ar'))
            ->assertDontSee('/visa/changes/'.$pending.'/claim', false);

        [$html, $key] = $this->detail($ready, 'claim');
        $this->assertStringContainsString(e('اسم <b>مقترح</b>'), $html);
        $this->assertStringNotContainsString('<b>مقترح</b>', $html);
        $this->assertStringContainsString(e('ملاحظة <i>موظف</i>'), $html);
        $this->assertStringContainsString(e(trans('visa_request_ui.statuses.issued', [], 'ar')), $html);
        $this->assertStringContainsString('passport.png', $html);
        $this->command($ready, 'claim', ['idempotency_key' => $key])->assertStatus(303)->assertRedirect(route('staff.visa-changes.show', ['publicId' => $ready, 'lang' => 'ar']));

        // The comparison precedes the decision area; the reject form is collapsed until needed.
        [$html, $key] = $this->detail($ready, 'reject');
        $this->assertLessThan(strpos($html, 'id="change-actions-title"'), strpos($html, 'id="change-compare-title"'));
        $this->assertMatchesRegularExpression('/<details class="visa-change-reject"\s*>/', $html);
        $this->assertStringContainsString('id="reject-select-customer_name"', $html);
        $this->assertStringContainsString('id="reject-select-phone"', $html);
        $before = $this->rows();
        $reject = ['idempotency_key' => $key, 'select' => ['supplier_id', 'status'], 'notes' => ['supplier_id' => 'رقم <b>خطأ</b>', 'status' => '']];
        $html = $this->command($ready, 'reject', $reject + ['reason' => ''])->assertStatus(422)->getContent();
        $this->assertStringContainsString('value="'.$key.'"', $html);
        $this->assertMatchesRegularExpression('/value="supplier_id" id="reject-select-supplier_id"\s+checked/', $html);
        $this->assertMatchesRegularExpression('/<details class="visa-change-reject"\s+open\s*>/', $html, 'A failed reject reopens its form.');
        $this->assertStringContainsString(e('رقم <b>خطأ</b>'), $html);
        $this->assertSame($before, $this->rows());
        $this->command($ready, 'reject', $reject + ['reason' => 'سبب <script>r</script>'])->assertStatus(303);
        $flags = $this->database->table('visa_review_fields')->where('is_flagged', 1)->orderBy('field_key')->pluck('reviewer_note', 'field_key')->all();
        $this->assertSame(['custom_supplier_name' => null, 'refund_from_supplier' => null, 'refund_to_customer' => null, 'status' => null, 'supplier_id' => 'رقم <b>خطأ</b>'], $flags,
            'A flagged status carries its refund pair so the creator can resubmit a refundable rejection.');
        $this->httpRequest('/staff/visa/changes/'.$ready.'?lang=ar')->assertOk()->assertSee(trans('visa_change_ui.awaiting_employee', ['proposal' => 1], 'ar'))
            ->assertSee(e('سبب <script>r</script>'), false)->assertDontSee('<script>r</script>', false);

        $this->changes->resubmit($this->employee['session'], $ready, $this->key(), ['expected_proposal' => 1, 'expected_version' => 1,
            'values' => ['custom_supplier_name' => 'مورد مصحح', 'status' => 'issued']]);
        [, $key] = $this->detail($ready, 'claim');
        $this->command($ready, 'claim', ['idempotency_key' => $key, 'expected_proposal' => '2'])->assertStatus(303);
        app(FinanceRoutes::class)->add($this->headB['session'], $this->key(), ['event_type' => 'approved_change', 'email' => 'finance@example.test']);
        $outbox = $this->database->table('outbox_events')->count();
        [$html, $key] = $this->detail($ready, 'accept');
        $this->assertStringContainsString(e(trans('visa_change_ui.accept_help', [], 'ar')), $html);
        $accept = ['idempotency_key' => $key, 'expected_proposal' => '2'];
        $this->command($ready, 'accept', $accept)->assertStatus(303);

        $request = $this->database->table('visa_requests')->where('public_id', $ready)->first();
        $this->assertSame([2, 'issued', 'مورد مصحح'], [(int) $request->current_version, $request->status, $request->custom_supplier_name]);
        $this->assertNotNull($this->database->table('visa_request_versions')->where('visa_request_id', $request->id)->where('version_number', 2)->value('locked_at'));
        $this->assertSame(['queued'], $this->database->table('finance_notifications')->where('event_type', 'approved_change')->pluck('status')->all());
        $this->assertSame($outbox, $this->database->table('outbox_events')->count(), 'No mail is sent from the decision.');
        $this->httpRequest('/staff/visa/changes/'.$ready.'?lang=ar')->assertOk()
            ->assertSee(trans('visa_change_ui.done.accept', ['id' => $ready, 'proposal' => 2, 'version' => 2], 'ar'))
            ->assertSee(trans('visa_change_ui.finance_statuses.queued', [], 'ar'))->assertSee(trans('visa_change_ui.no_change', [], 'ar'))
            ->assertDontSee('finance@example.test');

        // A lost accept response is retried with the same key and payload: the original result, nothing repeated.
        $before = $this->rows();
        $this->command($ready, 'accept', $accept)->assertStatus(303);
        $this->httpRequest('/staff/visa/changes/'.$ready.'?lang=ar')->assertSee(trans('visa_change_ui.done.replayed', ['id' => $ready], 'ar'));
        $this->assertSame($before, $this->rows());
        $this->command($ready, 'accept', ['idempotency_key' => $key, 'expected_proposal' => '3'])->assertStatus(422)
            ->assertSee(e(trans('visa_change.idempotency_conflict', [], 'ar')), false);
        $this->assertSame($before, $this->rows());
    }

    public function test_another_heads_claim_is_explained_and_refused_while_another_request_proceeds_and_stale_numbers_redraw(): void
    {
        $taken = $this->proposed(['custom_supplier_name' => 'طلب أول']);
        $other = $this->proposed(['custom_supplier_name' => 'طلب ثان']);
        $this->changes->claim($this->headB['session'], $taken, $this->key(), ['expected_proposal' => 1, 'expected_version' => 1]);
        $html = $this->httpRequest('/staff/visa/changes/'.$taken.'?lang=ar')->assertOk()->getContent();
        $this->assertStringContainsString(e(trans('visa_change_ui.claimed_by_other', ['name' => 'عضو', 'time' => substr((string) $this->database->table('visa_change_requests')->whereNotNull('claimed_at')->value('claimed_at'), 0, 19)], 'ar')), $html);
        $this->assertStringNotContainsString('/visa/changes/'.$taken.'/accept', $html);
        $queue = $this->httpRequest('/staff/visa/changes?lang=ar')->assertOk()->assertSee(trans('visa_change_ui.stages.claimed_by_other', [], 'ar'))->getContent();
        $this->assertStringContainsString($other, $queue);

        $before = $this->rows();
        $this->command($taken, 'accept', ['idempotency_key' => str_repeat('a', 32)])->assertStatus(422)->assertSee(e(trans('visa_change.claimed_by_other', [], 'ar')), false);
        $html = $this->command($taken, 'claim', ['idempotency_key' => str_repeat('b', 32), 'expected_proposal' => '2'])->assertStatus(422)->getContent();
        $this->assertStringContainsString(e(trans('visa_change_ui.reload', [], 'ar')), $html);
        $this->assertSame($before, $this->rows());

        [, $key] = $this->detail($other, 'claim');
        $this->command($other, 'claim', ['idempotency_key' => $key])->assertStatus(303);
        $this->assertSame(2, $this->database->table('visa_change_requests')->whereNotNull('claimed_by_user_id')->count());
        $this->httpRequest('/staff/visa/changes/VIS-999999999?lang=ar')->assertNotFound();
        $this->command('VIS-999999999', 'claim', ['idempotency_key' => str_repeat('c', 32)])->assertNotFound();
    }

    public function test_ready_change_of_another_department_is_excluded_from_queue_detail_and_commands(): void
    {
        $publicId = $this->proposed(['custom_supplier_name' => 'اسم من قسم آخر']);
        $department = app(Departments::class)->createForOwner($this->session, [
            'code' => 'CHANGE_OTHER', 'name_ar' => 'قسم آخر', 'name_en' => 'Other department', 'display_order' => 10,
        ]);
        $this->database->table('visa_requests')->where('public_id', $publicId)->update(['department_id' => $department]);
        $before = $this->rows();
        $this->httpRequest('/staff/visa/changes?lang=en')->assertOk()->assertDontSee($publicId);
        $this->httpRequest('/staff/visa/changes/'.$publicId.'?lang=en')->assertNotFound();
        $this->command($publicId, 'claim', ['idempotency_key' => $this->key()])->assertNotFound();
        $this->assertSame($before, $this->rows());
    }

    public function test_uncertain_503_on_accept_keeps_the_key_and_retry_replays_once_and_a_stale_role_post_goes_to_sign_in(): void
    {
        $publicId = $this->proposed(['custom_supplier_name' => 'اسم مقبول']);
        [, $claim] = $this->detail($publicId, 'claim');
        $this->command($publicId, 'claim', ['idempotency_key' => $claim])->assertStatus(303);
        app(FinanceRoutes::class)->add($this->headB['session'], $this->key(), ['event_type' => 'approved_change', 'email' => 'finance@example.test']);
        [, $key] = $this->detail($publicId, 'accept');
        $armed = true;
        $this->database->beforeExecuting(function (string $query, array $bindings) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`') && in_array('visa_change.approved', $bindings, true)) {
                $armed = false;
                $this->database->afterCommit(fn () => throw new RuntimeException('Injected acknowledgement failure.'));
            }
        });
        $html = $this->command($publicId, 'accept', ['idempotency_key' => $key])->assertStatus(503)->getContent();
        $this->assertStringContainsString(e(trans('visa_change_ui.uncertain', [], 'ar')), $html);
        $this->assertStringContainsString('value="'.$key.'"', $html);
        $this->assertStringNotContainsString('Injected', $html);
        $this->command($publicId, 'accept', ['idempotency_key' => $key])->assertStatus(303);
        $this->assertSame(1, $this->database->table('finance_notifications')->where('event_type', 'approved_change')->count());
        $this->assertSame(2, $this->database->table('visa_request_versions')->count());

        // A changed role makes the session stale: the post goes to sign-in and replays nothing without fresh authority.
        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_role_id' => $this->database->table('roles')->where('key', 'employee')->value('id')]);
        $before = $this->rows();
        $response = $this->command($publicId, 'accept', ['idempotency_key' => $key]);
        $response->assertStatus(302)->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame($before, $this->rows());
    }
}
