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
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\Support\LegacyVisaInitialApproval;
use Tests\Support\StaffSetupTestCase;

/**
 * Real HTTP employee change proposal and correction over MariaDB: the employee signs in and creates the request over HTTP;
 * heads claim, reject and accept through the real VisaChangeRequests service. No service double; ready files only through
 * the scanner fixture that stands in for the future scanner.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaChangeProposalHttpTest extends StaffSetupTestCase
{
    use LegacyVisaInitialApproval;

    private const TABLES = [
        'finance_recipients', 'finance_notification_attachments', 'finance_notifications', 'finance_routes',
        'visa_active_review_guards', 'visa_review_fields', 'visa_entry_correction_rounds', 'visa_change_proposals', 'visa_change_requests',
        'visa_state_transitions', 'command_attempts', 'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests',
        'visa_services', 'visa_types', 'visa_suppliers', 'visa_countries',
    ];

    private string $files;

    private array $catalog = [];

    private array $head;

    private array $headB;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-visa-change-http-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        $this->activeStaff('employee');
        $this->head = $this->member('department_head', 'head@example.test');
        $this->headB = $this->member('department_head', 'second-head@example.test');
        $this->catalog['country'] = $this->item('visa_countries', 'الأردن');
        $this->catalog['otherCountry'] = $this->item('visa_countries', 'مصر');
        $this->catalog['type'] = $this->item('visa_types', 'سياحية', ['country_id' => $this->catalog['country']]);
        $this->catalog['supplier'] = $this->item('visa_suppliers', 'مورد');
        $this->catalog['otherSupplier'] = $this->item('visa_suppliers', 'مورد آخر');
        // D-255 (V-BASIC2): a real request route, so ready requests pass the historical initial approval (legacy fixture) before any proposal.
        app(FinanceRoutes::class)->add($this->head['session'], $this->key(), ['event_type' => 'request', 'email' => 'request-baseline@example.test']);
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
        return 'change-http-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    /** Creates an own request over HTTP; ready by the scanner fixture, then the historical D-255 initial lock of head A (legacy fixture). */
    private function created(bool $ready = true): string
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
        if ($ready) {
            $id = (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
            $this->database->table('visa_requests')->where('id', $id)->update(['preparation_status' => 'ready']);
            $this->database->table('visa_attachments')->where('visa_request_id', $id)
                ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            $this->legacyInitialApproval($this->head['session'], $publicId, $this->key(), 1);
        }

        return $publicId;
    }

    /** The change page and its submission key. */
    private function page(string $publicId): array
    {
        $html = $this->httpRequest('/staff/visa/requests/'.$publicId.'/change?lang=ar')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));

        return [$html, $match[1]];
    }

    private function send(string $publicId, string $command, array $data)
    {
        return $this->httpRequest('/staff/visa/requests/'.$publicId.'/change/'.$command.'?lang=ar', $data + ['expected_version' => '1']);
    }

    private function rows(): array
    {
        $rows = [];
        foreach (['visa_requests', 'visa_travelers', 'visa_request_versions', 'visa_change_requests', 'visa_change_proposals', 'visa_review_fields',
            'visa_active_review_guards', 'command_attempts', 'audit_events', 'finance_notifications', 'outbox_events'] as $table) {
            $rows[$table] = $this->database->table($table)->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    private function decide(string $publicId, string $command, int $proposal, array $extra = []): void
    {
        app(VisaChangeRequests::class)->{$command}($this->head['session'], $publicId, $this->key(), ['expected_proposal' => $proposal, 'expected_version' => 1] + $extra);
    }

    public function test_only_ticked_fields_are_sent_with_a_nullable_clear_and_the_status_and_history_show_both_values(): void
    {
        $publicId = $this->created();
        $this->httpRequest('/staff/visa/requests/'.$publicId.'?lang=ar')->assertOk()->assertSee('/staff/visa/requests/'.$publicId.'/change?lang=ar', false);
        [$html, $key] = $this->page($publicId);
        $this->assertSame(0, preg_match_all('/name="values\[/', $html), 'Nothing is editable before fields are ticked.');
        $this->assertStringContainsString('p.png', $html, 'The retained file snapshot is listed by its own metadata.');
        $before = $this->rows();

        // No-JavaScript selection redraw: the ticked fields open with their approved values; nothing is saved.
        $ticked = ['idempotency_key' => $key, 'intent' => 'select', 'change' => ['supplier_id', 'status']];
        $html = $this->send($publicId, 'propose', $ticked)->assertOk()->getContent();
        $this->assertSame(5, preg_match_all('/name="values\[/', $html), 'Supplier has two forms; status also exposes both refund amounts.');
        $this->assertStringContainsString('name="values[custom_supplier_name]"', $html);
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertSame($before, $this->rows());

        $data = ['idempotency_key' => $key, 'intent' => 'save', 'change' => ['supplier_id', 'status'], 'employee_note' => 'ملاحظة <i>الموظف</i>',
            'values' => ['supplier_id' => '', 'custom_supplier_name' => 'اسم <b>جديد</b>', 'status' => 'issued']];
        $this->send($publicId, 'propose', $data)->assertStatus(303)->assertRedirect(route('staff.visa-requests.change', ['publicId' => $publicId, 'lang' => 'ar']));
        $fields = $this->database->table('visa_review_fields')->orderBy('display_order')->pluck('proposed_value', 'field_key')->all();
        $this->assertSame(['supplier_id' => 'null', 'custom_supplier_name' => '"اسم <b>جديد</b>"', 'status' => '"issued"'], $fields);
        $this->assertSame('عميل أصلي', $this->database->table('visa_requests')->value('customer_name'), 'The approved row is unchanged.');
        $this->assertSame('submitted', $this->database->table('visa_requests')->value('status'));
        $this->assertSame('ملاحظة <i>الموظف</i>', $this->database->table('visa_change_proposals')->value('employee_note'));

        $html = $this->httpRequest('/staff/visa/requests/'.$publicId.'/change?lang=ar')->assertOk()
            ->assertSee(trans('visa_change_ui.done.propose', ['id' => $publicId, 'proposal' => 1], 'ar'))
            ->assertSee(trans('visa_change_ui.awaiting_head_employee', ['proposal' => 1], 'ar'))->getContent();
        $this->assertStringContainsString(e('اسم <b>جديد</b>'), $html);
        $this->assertStringNotContainsString('<b>جديد</b>', $html);
        $this->assertStringContainsString(e(trans('visa_request_ui.statuses.issued', [], 'ar')), $html);
        $this->assertSame(0, preg_match_all('/name="values\[/', $html), 'A proposal waiting for the head is not editable.');

        // The same key and payload replay the original outcome.
        $this->send($publicId, 'propose', $data)->assertStatus(303);
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'visa_change.propose')->count());
        $this->assertSame(1, $this->database->table('visa_change_proposals')->count());
        $this->assertSessionsFreeOf('اسم <b>جديد</b>', 'ملاحظة <i>الموظف</i>');
    }

    public function test_422_keeps_key_values_and_ticks_while_closed_fields_and_stale_versions_change_nothing(): void
    {
        $publicId = $this->created();
        [, $key] = $this->page($publicId);
        $before = $this->rows();
        $base = ['idempotency_key' => $key, 'intent' => 'save'];

        $html = $this->send($publicId, 'propose', $base + ['change' => ['supplier_id'], 'values' => ['supplier_id' => (string) $this->catalog['supplier'], 'custom_supplier_name' => '']])->assertStatus(422)->getContent();
        $this->assertStringContainsString(e(trans('visa_change.no_difference', [], 'ar')), $html);
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertMatchesRegularExpression('/name="change\[\]" value="supplier_id" id="change-supplier_id"\s+checked/', $html);

        // A ticked field that was never opened (or posted as an array) is refused before the service; nothing is sent.
        $html = $this->send($publicId, 'propose', $base + ['change' => ['status'], 'values' => ['status' => ['x']]])->assertStatus(422)->getContent();
        $this->assertStringContainsString(e(trans('visa_change_ui.select_first', [], 'ar')), $html);

        // Unsupported keys are refused explicitly next to a legitimate ticked edit, never dropped silently.
        $html = $this->send($publicId, 'propose', $base + ['change' => ['status'], 'values' => ['status' => 'issued', 'profit_amount' => '5', 'attachment_ids_snapshot' => 'x']])
            ->assertStatus(422)->getContent();
        $this->assertStringContainsString(e(trans('visa_change.profit_derived', [], 'ar')), $html);
        $this->assertStringContainsString(e(trans('visa_change.unknown_field', [], 'ar')), $html);
        $this->assertStringContainsString('value="issued" selected', $html);
        $html = $this->send($publicId, 'propose', $base + ['change' => ['status'], 'values' => ['status' => 'issued', 'profit_amount' => ['bad'], 'attachment_ids_snapshot' => ['bad']]])
            ->assertStatus(422)->getContent();
        $this->assertStringContainsString(e(trans('visa_change.profit_derived', [], 'ar')), $html);
        $this->assertStringContainsString(e(trans('visa_change.unknown_field', [], 'ar')), $html);
        $this->assertSame($before, $this->rows());
        $closed = $base + ['change' => ['status'], 'values' => ['status' => 'issued', 'currency_code' => 'AED']];
        $html = $this->send($publicId, 'propose', $closed)->assertStatus(422)->getContent();
        $this->assertStringContainsString(e(trans('visa_change.not_changeable', [], 'ar')), $html);

        $stale = ['expected_version' => '2'] + $base + ['change' => ['status'], 'values' => ['status' => 'issued']];
        $html = $this->send($publicId, 'propose', $stale)->assertStatus(422)->getContent();
        $this->assertStringContainsString('name="expected_version" value="2"', $html);
        $this->assertStringContainsString(e(trans('visa_change_ui.reload', [], 'ar')), $html);
        $this->assertSame($before, $this->rows());

        $this->assertSame(0, $this->database->table('visa_review_fields')->count(), 'A closed field never creates a proposal.');
    }

    public function test_no_javascript_picker_redraws_the_whole_form_without_saving_and_only_for_ticked_fields(): void
    {
        $publicId = $this->created();
        [, $key] = $this->page($publicId);
        $change = ['supplier_id', 'status'];
        $values = ['supplier_id' => (string) $this->catalog['supplier'], 'custom_supplier_name' => '', 'status' => 'issued'];
        $before = $this->rows();
        $search = $this->send($publicId, 'propose', ['idempotency_key' => $key, 'intent' => 'search:supplier', 'q' => 'آخر', 'change' => $change, 'values' => $values])
            ->assertOk()->getContent();
        $this->assertStringContainsString('value="pick:supplier:'.$this->catalog['otherSupplier'].'"', $search);
        $this->assertStringContainsString('value="issued" selected', $search);
        $picked = $this->send($publicId, 'propose', ['idempotency_key' => $key, 'intent' => 'pick:supplier:'.$this->catalog['otherSupplier'], 'change' => $change, 'values' => $values])
            ->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="request-supplier_id" value="'.$this->catalog['otherSupplier'].'"\s+name="values\[supplier_id\]"/', $picked);
        $this->assertStringContainsString('value="issued" selected', $picked, 'Another editable value survives the picker redraw.');
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $picked);
        $this->send($publicId, 'propose', ['idempotency_key' => $key, 'intent' => 'search:country', 'change' => $change, 'values' => $values])->assertStatus(422);
        $this->send($publicId, 'propose', ['idempotency_key' => $key, 'intent' => 'drop table', 'change' => $change, 'values' => $values])->assertStatus(422);
        $this->assertSame($before, $this->rows(), 'Picker posts never save.');
    }

    public function test_correction_edits_only_flagged_fields_and_a_lost_response_replays_after_acceptance_and_lock(): void
    {
        $publicId = $this->created();
        [, $key] = $this->page($publicId);
        $this->send($publicId, 'propose', ['idempotency_key' => $key, 'change' => ['supplier_id', 'status'],
            'values' => ['supplier_id' => '', 'custom_supplier_name' => 'اسم مقترح', 'status' => 'issued']])->assertStatus(303);
        $this->decide($publicId, 'claim', 1);
        $this->decide($publicId, 'reject', 1, ['reason' => 'سبب <script>r</script>', 'fields' => ['supplier_id' => 'مورد <b>خطأ</b>']]);

        [$html, $key] = $this->page($publicId);
        $this->assertSame(2, preg_match_all('/name="values\[/', $html), 'Only the two forms of the flagged supplier are editable.');
        $this->assertStringContainsString('name="values[custom_supplier_name]"', $html);
        $this->assertStringContainsString('name="expected_proposal" value="1"', $html);
        $this->assertStringContainsString(e('سبب <script>r</script>'), $html);
        $this->assertStringNotContainsString('<script>r</script>', $html);
        $this->assertStringContainsString(e('مورد <b>خطأ</b>'), $html);
        $this->assertStringContainsString('اسم مقترح', $html, 'Unflagged values of the previous proposal are shown as kept.');

        $data = ['idempotency_key' => $key, 'expected_proposal' => '1', 'values' => ['supplier_id' => '', 'custom_supplier_name' => 'مورد مصحح']];
        $this->send($publicId, 'resubmit', $data)->assertStatus(303);
        $snapshot = json_decode((string) $this->database->table('visa_change_proposals')->where('proposal_number', 2)->value('proposed_snapshot'), true);
        $this->assertSame('issued', $snapshot['status'], 'The unflagged proposed status is kept.');
        $this->assertSame('مورد مصحح', $snapshot['custom_supplier_name']);
        $this->assertSame('عميل أصلي', $snapshot['customer_name'], 'The approved customer stays fixed.');
        app(FinanceRoutes::class)->add($this->headB['session'], $this->key(), ['event_type' => 'approved_change', 'email' => 'finance@example.test']);
        $this->decide($publicId, 'claim', 2);
        $this->decide($publicId, 'accept', 2);
        $this->assertSame(2, (int) $this->database->table('visa_requests')->value('current_version'));

        // The head decided before the employee retried the lost response: the same key and payload replay the original result.
        $before = $this->rows();
        $this->send($publicId, 'resubmit', $data)->assertStatus(303);
        $html = $this->httpRequest('/staff/visa/requests/'.$publicId.'/change?lang=ar')->assertOk()
            ->assertSee(trans('visa_change_ui.done.replayed', ['id' => $publicId], 'ar'))
            ->assertSee(trans('visa_change_ui.locked', [], 'ar'))
            ->assertSee(trans('visa_change_ui.finance_statuses.queued', [], 'ar'))
            ->assertSee(trans('visa_change_ui.approved_version', ['version' => 2], 'ar'))->getContent();
        $this->assertSame(0, preg_match_all('/name="values\[/', $html));
        $this->assertSame($before, $this->rows(), 'The replay writes nothing.');

        // A new key against the locked version is refused by the service; a picker post needs an open form.
        $this->send($publicId, 'propose', ['idempotency_key' => str_repeat('e', 32), 'expected_version' => '2', 'change' => ['status'], 'values' => ['status' => 'cancelled']])
            ->assertStatus(422)->assertSee(e(trans('visa_change.not_editable', [], 'ar')), false);
        $this->send($publicId, 'propose', ['intent' => 'search:country', 'change' => ['country_id']])->assertStatus(409);
        $this->assertSame($before, $this->rows());
    }

    public function test_head_returned_customer_field_is_editable_but_other_entry_fields_stay_read_only(): void
    {
        $publicId = $this->created();
        [, $key] = $this->page($publicId);
        $this->send($publicId, 'propose', ['idempotency_key' => $key, 'change' => ['status'], 'values' => ['status' => 'issued']])->assertStatus(303);
        $this->decide($publicId, 'claim', 1);
        $this->decide($publicId, 'reject', 1, ['reason' => 'الاسم غير صحيح', 'fields' => ['customer_name' => 'طابق الجواز']]);

        [$html, $key] = $this->page($publicId);
        $this->assertStringContainsString('name="values[customer_name]"', $html);
        $this->assertStringNotContainsString('name="values[phone]"', $html);
        $this->assertStringContainsString(e('طابق الجواز'), $html);
        $this->send($publicId, 'resubmit', ['idempotency_key' => $key, 'expected_proposal' => '1',
            'values' => ['customer_name' => 'عميل مصحح', 'phone' => '+963 11 111']])->assertStatus(422);
        $this->send($publicId, 'resubmit', ['idempotency_key' => $key, 'expected_proposal' => '1',
            'values' => ['customer_name' => 'عميل مصحح']])->assertStatus(303);
        $snapshot = json_decode((string) $this->database->table('visa_change_proposals')->where('proposal_number', 2)->value('proposed_snapshot'), true);
        $this->assertSame(['عميل مصحح', '+963 11 000', 'issued'], [$snapshot['customer_name'], $snapshot['phone'], $snapshot['status']]);
    }

    public function test_uncertain_503_keeps_key_and_values_retry_replays_and_other_scopes_are_refused(): void
    {
        // S14: a new request takes its first update straight after creation, even with files still pending; nothing is locked.
        $pending = $this->created(false);
        [$html] = $this->page($pending);
        $this->assertStringContainsString('name="change[]" value="status"', $html, 'The update form is open on a new request.');
        $this->send($pending, 'propose', ['idempotency_key' => $this->key(), 'change' => ['status'], 'values' => ['status' => 'issued']])->assertStatus(303);
        $this->assertNull($this->database->table('visa_request_versions')->where('visa_request_id', $this->database->table('visa_requests')
            ->where('public_id', $pending)->value('id'))->value('locked_at'));

        $publicId = $this->created();
        [, $key] = $this->page($publicId);
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`')) {
                $armed = false;
                $this->database->afterCommit(fn () => throw new RuntimeException('Injected acknowledgement failure.'));
            }
        });
        // After the initial approval the proposal itself writes no finance or scan state.
        $data = ['idempotency_key' => $key, 'change' => ['supplier_id'],
            'values' => ['supplier_id' => '', 'custom_supplier_name' => 'اسم غير مؤكد'], 'employee_note' => 'ملاحظة خاصة'];
        $html = $this->send($publicId, 'propose', $data)->assertStatus(503)->getContent();
        $this->assertStringContainsString(e(trans('visa_change_ui.uncertain', [], 'ar')), $html);
        $this->assertStringContainsString('name="idempotency_key" value="'.$key.'"', $html);
        $this->assertStringContainsString('value="اسم غير مؤكد"', $html);
        $this->assertStringContainsString('ملاحظة خاصة', $html);
        $this->assertStringNotContainsString('Injected', $html);
        $this->send($publicId, 'propose', $data)->assertStatus(303);
        $this->httpRequest('/staff/visa/requests/'.$publicId.'/change?lang=ar')->assertSee(trans('visa_change_ui.done.replayed', ['id' => $publicId], 'ar'));
        $this->assertSame(2, $this->database->table('visa_change_proposals')->count(), 'one for the new request above, one replayed here');
        $this->assertSessionsFreeOf('اسم غير مؤكد', 'ملاحظة خاصة');

        // The employee role cannot open head screens; another creator's request is invisible and unchanged.
        $this->httpRequest('/staff/visa/changes?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/visa/changes/'.$publicId.'?lang=ar')->assertForbidden();
        $this->database->table('visa_requests')->where('public_id', $publicId)->update(['creator_user_id' => $this->head['id']]);
        $this->httpRequest('/staff/visa/requests/'.$publicId.'/change?lang=ar')->assertNotFound();
        $before = $this->rows();
        $this->send($publicId, 'propose', ['idempotency_key' => str_repeat('f', 32)] + $data)->assertNotFound();
        $this->assertSame($before, $this->rows());
    }

    public function test_an_own_request_of_another_department_is_not_readable_or_changeable(): void
    {
        $publicId = $this->created();
        $department = app(Departments::class)->createForOwner($this->session, [
            'code' => 'CHANGE_OTHER', 'name_ar' => 'قسم آخر', 'name_en' => 'Other department', 'display_order' => 10,
        ]);
        // The creator still matches: only the department predicate can keep this request private.
        $this->database->table('visa_requests')->where('public_id', $publicId)->update(['department_id' => $department]);
        $before = $this->rows();
        $this->httpRequest('/staff/visa/requests/'.$publicId.'/change?lang=en')->assertNotFound();
        $this->send($publicId, 'propose', ['idempotency_key' => $this->key(), 'change' => ['status'], 'values' => ['status' => 'issued']])->assertNotFound();
        $this->assertSame($before, $this->rows());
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
