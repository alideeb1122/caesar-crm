<?php

namespace Tests\Feature;

use App\Finance\FinanceRoutes;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Visa\VisaChangeRequests;
use App\Visa\VisaEntryCorrection;
use App\Visa\VisaPendingUploads;
use App\Visa\VisaRequestCreation;
use Closure;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\Support\LegacyVisaInitialApproval;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\VisaRequestInputTest;

/**
 * V-UX3b over real MariaDB and HTTP: role workspaces, request search and filters for the VISA employee, the VISA head and the
 * Owner. Requests, returns, resubmissions, decisions come from the real services and a historical initial approval from the legacy fixture; ready() stands in
 * for the scanner, one direct row stands for another department, and one supersession pair for a later correction notice.
 */
#[RequiresPhpExtension('intl')]
#[RequiresPhpExtension('fileinfo')]
class VisaWorkspaceHttpTest extends StaffSetupTestCase
{
    use LegacyVisaInitialApproval;

    private const TABLES = [
        'user_notifications', 'notification_events', 'finance_manual_retries', 'finance_delivery_attempts', 'finance_recipients',
        'finance_notification_attachments', 'finance_notifications', 'finance_routes', 'visa_active_review_guards', 'visa_review_fields',
        'visa_entry_correction_rounds', 'visa_change_proposals', 'visa_change_requests', 'visa_state_transitions', 'command_attempts',
        'visa_request_versions', 'visa_attachments', 'visa_travelers', 'visa_requests', 'visa_services', 'visa_types', 'visa_suppliers', 'visa_countries',
    ];

    private const FINANCE = ['finance_notifications', 'finance_recipients', 'finance_delivery_attempts', 'finance_manual_retries', 'notification_events'];

    private string $files;

    private array $catalog = [];

    private array $employee;

    private array $other;

    private ?int $otherDepartment = null;

    private ?string $signedIn = null;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-visa-workspace-http-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.visa_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(VisaPendingUploads::DISK);
        $this->activeStaff('department_head');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->employee = $this->member('employee', 'employee@example.test', $this->staff['department'], 'موظف أول');
        $this->other = $this->member('employee', 'other@example.test', $this->staff['department'], 'موظف ثان');
        $times = ['created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')];
        $this->catalog['country'] = (int) $this->database->table('visa_countries')->insertGetId(['name_ar' => 'الأردن', 'name_en' => 'Jordan',
            'normalized_name' => 'الأردن', 'status' => 'active', 'display_order' => 1] + $times);
        $this->catalog['type'] = (int) $this->database->table('visa_types')->insertGetId(['country_id' => $this->catalog['country'], 'name_ar' => 'سياحية',
            'name_en' => 'Tourist', 'normalized_name' => 'سياحية', 'status' => 'active', 'display_order' => 1] + $times);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('finance_notifications')->update(['previous_notification_id' => null, 'superseded_by_id' => null, 'status' => 'queued',
                'next_attempt_at' => null, 'delivered_at' => null]);
            foreach (self::TABLES as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->table('visa_request_sequences')->where('id', 1)->update(['next_value' => 1]);
            if ($this->otherDepartment !== null) {
                $this->database->table('departments')->where('id', $this->otherDepartment)->delete();
            }
        }
        Storage::forgetDisk(VisaPendingUploads::DISK);
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    private function member(string $role, string $email, int $department, string $name = 'عضو'): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => $name, 'display_name_en' => 'Member', 'recovery_email' => $email,
            'department_id' => $department, 'role' => $role, 'preferred_locale' => 'ar',
        ]);
        $id = (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id');
        $session = $this->store();
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], $handoff['temporary_password']);
        app(StaffFirstLogin::class)->changePassword($session, $handoff['temporary_password'], self::PASSWORD);
        $this->database->table('users')->where('id', $id)->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($session);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($session, $handoff['account_code'], self::PASSWORD, $this->device()));

        return ['id' => $id, 'session' => $session, 'account_code' => $handoff['account_code']];
    }

    private function signIn(string $accountCode): void
    {
        $this->enableHttp();
        if ($this->signedIn !== null) {
            $this->httpRequest($this->signedIn === 'owner' ? '/owner/logout' : '/staff/logout', []);
        }
        $this->signedIn = 'staff';
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $accountCode, 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function key(): string
    {
        return 'workspace-http-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    /** One request through the real create service by $creator; ready() marks its files scanned. */
    private function request(array $creator, bool $ready = true, array $input = []): string
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, VisaPendingUploadsTest::bytes('png'));
        $publicId = app(VisaRequestCreation::class)->create($creator['session'], $this->key(), VisaRequestInputTest::valid($input + [
            'country_id' => (string) $this->catalog['country'], 'visa_type_id' => (string) $this->catalog['type'], 'custom_supplier_name' => 'مورد خارجي',
            'passports' => ['N1234567'],
        ]), [new UploadedFile($path, 'passport.png', null, UPLOAD_ERR_OK, true)])['public_id'];
        if ($ready) {
            $id = (int) $this->database->table('visa_requests')->where('public_id', $publicId)->value('id');
            $this->database->table('visa_requests')->where('id', $id)->update(['preparation_status' => 'ready']);
            $this->database->table('visa_attachments')->where('visa_request_id', $id)
                ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        }

        return $publicId;
    }

    private function returned(string $publicId, string $reason = 'سبب الإعادة'): void
    {
        app(VisaEntryCorrection::class)->returnForCorrection($this->staffSession, $publicId, $this->key(),
            ['expected_version' => 1, 'reason' => $reason, 'fields' => ['customer_name' => null]]);
    }

    private function resubmitted(array $creator, string $publicId): void
    {
        app(VisaEntryCorrection::class)->resubmit($creator['session'], $publicId, $this->key(),
            ['expected_round' => 1, 'expected_version' => 1, 'values' => ['customer_name' => 'اسم مصحح']]);
    }

    /** A request of another (direct-row) department, the same stand-in FinanceDeliveryHttpTest uses. */
    private function otherDepartmentRequest(): string
    {
        $times = ['created_at' => '2026-09-29 08:00:00', 'updated_at' => '2026-09-29 08:00:00'];
        $this->otherDepartment = (int) $this->database->table('departments')->insertGetId(['code' => 'TRAVEL', 'name_ar' => 'قسم السفر', 'name_en' => 'Travel',
            'status' => 'active', 'display_order' => 2] + $times);
        $id = $this->database->table('visa_requests')->insertGetId([
            'public_id' => 'VIS-000900', 'creator_user_id' => $this->employee['id'], 'department_id' => $this->otherDepartment, 'request_mode' => 'visa',
            'country_id' => $this->catalog['country'], 'visa_type_id' => $this->catalog['type'], 'country_name_ar_snapshot' => 'الأردن', 'visa_type_name_ar_snapshot' => 'سياحية',
            'requires_transport_route_snapshot' => 0, 'payment_status' => 'cash_customer', 'cash_location' => null, 'customer_type' => 'regular_customer',
            'customer_name' => 'عميل قسم آخر', 'submission_date' => '2026-09-29', 'status' => 'submitted', 'preparation_status' => 'preparing', 'currency_code' => 'USD',
            'sale_amount' => '1.000', 'cost_amount' => '0.000', 'initial_notes' => 'ملاحظة', 'current_version' => 1,
        ] + $times);
        $this->database->table('visa_request_versions')->insert(['visa_request_id' => $id, 'version_number' => 1, 'approved_snapshot' => '{"request_mode":"visa"}',
            'traveler_passports_snapshot' => '["N1234567"]', 'attachment_ids_snapshot' => '[]', 'source_kind' => 'create', 'source_id' => null,
            'approved_by_user_id' => $this->employee['id'], 'approved_at' => '2026-09-29 08:00:00', 'locked_at' => null]);

        return 'VIS-000900';
    }

    private function finance(): array
    {
        $rows = [];
        foreach (self::FINANCE as $table) {
            $rows[$table] = $this->database->table($table)->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    private function results(int $total): string
    {
        return e(trans('visa_workspace.results', ['total' => $total], 'ar'));
    }

    public function test_employee_workspace_and_list_show_only_own_current_stages_with_correction_links(): void
    {
        $returned = $this->request($this->employee);
        $this->returned($returned, 'أعد <b>الاسم</b>');
        $waiting = $this->request($this->employee);
        $this->returned($waiting);
        $this->resubmitted($this->employee, $waiting);
        $new = $this->request($this->employee, false);
        $foreign = $this->request($this->other);
        $this->returned($foreign);
        // A decided round is closed history: no guard remains, so it never counts as waiting.
        $closed = $this->request($this->employee);
        $this->returned($closed);
        $this->resubmitted($this->employee, $closed);
        app(VisaEntryCorrection::class)->claim($this->staffSession, $closed, $this->key(), ['expected_round' => 1, 'expected_version' => 1]);
        app(VisaEntryCorrection::class)->accept($this->staffSession, $closed, $this->key(), ['expected_round' => 1, 'expected_version' => 1]);

        $this->signIn($this->employee['account_code']);
        $this->httpRequest('/staff/notifications/summary')->assertOk()->assertJsonPath('visa_returned', 1)->assertJsonPath('finance_attention', null);
        $home = $this->httpRequest('/staff?lang=ar')->assertOk();
        $this->assertStringContainsString('no-store', (string) $home->headers->get('Cache-Control'));
        $html = $home->getContent();
        foreach (['awaiting_employee' => 1, 'awaiting_head' => 1, 'new' => 2, 'approved' => 0, 'change_request' => 0] as $stage => $count) {
            $this->assertStringContainsString('data-stage-count="'.$stage.'">'.$count.'<', $html, $stage);
        }
        $this->assertStringContainsString('/staff/visa/requests/'.$returned.'/correction?lang=ar', $html);
        $this->assertStringContainsString(e('أعد <b>الاسم</b>'), $html);
        $this->assertStringNotContainsString('أعد <b>الاسم</b>', $html);
        $this->assertStringContainsString($waiting, $html);
        $this->assertStringNotContainsString('/staff/visa/requests/'.$waiting.'/correction', $html, 'Waiting for the head is not a correction.');
        $this->assertStringNotContainsString($foreign, $html);
        $this->assertStringContainsString('class="workspace-request-search" method="get" action="'.route('staff.visa-requests.index').'"', $html);

        $list = $this->httpRequest('/staff/visa/requests?lang=ar&stage=awaiting_employee')->assertOk()->getContent();
        $this->assertStringContainsString($this->results(1), $list);
        $this->assertStringContainsString('/staff/visa/requests/'.$returned.'/correction?lang=ar', $list);
        foreach ([$waiting, $new, $foreign, $closed] as $absent) {
            $this->assertStringNotContainsString($absent, $list);
        }
        $all = $this->httpRequest('/staff/visa/requests?lang=ar&stage=new')->getContent();
        $this->assertStringContainsString($this->results(2), $all);
        $this->assertStringContainsString($new, $all);
        $this->assertStringContainsString($closed, $all);
        $this->assertStringContainsString($this->results(0), $this->httpRequest('/staff/visa/requests?lang=ar&q='.$foreign)->getContent());
        $this->httpRequest('/staff/visa/reviews?lang=ar&view=all')->assertForbidden();
    }

    /** The creator's update accepted by the head through the real change service; returns the approved_change notice ID. */
    private function approvedChange(string $publicId, string $status, int $version = 1): int
    {
        $changes = app(VisaChangeRequests::class);
        $changes->propose($this->employee['session'], $publicId, $this->key(), ['expected_version' => $version, 'values' => ['status' => $status]]);
        $changes->claim($this->staffSession, $publicId, $this->key(), ['expected_proposal' => 1, 'expected_version' => $version]);
        $changes->accept($this->staffSession, $publicId, $this->key(), ['expected_proposal' => 1, 'expected_version' => $version]);

        return (int) $this->database->table('finance_notifications')->where('visa_request_id', $this->database->table('visa_requests')
            ->where('public_id', $publicId)->value('id'))->where('event_type', 'approved_change')->value('id');
    }

    public function test_head_notice_summary_counts_each_request_once_by_its_latest_delivery_state_not_its_business_status(): void
    {
        app(FinanceRoutes::class)->add($this->staffSession, $this->key(), ['event_type' => 'request', 'email' => 'finance@example.test']);
        app(FinanceRoutes::class)->add($this->staffSession, $this->key(), ['event_type' => 'approved_change', 'email' => 'finance@example.test']);
        // Read-side fixture: each outcome is written as the schema requires it (000036: delivered iff delivered_at, retry_wait with a
        // due time, delivered without one), at or after the notice's created_at. No SMTP or worker runs; payloads, recipients and
        // files are left as frozen, since the summary reads only the notice status.
        $deliver = fn (int $id, string $status) => $this->database->table('finance_notifications')->where('id', $id)->update(match ($status) {
            'delivered' => ['status' => 'delivered', 'delivered_at' => DB::raw('UTC_TIMESTAMP(6)'), 'next_attempt_at' => null],
            'retry_wait' => ['status' => 'retry_wait', 'delivered_at' => null, 'next_attempt_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 2 MINUTE')],
            'failed_attention' => ['status' => 'failed_attention', 'delivered_at' => null, 'next_attempt_at' => null],
        });
        $first = fn (string $publicId) => (int) $this->database->table('finance_notifications')
            ->where('visa_request_id', $this->database->table('visa_requests')->where('public_id', $publicId)->value('id'))->orderBy('id')->value('id');

        // Different business statuses, the same latest delivery state.
        $issued = $this->request($this->employee);
        $deliver($this->approvedChange($issued, 'issued'), 'delivered');
        $cancelled = $this->request($this->employee);
        $deliver($this->approvedChange($cancelled, 'cancelled'), 'delivered');
        // The same business status (submitted, historical initial approvals), different latest delivery states.
        $failed = $this->request($this->employee);
        $this->legacyInitialApproval($this->staffSession, $failed, $this->key());
        $deliver($first($failed), 'failed_attention');
        $queued = $this->request($this->employee);
        $this->legacyInitialApproval($this->staffSession, $queued, $this->key());
        // A delivered earlier notice followed by a retrying later one: the request counts once, under its latest state only.
        $history = $this->request($this->employee);
        $this->legacyInitialApproval($this->staffSession, $history, $this->key());
        $deliver($first($history), 'delivered');
        $deliver($this->approvedChange($history, 'issued'), 'retry_wait');
        $this->assertSame(['issued', 'cancelled', 'submitted', 'submitted', 'issued'], array_map(fn (string $publicId): string => (string) $this->database
            ->table('visa_requests')->where('public_id', $publicId)->value('status'), [$issued, $cancelled, $failed, $queued, $history]));
        $this->assertSame(6, $this->database->table('finance_notifications')->count());
        $this->request($this->employee);
        $this->otherDepartmentRequest();

        $this->signIn($this->staff['account_code']);
        $before = $this->finance();
        $home = $this->httpRequest('/staff?lang=ar')->assertOk()->getContent();
        foreach (['delivered' => 2, 'pending' => 2, 'attention' => 1, 'superseded' => 0] as $group => $count) {
            $this->assertStringContainsString('data-notice-count="'.$group.'">'.$count.'<', $home, $group);
        }
        $this->assertStringContainsString('data-stage-count="approved">5<', $home);
        $this->assertSame($before, $this->finance(), 'Reading the summary never writes finance rows.');
    }

    public function test_head_workspace_views_stages_notices_and_department_scope_without_finance_writes(): void
    {
        $waiting = $this->request($this->employee);
        $this->returned($waiting);
        $this->resubmitted($this->employee, $waiting);
        $pending = $this->request($this->employee, false);
        $ready = $this->request($this->employee);
        $approved = $this->request($this->other);
        app(FinanceRoutes::class)->add($this->staffSession, $this->key(), ['event_type' => 'request', 'email' => 'finance@example.test']);
        $this->legacyInitialApproval($this->staffSession, $approved, $this->key(), 1);
        // Supersession by a later correction notice: replaced, never confirmed sent, so it must not count as delivered.
        $notice = (array) $this->database->table('finance_notifications')->first();
        $replacement = $notice;
        unset($replacement['id']);
        $replacementId = (int) $this->database->table('finance_notifications')->insertGetId(array_replace($replacement, [
            'event_type' => 'administrative_correction', 'event_key' => 'ux3b-correction-'.bin2hex(random_bytes(8)), 'status' => 'queued',
            'next_attempt_at' => null, 'delivered_at' => null, 'previous_notification_id' => $notice['id'], 'superseded_by_id' => null,
        ]));
        $this->database->table('finance_notifications')->where('id', $notice['id'])
            ->update(['status' => 'superseded_by_correction', 'superseded_by_id' => $replacementId, 'next_attempt_at' => null, 'delivered_at' => null]);
        $foreign = $this->otherDepartmentRequest();

        $this->signIn($this->staff['account_code']);
        $before = $this->finance();
        $home = $this->httpRequest('/staff?lang=ar')->assertOk()->getContent();
        foreach (['new' => 2, 'awaiting_head' => 1, 'awaiting_employee' => 0, 'approved' => 1] as $stage => $count) {
            $this->assertStringContainsString('data-stage-count="'.$stage.'">'.$count.'<', $home, $stage);
        }
        $this->assertStringContainsString(e(trans('visa_workspace.new_ready', ['count' => 1], 'ar')), $home);
        // S14 counts each approved request's latest notice: here the queued correction that replaced the request notice.
        // The superseded notice is history, never counted as delivered.
        foreach (['superseded' => 0, 'delivered' => 0, 'pending' => 1, 'attention' => 0] as $group => $count) {
            $this->assertStringContainsString('data-notice-count="'.$group.'">'.$count.'<', $home, $group);
        }
        $this->assertStringContainsString('/staff/visa/reviews/'.$waiting.'?lang=ar', $home);
        $this->assertStringContainsString(e(trans('visa_workspace.decide', [], 'ar')), $home);
        $this->assertStringNotContainsString(e(trans('visa_review_ui.stages.none', [], 'ar')), $home);
        $this->assertStringContainsString('name="view" value="all"', $home, 'The toolbar search submits the all-requests view.');

        // Default view keeps the queue contract: pending files stay out; the approved row is labelled, its status unchanged.
        $queue = $this->httpRequest('/staff/visa/reviews?lang=ar')->assertOk()->getContent();
        foreach ([$waiting, $ready, $approved] as $listed) {
            $this->assertStringContainsString('/staff/visa/reviews/'.$listed.'?lang=ar', $queue);
        }
        $this->assertStringNotContainsString($pending, $queue);
        $this->assertStringContainsString(e(trans('visa_workspace.stages.approved', [], 'ar')), $queue);
        $this->assertSame('submitted', $this->database->table('visa_requests')->where('public_id', $approved)->value('status'));

        $all = $this->httpRequest('/staff/visa/reviews?lang=ar&view=all')->assertOk()->getContent();
        $this->assertStringContainsString($this->results(4), $all);
        $this->assertStringContainsString('/staff/visa/reviews/'.$pending.'?lang=ar', $all);
        $this->assertStringContainsString(e(trans('visa_workspace.files_pending', [], 'ar')), $all);
        $this->assertStringNotContainsString($foreign, $all);
        $only = $this->httpRequest('/staff/visa/reviews?lang=ar&view=all&stage=approved')->getContent();
        $this->assertStringContainsString($this->results(1), $only);
        $this->assertStringContainsString($approved, $only);
        $this->assertStringContainsString($this->results(0), $this->httpRequest('/staff/visa/reviews?lang=ar&view=all&q='.$foreign)->getContent());
        // Creator choices come only from this department's requests.
        $this->assertStringContainsString('موظف ثان', $all);
        $this->assertStringContainsString($this->results(1), $this->httpRequest('/staff/visa/reviews?lang=ar&view=all&employee='.$this->other['id'])->getContent());
        $this->assertSame($before, $this->finance(), 'Reading workspaces never writes finance rows.');
        $this->httpRequest('/staff/visa/requests?lang=ar')->assertForbidden();
    }

    public function test_search_is_literal_scoped_and_normalizes_only_passport_shaped_terms(): void
    {
        $percent = $this->request($this->employee, false, ['customer_name' => 'شركة 100%_A', 'passports' => ['K7654321']]);
        $two = $this->request($this->employee, false, ['passports' => ['N1234567', 'N1234568']]);
        $nine = $this->request($this->employee, false, ['passports' => ['N9999999']]);
        $this->signIn($this->staff['account_code']);
        $search = fn (string $q): string => $this->httpRequest('/staff/visa/reviews?lang=ar&view=all&q='.rawurlencode($q))->assertOk()->getContent();
        foreach (['100%' => 1, '%' => 1, '_' => 1, 'N%' => 0, 'N_' => 0, '%_A' => 1, 'Jordan' => 3, 'الأردن' => 3, 'سياحية' => 3, $nine => 1] as $q => $total) {
            $this->assertStringContainsString($this->results($total), $search((string) $q), (string) $q);
        }
        $this->assertStringContainsString($percent, $search('%'));
        // Case and spacing variants of a passport number; two matching travelers still give one row.
        $html = $search('n12 3456');
        $this->assertStringContainsString($this->results(1), $html);
        $this->assertSame(1, substr_count($html, '/staff/visa/reviews/'.$two.'?lang=ar'));
        $this->assertStringContainsString($this->results(1), $search('n99 99999'));
        $this->assertStringContainsString($this->results(0), $search('N-123'));
        // Another employee of the same department searches only their own requests.
        $this->signIn($this->other['account_code']);
        $this->assertStringContainsString($this->results(0), $this->httpRequest('/staff/visa/requests?lang=ar&q=K7654321')->getContent());
    }

    public function test_filters_are_validated_paginated_and_kept_in_links(): void
    {
        $this->request($this->employee, false, ['submission_date' => '2026-10-01']);
        for ($i = 0; $i < 10; $i++) {
            $this->request($this->employee, false);
        }
        $this->signIn($this->employee['account_code']);
        $page = $this->httpRequest('/staff/visa/requests?lang=ar&per_page=10&q=Jordan')->assertOk()->getContent();
        $this->assertStringContainsString(e(trans('visa_request_ui.page_of', ['current' => 1, 'last' => 2, 'total' => 11], 'ar')), $page);
        $this->assertMatchesRegularExpression('~href="[^"]*/staff/visa/requests\?lang=ar&amp;q=Jordan&amp;per_page=10&amp;page=2" rel="next"~', $page);
        $this->assertMatchesRegularExpression('~href="[^"]*/staff/visa/requests\?lang=en&amp;q=Jordan&amp;per_page=10"~', $page);
        $second = $this->httpRequest('/staff/visa/requests?lang=ar&per_page=10&q=Jordan&page=2')->getContent();
        $this->assertStringContainsString(e(trans('visa_request_ui.page_of', ['current' => 2, 'last' => 2, 'total' => 11], 'ar')), $second);
        $this->assertMatchesRegularExpression('~href="[^"]*/staff/visa/requests\?lang=en&amp;q=Jordan&amp;per_page=10&amp;page=2"~', $second);

        $invalid = fn (string $field): string => e(trans('visa_workspace.invalid', ['fields' => trans('visa_workspace.filter.'.$field, [], 'ar')], 'ar'));
        foreach (['per_page=25garbage' => 'per_page', 'page=2abc' => 'page', 'country=99999999999999999999' => 'country', 'status=approved' => 'status',
            'stage=closed' => 'stage', 'from=2026-02-30' => 'from', 'from=2026-10-18&to=2026-10-01' => 'to', 'q[]=x' => 'q'] as $query => $field) {
            $html = $this->httpRequest('/staff/visa/requests?lang=ar&'.$query)->assertOk()->getContent();
            $this->assertStringContainsString($invalid($field), $html, $query);
        }
        // An invalid page size never limits silently: all 11 rows on the default 25-row page.
        $this->assertStringContainsString($this->results(11), $this->httpRequest('/staff/visa/requests?lang=ar&per_page=25garbage')->getContent());
        // Dates are inclusive submission dates; a reversed range drops only the end date.
        foreach (['from=2026-10-02' => 10, 'to=2026-10-01' => 1, 'from=2026-10-01&to=2026-10-01' => 1, 'from=2026-10-18&to=2026-10-01' => 10] as $query => $total) {
            $this->assertStringContainsString($this->results($total), $this->httpRequest('/staff/visa/requests?lang=ar&'.$query)->getContent(), $query);
        }
    }

    /** S14-B payment filter on real rows: exact cash detail, unrecorded history and account, each within the reader's own scope, without writes. */
    public function test_payment_filter_matches_exact_cash_detail_and_unrecorded_history_within_each_reader_scope(): void
    {
        foreach ([[], ['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'fib'], ['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'hawala'],
            ['cash_location' => 'uae', 'cash_method' => 'bank'], ['payment_status' => 'on_account', 'cash_location' => '', 'cash_method' => '']] as $input) {
            $this->request($this->employee, false, $input);
        }
        $legacy = $this->request($this->employee, false);
        $this->database->table('visa_requests')->where('public_id', $legacy)->update(['cash_method' => null, 'cash_channel' => null]);
        $this->request($this->other, false, ['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'fib']);
        $this->otherDepartmentRequest();
        $rows = fn (): array => [$this->database->table('visa_requests')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            $this->database->table('command_attempts')->count(), $this->database->table('audit_events')->count(), $this->finance()];
        // Sign-in and sign-out write their own audit rows; each reader's filter reads are measured only after that reader is signed in.
        $totals = function (string $path, array $expected, ?Closure $more = null) use ($rows): void {
            $before = $rows();
            foreach ($expected as $payment => $total) {
                $this->assertStringContainsString($this->results($total), $this->httpRequest($path.'&payment='.$payment)->assertOk()->getContent(), $path.' '.$payment);
            }
            $more?->__invoke();
            $this->assertSame($before, $rows(), $path);
        };

        $this->signInHttp();
        $this->signedIn = 'owner';
        $totals('/owner/workspace/visa?lang=ar', ['erbil.transfer.fib' => 2, 'cash.unrecorded' => 2, 'cash_customer' => 7, 'on_account' => 1]);
        $this->signIn($this->staff['account_code']);
        $totals('/staff/visa/reviews?lang=ar&view=all', ['erbil.transfer.fib' => 2, 'cash.unrecorded' => 1, 'syria.cash' => 1]);
        $this->signIn($this->employee['account_code']);
        $totals('/staff/visa/requests?lang=ar', ['syria.cash' => 1, 'erbil.transfer.fib' => 1, 'erbil.transfer.hawala' => 1, 'uae.bank' => 1, 'uae.cash' => 0,
            'on_account' => 1, 'cash_customer' => 5, 'cash.unrecorded' => 1], function () use ($legacy): void {
                $this->assertStringContainsString($legacy, $this->httpRequest('/staff/visa/requests?lang=ar&payment=cash.unrecorded')->getContent());
                $this->assertStringContainsString(e(trans('visa_workspace.invalid', ['fields' => trans('visa_workspace.filter.payment', [], 'ar')], 'ar')),
                    $this->httpRequest('/staff/visa/requests?lang=ar&payment=erbil.transfer')->getContent());
            });
    }

    public function test_owner_reads_every_department_read_only_and_marks_unknown_choices(): void
    {
        $own = $this->request($this->employee);
        $this->returned($own);
        $foreign = $this->otherDepartmentRequest();
        $this->signInHttp();
        $this->signedIn = 'owner';
        $response = $this->httpRequest('/owner/workspace/visa?lang=ar')->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $html = $response->getContent();
        $this->assertStringContainsString($this->results(2), $html);
        foreach ([$own, $foreign] as $listed) {
            $this->assertStringContainsString($listed, $html);
        }
        foreach (['/staff/visa/reviews/', '/staff/visa/requests/', 'idempotency_key', 'finance@example.test'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        foreach ($this->database->table('visa_attachments')->pluck('storage_key') as $storageKey) {
            $this->assertStringNotContainsString($storageKey, $html);
        }
        $this->assertSame(1, substr_count($html, 'method="post"'), 'Only the logout form posts.');
        $this->assertStringContainsString($this->results(1), $this->httpRequest('/owner/workspace/visa?lang=ar&q='.$foreign)->getContent());
        // A selected creator outside the scope is shown as such, never as All, and filters to nothing.
        $unknown = $this->httpRequest('/owner/workspace/visa?lang=ar&employee=999999999')->getContent();
        $this->assertStringContainsString($this->results(0), $unknown);
        $this->assertMatchesRegularExpression('~<option value="999999999"\s+selected[^>]*>'.preg_quote(e(trans('visa_workspace.unavailable_choice', [], 'ar')), '~').'</option>~u', $unknown);
        $this->assertStringContainsString(e(trans('visa_workspace.invalid', ['fields' => trans('visa_workspace.filter.stage', [], 'ar')], 'ar')),
            $this->httpRequest('/owner/workspace/visa?lang=ar&stage=bogus')->getContent());
    }

    public function test_hr_and_inactive_department_keep_the_safe_home_without_request_search(): void
    {
        $this->request($this->employee);
        $hrDepartment = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد البشرية', 'name_en' => 'HR', 'display_order' => 3]);
        $hr = $this->member('hr', 'hr@example.test', $hrDepartment);
        app(Departments::class)->activateForOwner($this->session, $hrDepartment, ['reason' => 'تفعيل الموارد البشرية']);
        $this->signIn($hr['account_code']);
        $home = $this->httpRequest('/staff?lang=ar')->assertOk()->getContent();
        $this->assertStringNotContainsString('workspace-request-search', $home);
        $this->assertStringNotContainsString('data-stage-count', $home);
        $this->httpRequest('/staff/visa/requests?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/visa/reviews?lang=ar')->assertForbidden();

        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        // StaffScope permits a prepared head into the waiting workspace, never an employee of an inactive department.
        $this->signIn($this->staff['account_code']);
        $home = $this->httpRequest('/staff?lang=ar')->assertOk()->getContent();
        $this->assertStringContainsString(e(trans('staff.waiting_help', [], 'ar')), $home);
        $this->assertStringNotContainsString('workspace-request-search', $home);
        $this->assertStringNotContainsString('data-stage-count', $home);
        $this->assertStringContainsString(route('staff.sessions', ['lang' => 'ar']), $home);
        $this->httpRequest('/staff/visa/requests?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/visa/reviews?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/logout', []);
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->employee['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('login', ['lang' => 'ar']))
            ->assertSessionHasErrors(['credentials' => trans('credentials.rejected', [], 'ar')]);
        $this->httpRequest('/staff?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
    }
}
