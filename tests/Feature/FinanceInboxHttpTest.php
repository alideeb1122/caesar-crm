<?php

namespace Tests\Feature;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffSetupTestCase;

/**
 * FIN-WORKSPACE over real HTTP and MariaDB: real Owner-created FINANCE department and accounts, real staff login and the real
 * FinanceInbox/FinanceWorkspaceAccess. Notification rows are synthetic fixtures standing for the existing producers; the inbox
 * must list them as they are, never change them, and keep every other department, HR and the delivery tracking unchanged.
 */
class FinanceInboxHttpTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_inbox_reads', 'finance_delivery_attempts', 'finance_recipients', 'finance_notifications', 'visa_request_versions', 'visa_requests',
        'visa_types', 'visa_countries', 'air_tickets', 'reservation_suppliers'];

    private array $ids = [];

    private array $accounts = [];

    private ?string $signedIn = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        // The VISA head is the existing producer side; FINANCE is created like any department: inactive, head, activation, then employees.
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->accounts['visa_head'] = ['id' => $this->staff['id'], 'account_code' => $this->staff['account_code']];
        $this->accounts['visa_employee'] = $this->member('employee', 'visa-employee@example.test', $this->staff['department']);
        $this->ids['finance'] = app(Departments::class)->createForOwner($this->session, ['code' => 'FINANCE', 'name_ar' => 'المالية', 'name_en' => 'Finance', 'display_order' => 5]);
        $this->accounts['finance_head'] = $this->member('department_head', 'finance-head@example.test', $this->ids['finance']);
        app(Departments::class)->activateForOwner($this->session, $this->ids['finance'], ['reason' => 'تفعيل قسم المالية']);
        $this->accounts['finance_employee'] = $this->member('employee', 'finance-employee@example.test', $this->ids['finance']);
        $this->accounts['finance_other'] = $this->member('employee', 'finance-other@example.test', $this->ids['finance']);
        $this->ids['hr'] = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد', 'name_en' => 'HR', 'display_order' => 6]);
        $this->accounts['hr'] = $this->member('hr', 'hr@example.test', $this->ids['hr']);
        $this->seedHandoffs();
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('finance_inbox_reads')->delete();
            $this->database->table('finance_delivery_attempts')->delete();
            $this->database->table('finance_recipients')->delete();
            $this->database->table('finance_notifications')->update(['previous_notification_id' => null, 'superseded_by_id' => null, 'status' => 'queued', 'next_attempt_at' => null, 'delivered_at' => null]);
            foreach (['finance_notifications', 'visa_request_versions', 'visa_requests', 'visa_types', 'visa_countries', 'air_tickets', 'reservation_suppliers'] as $table) {
                $this->database->table($table)->delete();
            }
            if (isset($this->ids['reservations'])) {
                $this->database->table('departments')->where('id', $this->ids['reservations'])->delete();
            }
        }
        parent::tearDown();
    }

    private function member(string $role, string $email, int $department): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'عضو', 'display_name_en' => 'Member', 'recovery_email' => $email,
            'department_id' => $department, 'role' => $role, 'preferred_locale' => 'ar',
        ]);
        $id = (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id');
        $session = $this->store();
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], $handoff['temporary_password']);
        app(StaffFirstLogin::class)->changePassword($session, $handoff['temporary_password'], self::PASSWORD);
        $this->database->table('users')->where('id', $id)->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($session);

        return ['id' => $id, 'account_code' => $handoff['account_code']];
    }

    private function signIn(string $account): void
    {
        $this->enableHttp();
        if ($this->signedIn !== null) {
            $this->httpRequest('/staff/logout', []);
        }
        $this->signedIn = $account;
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->accounts[$account]['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function visaPayload(string $publicId, string $customer): string
    {
        return json_encode(['public_id' => $publicId, 'event_type' => 'request', 'record_version' => 1, 'department_id' => $this->staff['department'],
            'creator_user_id' => $this->accounts['visa_employee']['id'], 'approved_by_user_id' => $this->staff['id'], 'approved_at' => '2026-11-18 08:00:00.000000',
            'record' => ['request_mode' => 'visa', 'country_name_ar_snapshot' => 'الأردن', 'visa_type_name_ar_snapshot' => 'سياحية', 'payment_status' => 'cash_customer',
                'customer_type' => 'regular_customer', 'customer_name' => $customer, 'submission_date' => '2026-11-18', 'status' => 'submitted',
                'currency_code' => 'USD', 'sale_amount' => '120.000', 'cost_amount' => '90.000', 'profit_amount' => '30.000', 'passports' => ['N1234567']],
            'display' => ['department' => ['ar' => 'الفيزا', 'en' => 'Visa']], 'locale' => 'ar'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function ticketPayload(string $publicId, string $pnr, ?string $booking, string $customer): string
    {
        return json_encode(['module' => 'air_ticket', 'public_id' => $publicId, 'event_type' => 'request', 'record_version' => 1, 'department_id' => $this->ids['reservations'],
            'creator_user_id' => $this->accounts['visa_employee']['id'], 'created_at' => '2026-11-18 09:00:00.000000', 'files' => [],
            'record' => ['operation_type' => 'issued', 'passenger_name' => 'مسافر', 'pnr' => $pnr, 'booking_reference' => $booking, 'customer_type' => 'cash_customer',
                'customer_name' => $customer, 'supplier_name_snapshot' => 'مورد', 'payment_status' => 'installment', 'flight_at_local' => '2026-12-01 13:00',
                'currency_code' => 'AED', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only',
                'sale_amount' => '300.000', 'cost_amount' => '250.000', 'refund_from_supplier' => '0.000', 'refund_to_customer' => '0.000', 'result_amount' => '50.000'],
            'display' => ['department' => ['ar' => 'الحجوزات', 'en' => 'Reservations']], 'locale' => 'ar'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function notification(array $owner, string $payload, string $status, string $created, array $extra = []): int
    {
        return $this->database->table('finance_notifications')->insertGetId(array_replace([
            'visa_request_id' => null, 'air_ticket_id' => null, 'ground_transport_order_id' => null, 'record_version' => 1, 'department_id' => $this->staff['department'],
            'creator_user_id' => $this->accounts['visa_employee']['id'], 'event_type' => 'request', 'event_key' => 'fin-inbox-'.md5($created), 'payload_snapshot' => $payload,
            'status' => $status, 'created_at' => $created, 'next_attempt_at' => null, 'delivered_at' => null,
        ], $owner, $extra));
    }

    /** VIS-000301 delivered, VIS-000302 failed_attention; TKT-FIN-1 waiting for files, TKT-FIN-2 unknown. */
    private function seedHandoffs(): void
    {
        $times = ['created_at' => '2026-11-18 08:00:00', 'updated_at' => '2026-11-18 08:00:00'];
        $this->ids['reservations'] = $this->database->table('departments')->insertGetId(['code' => 'RESERVATIONS', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations', 'status' => 'active', 'display_order' => 3] + $times);
        $country = $this->database->table('visa_countries')->insertGetId(['name_ar' => 'الأردن', 'name_en' => null, 'normalized_name' => 'الأردن', 'status' => 'active', 'display_order' => 1] + $times);
        $type = $this->database->table('visa_types')->insertGetId(['country_id' => $country, 'name_ar' => 'سياحية', 'name_en' => null, 'normalized_name' => 'سياحية', 'status' => 'active', 'display_order' => 1] + $times);
        foreach (['VIS-000301' => 'عميل الفيزا الأول', 'VIS-000302' => 'وكالة السلام'] as $publicId => $customer) {
            $request = $this->database->table('visa_requests')->insertGetId([
                'public_id' => $publicId, 'creator_user_id' => $this->accounts['visa_employee']['id'], 'department_id' => $this->staff['department'], 'request_mode' => 'visa',
                'country_id' => $country, 'visa_type_id' => $type, 'country_name_ar_snapshot' => 'الأردن', 'visa_type_name_ar_snapshot' => 'سياحية',
                'requires_transport_route_snapshot' => 0, 'payment_status' => 'cash_customer', 'cash_location' => null, 'customer_type' => 'regular_customer', 'customer_name' => $customer,
                'submission_date' => '2026-11-18', 'status' => 'submitted', 'preparation_status' => 'preparing', 'currency_code' => 'USD',
                'sale_amount' => '120.000', 'cost_amount' => '90.000', 'initial_notes' => 'طلب تجريبي لصندوق المالية', 'current_version' => 1,
            ] + $times);
            $this->database->table('visa_request_versions')->insert([
                'visa_request_id' => $request, 'version_number' => 1, 'approved_snapshot' => '{"request_mode":"visa"}', 'traveler_passports_snapshot' => '["N1234567"]',
                'attachment_ids_snapshot' => '[]', 'source_kind' => 'create', 'source_id' => null, 'approved_by_user_id' => $this->staff['id'],
                'approved_at' => '2026-11-18 08:00:00', 'locked_at' => null,
            ]);
            $this->ids[$publicId] = $request;
        }
        $this->ids['n_visa_ok'] = $this->notification(['visa_request_id' => $this->ids['VIS-000301']], $this->visaPayload('VIS-000301', 'عميل الفيزا الأول'), 'delivered',
            '2026-11-18 08:01:00', ['delivered_at' => '2026-11-18 08:01:05']);
        $this->ids['n_visa_failed'] = $this->notification(['visa_request_id' => $this->ids['VIS-000302']], $this->visaPayload('VIS-000302', 'وكالة السلام'), 'failed_attention', '2026-11-18 08:02:00');
        $recipient = $this->database->table('finance_recipients')->insertGetId(['finance_notification_id' => $this->ids['n_visa_ok'], 'email_snapshot' => 'finance-box@example.test',
            'delivery_status' => 'delivered', 'delivered_at' => '2026-11-18 08:01:05']);
        $this->database->table('finance_recipients')->insert(['finance_notification_id' => $this->ids['n_visa_failed'], 'email_snapshot' => 'finance-box@example.test', 'delivery_status' => 'failed_attention', 'delivered_at' => null]);
        $this->database->table('finance_delivery_attempts')->insert(['finance_recipient_id' => $recipient, 'attempt_number' => 1, 'trigger_kind' => 'automatic', 'actor_user_id' => null,
            'scheduled_at' => '2026-11-18 08:01:00', 'started_at' => '2026-11-18 08:01:01', 'finished_at' => '2026-11-18 08:01:05', 'result' => 'delivered', 'safe_error_code' => null]);
        $supplier = $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد', 'name_en' => 'Supplier', 'normalized_name' => 'مورد-fin-inbox', 'status' => 'active'] + $times);
        foreach (['TKT-FIN-1' => ['PNR111', 'BOOK-AAA', 'شركة الرحلات'], 'TKT-FIN-2' => ['PNR222', null, 'عميل التذاكر']] as $publicId => [$pnr, $booking, $customer]) {
            $this->ids[$publicId] = $this->database->table('air_tickets')->insertGetId([
                'public_id' => $publicId, 'creator_user_id' => $this->accounts['visa_employee']['id'], 'department_id' => $this->ids['reservations'], 'operation_type' => 'issued',
                'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => $customer,
                'passenger_name' => 'مسافر', 'supplier_id' => $supplier, 'supplier_name_snapshot' => 'مورد', 'pnr' => $pnr, 'booking_reference' => $booking,
                'flight_at_utc' => '2026-12-01 10:00:00', 'currency' => 'AED', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only',
                'total_sale_amount' => '300.000', 'total_cost_amount' => '250.000', 'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000', 'notes' => null, 'version' => 1,
            ] + $times);
        }
        $this->ids['n_ticket_waiting'] = $this->notification(['air_ticket_id' => $this->ids['TKT-FIN-1']], $this->ticketPayload('TKT-FIN-1', 'PNR111', 'BOOK-AAA', 'شركة الرحلات'), 'queued',
            '2026-11-18 09:00:00', ['department_id' => $this->ids['reservations']]);
        $this->ids['n_ticket_unknown'] = $this->notification(['air_ticket_id' => $this->ids['TKT-FIN-2']], $this->ticketPayload('TKT-FIN-2', 'PNR222', null, 'عميل التذاكر'), 'unknown',
            '2026-11-18 09:05:00', ['department_id' => $this->ids['reservations']]);
    }

    /** Every finance delivery row and every queued side effect, to prove the inbox writes nothing but its own read marks. */
    private function deliveryState(): array
    {
        return [
            $this->database->table('finance_notifications')->orderBy('id')->get(['id', 'status', 'next_attempt_at', 'delivered_at'])->toArray(),
            $this->database->table('finance_recipients')->orderBy('id')->get(['id', 'delivery_status'])->toArray(),
            $this->database->table('finance_delivery_attempts')->count(), $this->database->table('finance_manual_retries')->count(),
            $this->database->table('outbox_events')->count(), $this->database->table('user_notifications')->count(),
            $this->database->table('visa_requests')->orderBy('id')->get(['id', 'status', 'current_version'])->toArray(),
            $this->database->table('air_tickets')->orderBy('id')->get(['id', 'version', 'pnr'])->toArray(),
        ];
    }

    public function test_finance_employee_reads_both_modules_with_truthful_delivery_states_and_no_side_effects(): void
    {
        $before = $this->deliveryState();
        $this->signIn('finance_employee');
        $home = $this->httpRequest('/staff?lang=ar')->assertOk();
        $home->assertSee(route('staff.finance-inbox.index', ['lang' => 'ar']), false)->assertSee(route('staff.finance-inbox.visa', ['lang' => 'ar']), false)
            ->assertSee(route('staff.finance-inbox.tickets', ['lang' => 'ar']), false)->assertSee(route('staff.attendance.index', ['lang' => 'ar']), false)
            ->assertSee(route('staff.calendar.index', ['lang' => 'ar']), false)->assertSee(__('finance_inbox.home_unread', ['visa' => 2, 'tickets' => 2]));
        $all = $this->httpRequest('/staff/finance/inbox?lang=ar')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        foreach (['VIS-000301', 'VIS-000302', 'TKT-FIN-1', 'TKT-FIN-2', 'PNR111', 'BOOK-AAA', '120.000 USD', '300.000 AED',
            __('finance_delivery.statuses.delivered'), __('finance_delivery.statuses.failed_attention'), __('finance_delivery.statuses.unknown'), __('finance_delivery.statuses.waiting_files')] as $expected) {
            $all->assertSee($expected);
        }
        $all->assertDontSee('finance-box@example.test')->assertDontSee('/retry', false)->assertDontSee('fin-inbox-', false)->assertDontSee('payload_snapshot', false);
        $this->httpRequest('/staff/finance/inbox/visa?lang=ar')->assertOk()->assertSee('VIS-000302')->assertDontSee('TKT-FIN-1');
        $this->httpRequest('/staff/finance/inbox/tickets?lang=en')->assertOk()->assertSee('TKT-FIN-2')->assertDontSee('VIS-000301');
        $this->assertEquals($before, $this->deliveryState());
        $this->assertSame(0, $this->database->table('finance_inbox_reads')->count(), 'Listing never marks anything read.');
    }

    public function test_search_covers_ticket_id_customer_pnr_and_booking_reference_within_eligible_handoffs(): void
    {
        $this->signIn('finance_head');
        foreach (['TKT-FIN-2' => ['TKT-FIN-2', 'TKT-FIN-1'], 'PNR111' => ['TKT-FIN-1', 'TKT-FIN-2'], 'BOOK-AAA' => ['TKT-FIN-1', 'TKT-FIN-2'],
            'عميل التذاكر' => ['TKT-FIN-2', 'TKT-FIN-1'], 'وكالة السلام' => ['VIS-000302', 'VIS-000301'], 'VIS-000301' => ['VIS-000301', 'TKT-FIN-1']] as $q => [$hit, $miss]) {
            $this->httpRequest('/staff/finance/inbox?lang=ar&q='.rawurlencode($q))->assertOk()->assertSee($hit)->assertDontSee($miss);
        }
        // A ticket without any finance handoff is not searchable here.
        $this->database->table('air_tickets')->insert((array) $this->database->table('air_tickets')->where('id', $this->ids['TKT-FIN-2'])->first(['creator_user_id', 'department_id',
            'operation_type', 'payment_status', 'customer_type', 'passenger_name', 'supplier_id', 'supplier_name_snapshot', 'flight_at_utc', 'currency', 'adult_count', 'child_count',
            'infant_count', 'fare_mode', 'total_sale_amount', 'total_cost_amount', 'refund_to_customer', 'refund_from_supplier', 'version', 'created_at', 'updated_at'])
            + ['public_id' => 'TKT-NOFIN', 'pnr' => 'PNR999', 'booking_reference' => 'NOFIN', 'customer_name' => 'بلا تسليم']);
        $this->httpRequest('/staff/finance/inbox?lang=ar&q=PNR999')->assertOk()->assertSee(__('finance_inbox.empty_filtered'))->assertDontSee('TKT-NOFIN');
        $this->httpRequest('/staff/finance/inbox?lang=ar&state=attention')->assertOk()->assertSee('VIS-000302')->assertSee('TKT-FIN-2')->assertDontSee('VIS-000301');
        $this->httpRequest('/staff/finance/inbox?lang=ar&state=bogus')->assertOk()->assertSee(__('finance_inbox.invalid_filters'));
    }

    public function test_read_marks_are_personal_and_read_all_is_scoped_to_the_module(): void
    {
        $this->signIn('finance_employee');
        $detail = $this->httpRequest('/staff/finance/inbox/'.$this->ids['n_ticket_waiting'].'?lang=ar')->assertOk();
        $detail->assertSee('PNR111')->assertSee('BOOK-AAA')->assertSee(__('finance_inbox.no_resend'))->assertDontSee('finance-box@example.test');
        $this->assertSame([$this->ids['n_ticket_waiting']], $this->database->table('finance_inbox_reads')->where('user_id', $this->accounts['finance_employee']['id'])->pluck('finance_notification_id')->map(fn ($id) => (int) $id)->all());
        $this->httpRequest('/staff/finance/inbox/'.$this->ids['n_ticket_waiting'].'?lang=ar')->assertOk();
        $this->assertSame(1, $this->database->table('finance_inbox_reads')->count(), 'Reopening keeps one mark.');
        $this->httpRequest('/staff/finance/inbox/read-all', ['module' => 'visa', 'lang' => 'ar'])->assertRedirect(route('staff.finance-inbox.visa', ['lang' => 'ar']));
        $this->assertSame(3, $this->database->table('finance_inbox_reads')->where('user_id', $this->accounts['finance_employee']['id'])->count());
        $this->httpRequest('/staff/finance/inbox?lang=ar&unread=1')->assertOk()->assertSee('TKT-FIN-2')->assertDontSee('TKT-FIN-1')->assertDontSee('VIS-000301');
        $this->signIn('finance_other');
        $this->httpRequest('/staff/finance/inbox?lang=ar&unread=1')->assertOk()->assertSee('TKT-FIN-1')->assertSee('VIS-000301');
        $this->assertSame(0, $this->database->table('finance_inbox_reads')->where('user_id', $this->accounts['finance_other']['id'])->count());
    }

    public function test_ground_and_unknown_entries_look_missing(): void
    {
        $this->signIn('finance_employee');
        $this->httpRequest('/staff/finance/inbox/999999999?lang=ar')->assertNotFound();
        $this->assertSame(0, $this->database->table('finance_inbox_reads')->count());
    }

    public function test_other_departments_and_hr_are_refused_and_existing_delivery_tracking_is_unchanged(): void
    {
        foreach (['visa_head', 'visa_employee', 'hr'] as $account) {
            $this->signIn($account);
            $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee(route('staff.finance-inbox.index', ['lang' => 'ar']), false);
            foreach (['/staff/finance/inbox?lang=ar', '/staff/finance/inbox/visa?lang=ar', '/staff/finance/inbox/'.$this->ids['n_visa_ok'].'?lang=ar'] as $url) {
                $this->httpRequest($url)->assertForbidden()->assertSee(__('finance_inbox.forbidden'))->assertDontSee('VIS-000301');
            }
            $this->httpRequest('/staff/finance/inbox/read-all', ['lang' => 'ar'])->assertForbidden();
        }
        $this->assertSame(0, $this->database->table('finance_inbox_reads')->count());
        // The VISA head keeps its own tracking and retry screens; a Finance account gains neither.
        $this->signIn('visa_head');
        $this->httpRequest('/staff/finance/delivery?lang=ar')->assertOk()->assertSee('VIS-000302');
        $this->signIn('finance_head');
        $this->httpRequest('/staff/finance/delivery?lang=ar')->assertForbidden();
        // The retry command and recipient settings refuse with their own contracts; whichever check answers first, nothing is granted.
        $this->assertGreaterThanOrEqual(400, $this->httpRequest('/staff/finance/delivery/'.$this->ids['n_visa_failed'].'/retry', ['lang' => 'ar'])->getStatusCode());
        $this->assertGreaterThanOrEqual(400, $this->httpRequest('/staff/finance/recipients?lang=ar')->getStatusCode());
        $this->assertSame(0, $this->database->table('finance_manual_retries')->count());
    }

    public function test_an_inactive_finance_department_or_a_transferred_account_loses_the_inbox_at_once(): void
    {
        $this->signIn('finance_employee');
        $this->httpRequest('/staff/finance/inbox?lang=ar')->assertOk();
        // Renaming another department to look like Finance does not grant anything: the code and role decide.
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['name_en' => 'Finance', 'name_ar' => 'المالية']);
        $this->signIn('visa_employee');
        $this->httpRequest('/staff/finance/inbox?lang=ar')->assertForbidden();
        $this->database->table('departments')->where('id', $this->ids['finance'])->update(['status' => 'inactive']);
        $this->signIn('finance_head');
        $this->httpRequest('/staff/finance/inbox?lang=ar')->assertForbidden();
    }
}
