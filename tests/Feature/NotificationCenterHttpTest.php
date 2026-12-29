<?php

namespace Tests\Feature;

use App\Organization\Departments;
use App\Reservations\GroundReminders;
use App\Reservations\TicketInput;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GroundTestCase;

/**
 * Real routes, staff and Owner sessions, CSRF, GroundCreation over HTTP, the reminder worker and MariaDB for the S-07-R1
 * notification center, home summary and ground detail state. Fixture rows written directly are marked as such.
 */
class NotificationCenterHttpTest extends GroundTestCase
{
    private const PASSENGER = 'مسافر <b>سري</b> & "خاص"';

    private function signIn(string $role = 'employee'): void
    {
        $this->activeStaff($role);
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        $this->database->table('finance_routes')->insert([
            'department_id' => $this->staff['department'], 'event_type' => 'request', 'email_address' => 'finance@example.test',
            'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
        ]);
        $this->supplier = (int) $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد النقل', 'name_en' => 'Road Co', 'normalized_name' => 'مورد النقل',
            'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->staffLogin();
    }

    private function staffLogin(): void
    {
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function tripIn(int $seconds): string
    {
        $now = (int) $this->database->selectOne('SELECT UNIX_TIMESTAMP() AS t')->t;

        return (new DateTimeImmutable('@'.($now + $seconds)))->setTimezone(new DateTimeZone(TicketInput::TIMEZONE))->format('Y-m-d\TH:i');
    }

    /** One order through the real form, then the worker run that the schedule would make. */
    private function createOrder(array $overrides = []): object
    {
        $html = $this->httpRequest('/staff/reservations/ground/create?lang=ar')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));
        $this->httpRequest('/staff/reservations/ground?lang=ar', array_replace([
            'idempotency_key' => $match[1], 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'customer_type' => 'cash_customer',
            'customer_name' => 'زبون النقل', 'agent_rep_name' => '', 'passenger_name' => self::PASSENGER, 'supplier_id' => (string) $this->supplier,
            'currency' => 'USD', 'origin_location' => str_repeat('طريق مطار أربيل الدولي ', 12), 'destination_location' => 'دهوك - الفندق',
            'trip_datetime' => $this->tripIn(2 * 3600), 'reminder_offset_hours' => '24', 'total_sale_amount' => '150', 'total_cost_amount' => '120.5', 'notes' => '',
        ], $overrides))->assertStatus(303);

        return $this->database->table('ground_transport_orders')->orderByDesc('id')->first();
    }

    private function emit(): void
    {
        $this->assertGreaterThan(0, app(GroundReminders::class)->deliverDue(10)['notified']);
    }

    private function member(string $code, string $role): int
    {
        $roleId = $this->database->table('roles')->where('key', $role)->value('id') ?? $this->database->table('roles')->insertGetId([
            'key' => $role, 'name_ar' => 'دور', 'name_en' => 'Role', 'is_system' => 1, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);

        return (int) $this->database->table('users')->insertGetId([
            'account_code' => 'CR-NC'.$code, 'display_name_ar' => 'عضو', 'display_name_en' => 'Member', 'must_change_password' => 0,
            'current_department_id' => $this->staff['department'], 'current_role_id' => $roleId, 'status' => 'active', 'preferred_locale' => 'en',
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function row(int $user): object
    {
        return $this->database->table('user_notifications')->where('recipient_user_id', $user)->sole();
    }

    /** Snapshot of every row that following or reading must never touch. */
    private function untouchable(): array
    {
        return array_map(fn (string $table): array => $this->database->table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            ['ground_transport_orders', 'finance_notifications', 'notification_events', 'ground_trip_reminders']);
    }

    public function test_center_shows_own_reminder_with_fresh_details_and_reading_changes_nothing(): void
    {
        $this->signIn();
        $order = $this->createOrder();
        $this->member('H1', 'department_head');
        $this->emit();
        $mine = $this->row($this->staff['id']);
        $before = $this->untouchable();

        foreach (['ar', 'en'] as $locale) {
            $html = $this->httpRequest('/staff/notifications?lang='.$locale)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();
            $this->assertStringContainsString('id="notification-'.$mine->id.'"', $html);
            $this->assertStringContainsString(e(self::PASSENGER), $html);
            $this->assertStringNotContainsString(self::PASSENGER, $html, 'Passenger text is escaped.');
            $this->assertStringContainsString(e(trim(str_repeat('طريق مطار أربيل الدولي ', 12))), $html);
            $this->assertStringContainsString('دهوك - الفندق', $html);
            $this->assertStringContainsString(GroundReminders::local($order->trip_at_utc), $html);
            $this->assertStringContainsString('data-notification-timing="upcoming"', $html);
            $this->assertStringContainsString('href="'.route('staff.reservation-ground.show', ['publicId' => $order->public_id, 'lang' => $locale]).'"', $html);
            $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote(route('staff.notifications.follow', ['id' => $mine->id, 'lang' => $locale]), '#').'" data-busy-form>\s*<input type="hidden" name="_token"#', $html);
            $this->assertStringContainsString(trans('notifications.follow', [], $locale), $html);
            $this->assertStringContainsString('class="ti tabler-bell"', $html, 'The header bell links to the center.');
        }
        // Reading never marks anything read, followed or resolved.
        $this->assertSame([null, null], [$this->row($this->staff['id'])->read_at, $this->row($this->staff['id'])->acknowledged_at]);
        $this->assertSame($before, $this->untouchable());
        $this->assertSame(1, $this->database->table('user_notifications')->whereNull('acknowledged_at')->where('recipient_user_id', '<>', $this->staff['id'])->count());

        $this->httpRequest('/staff/notifications?lang=en&type=bogus&status=x')->assertOk()->assertSee(__('notifications.filter_invalid'))->assertSee('id="notification-'.$mine->id.'"', false);
        $this->httpRequest('/staff/notifications?lang=en&type=finance_failure')->assertOk()->assertSee(trans('notifications.empty_filtered', [], 'en'))->assertDontSee('id="notification-'.$mine->id.'"', false);
    }

    public function test_follow_is_csrf_protected_own_only_personal_and_replay_safe(): void
    {
        $this->signIn();
        $head = $this->member('H1', 'department_head');
        $this->createOrder();
        $this->emit();
        $mine = $this->row($this->staff['id']);
        $theirs = $this->row($head);
        $before = $this->untouchable();

        // A missing or wrong CSRF token is refused by the unchanged web middleware before any change.
        foreach (['', 'wrong-token'] as $token) {
            $this->httpRequest('/staff/notifications/'.$mine->id.'/follow?lang=ar', ['_token' => $token])->assertStatus(419);
        }
        $this->assertNull($this->row($this->staff['id'])->acknowledged_at);
        // Another recipient's row looks exactly like a missing one.
        $this->httpRequest('/staff/notifications/'.$theirs->id.'/follow?lang=ar', [])->assertNotFound();
        $this->httpRequest('/staff/notifications/'.($theirs->id + 1000).'/follow?lang=ar', [])->assertNotFound();
        $this->assertNull($this->row($head)->acknowledged_at);

        $this->httpRequest('/staff/notifications/'.$mine->id.'/follow?lang=en', ['status' => 'open', 'type' => 'ground_trip', 'page' => '1'])
            ->assertStatus(303)->assertRedirect(route('staff.notifications.index', ['lang' => 'en', 'type' => 'ground_trip', 'status' => 'open']).'#notification-'.$mine->id);
        $followed = $this->row($this->staff['id'])->acknowledged_at;
        $this->assertNotNull($followed);
        $this->assertNull($this->row($this->staff['id'])->read_at, 'Following is not reading.');
        $this->assertNull($this->row($head)->acknowledged_at, 'Other recipients keep their own state.');
        $this->assertSame($before, $this->untouchable(), 'Order, finance, event and reminder are unchanged.');
        $this->httpRequest('/staff/notifications?lang=en&status=open&type=ground_trip')->assertOk()
            ->assertSee(trans('notifications.followed', [], 'en'))->assertSee('class="alert alert-success" role="status"', false);

        // A double click or replay keeps the first mark and says so.
        $this->httpRequest('/staff/notifications/'.$mine->id.'/follow?lang=en', [])->assertStatus(303);
        $this->assertSame($followed, $this->row($this->staff['id'])->acknowledged_at);
        $this->assertSame(trans('notifications.already_followed', [], 'en'), session('status'));

        $this->httpRequest('/staff/notifications?lang=en&status=open')->assertOk()->assertDontSee('id="notification-'.$mine->id.'"', false);
        $done = $this->httpRequest('/staff/notifications?lang=en&status=done')->assertOk()->getContent();
        $this->assertStringContainsString('data-notification-followed', $done);
        $this->assertStringNotContainsString(route('staff.notifications.follow', ['id' => $mine->id, 'lang' => 'en']), $done);
    }

    public static function inactiveReminders(): array
    {
        return [['replaced', 'outdated'], ['time_changed', 'outdated'], ['passed', 'trip_passed']];
    }

    #[DataProvider('inactiveReminders')]
    public function test_obsolete_and_past_reminders_leave_the_actionable_queue_and_refuse_a_stale_follow(string $change, string $timing): void
    {
        $this->signIn();
        $order = $this->createOrder($change === 'passed' ? ['trip_datetime' => $this->tripIn(60)] : []);
        $this->emit();
        $mine = $this->row($this->staff['id']);
        if ($change === 'passed') {
            $this->clock((int) $this->database->selectOne('SELECT UNIX_TIMESTAMP() AS t')->t + 120);
        } else {
            // Stand-in for a correction; a same-version time mismatch must also fail closed, never combine old/new facts.
            $this->database->table('ground_transport_orders')->where('id', $order->id)->update(['origin_location' => 'CORRECTED ROUTE NOT AN OLD SNAPSHOT',
                ...($change === 'replaced' ? ['version' => 2] : ['trip_at_utc' => DB::raw('trip_at_utc + INTERVAL 1 HOUR')])]);
        }
        $this->httpRequest('/staff/notifications?lang=en&status=open')->assertOk()->assertDontSee('id="notification-'.$mine->id.'"', false);
        $archive = $this->httpRequest('/staff/notifications?lang=en&status=done')->assertOk()->getContent();
        $this->assertStringContainsString('data-notification-timing="'.$timing.'"', $archive);
        $this->assertStringNotContainsString('CORRECTED ROUTE NOT AN OLD SNAPSHOT', $archive);
        $this->assertStringNotContainsString(route('staff.notifications.follow', ['id' => $mine->id, 'lang' => 'en']), $archive);
        $this->httpRequest('/staff/notifications/'.$mine->id.'/follow?lang=en', [])->assertStatus(303);
        $this->assertNull($this->row($this->staff['id'])->acknowledged_at);
        $this->httpRequest('/staff/notifications?lang=en')->assertOk()->assertSee(trans('notifications.not_current', [], 'en'));
        $this->httpRequest('/staff?lang=en')->assertOk()->assertSee(trans('notifications.home_none', [], 'en'));
    }

    public function test_finance_failure_rows_show_status_and_tracking_but_can_never_be_followed(): void
    {
        $this->signIn('department_head');
        $order = $this->createOrder();
        $notice = $this->database->table('finance_notifications')->where('ground_transport_order_id', $order->id)->sole();
        // Fixture: the shared alert row FinanceAlerts writes after an exhausted delivery.
        $event = $this->database->table('notification_events')->insertGetId([
            'event_key' => 'finance_delivery_failed:'.$notice->id, 'kind' => 'finance_delivery_failed', 'source_module' => 'reservations', 'department_id' => $order->department_id,
            'finance_notification_id' => $notice->id, 'ground_trip_reminder_id' => null, 'state' => 'open', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $row = $this->database->table('user_notifications')->insertGetId([
            'notification_event_id' => $event, 'recipient_user_id' => $this->staff['id'], 'title_key' => 'finance_alerts.delivery_failed',
            'safe_summary' => trans('finance_alerts.delivery_failed_summary', ['request' => $order->public_id], 'ar'), 'target_path' => '/x', 'priority' => 'critical',
            'read_at' => null, 'acknowledged_at' => null, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $this->emit();
        $before = $this->untouchable();
        $inboxBefore = $this->database->table('user_notifications')->orderBy('id')->get()->toJson();
        $this->withHeaders(['Accept' => 'application/json']);
        $menu = $this->httpRequest('/staff/notifications/menu?lang=ar')->assertOk()->json('items');
        $this->assertCount(2, $menu);
        $states = array_column($menu, 'state');
        sort($states);
        $this->assertSame(['attention', 'reminder'], $states);
        $this->httpRequest('/staff/notifications/summary')->assertOk()->assertJsonPath('finance_attention', 1)->assertJsonPath('visa_returned', null);
        $this->httpRequest('/staff/notifications/read-all', ['_token' => 'invalid'])->assertStatus(419);
        $this->httpRequest('/staff/notifications/read-all', [])->assertOk()->assertExactJson(['marked' => 0]);
        $this->assertSame($inboxBefore, $this->database->table('user_notifications')->orderBy('id')->get()->toJson());

        $html = $this->httpRequest('/staff/notifications?lang=ar&type=finance_failure')->assertOk()->getContent();
        $this->assertStringContainsString('data-notification-state="open"', $html);
        $this->assertStringContainsString('href="'.route('staff.finance-delivery.show', ['id' => $notice->id, 'lang' => 'ar']).'"', $html);
        $this->assertStringNotContainsString('/follow', $html);
        $this->assertStringNotContainsString('href="/x', $html, 'The stored path is never used as a link.');

        $this->httpRequest('/staff/notifications/'.$row.'/follow?lang=ar', [])->assertNotFound();
        $this->assertNull($this->database->table('user_notifications')->where('id', $row)->value('acknowledged_at'));
        $this->assertSame($before, $this->untouchable(), 'The finance failure stays open and the notice unchanged.');
        $elsewhere = $this->database->table('departments')->insertGetId([
            'code' => 'OTHER', 'name_ar' => 'قسم آخر', 'name_en' => 'Other', 'status' => 'active', 'display_order' => 3,
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_department_id' => $elsewhere]);
        $this->staffLogin();
        $this->httpRequest('/staff/notifications/summary')->assertOk()->assertJsonPath('finance_attention', null);
    }

    public function test_a_transferred_former_head_keeps_the_row_but_not_the_order_details(): void
    {
        $this->signIn('department_head');
        $order = $this->createOrder();
        $this->emit();
        $mine = $this->row($this->staff['id']);
        $this->httpRequest('/staff/logout', [])->assertRedirect();
        $elsewhere = $this->database->table('departments')->insertGetId([
            'code' => 'ELSEWHERE', 'name_ar' => 'قسم آخر', 'name_en' => 'Other', 'status' => 'active', 'display_order' => 2,
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_department_id' => $elsewhere]);
        $this->staffLogin();

        $html = $this->httpRequest('/staff/notifications?lang=ar')->assertOk()->getContent();
        $this->assertStringContainsString('id="notification-'.$mine->id.'"', $html);
        $this->assertStringContainsString('data-notification-hidden', $html);
        $this->assertStringContainsString(e($mine->safe_summary), $html);
        $this->assertStringNotContainsString(e(self::PASSENGER), $html);
        $this->assertStringNotContainsString('دهوك - الفندق', $html);
        $this->assertStringNotContainsString(route('staff.reservation-ground.show', ['publicId' => $order->public_id, 'lang' => 'ar']), $html);
        $this->httpRequest('/staff/reservations/ground/'.$order->public_id.'?lang=ar')->assertForbidden();
        // The personal mark remains the recipient's own to set.
        $this->httpRequest('/staff/notifications/'.$mine->id.'/follow?lang=ar', [])->assertStatus(303);
        $this->assertNotNull($this->row($this->staff['id'])->acknowledged_at);
    }

    public function test_pages_hold_25_rows_newest_first_with_a_stable_tie_break_and_kept_filters(): void
    {
        $this->signIn();
        $year = $this->database->selectOne('SELECT YEAR(UTC_TIMESTAMP()) AS year')->year;
        // Fixture rows as the worker writes them, all received in the same microsecond.
        foreach (range(1, 26) as $number) {
            $command = $this->database->table('command_attempts')->insertGetId([
                'actor_user_id' => $this->staff['id'], 'command_type' => 'ground_transport.create', 'scope_key' => 'new', 'idempotency_key' => 'seed-remind-'.str_pad((string) $number, 8, '0', STR_PAD_LEFT),
                'payload_hash' => hash('sha256', 'seed'.$number), 'state' => 'processing', 'result_kind' => null, 'result_id' => null, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'completed_at' => null,
            ]);
            $order = $this->database->table('ground_transport_orders')->insertGetId([
                'public_id' => 'GRD-'.$year.'-'.str_pad((string) (600000 + $number), 6, '0', STR_PAD_LEFT), 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'],
                'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'Seed customer',
                'passenger_name' => 'Seed passenger '.$number.'.', 'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد النقل', 'origin_location' => 'Seed origin',
                'destination_location' => 'Seed destination', 'trip_at_utc' => '2027-01-10 09:00:00', 'reminder_offset_hours' => 12, 'currency' => 'IQD',
                'total_sale_amount' => '10.000', 'total_cost_amount' => '5.000', 'notes' => null, 'version' => 1, 'creation_command_id' => $command,
                'created_at' => '2026-09-01 08:00:00.000000', 'updated_at' => '2026-09-01 08:00:00.000000',
            ]);
            $reminder = $this->database->table('ground_trip_reminders')->insertGetId([
                'ground_transport_order_id' => $order, 'order_version' => 1, 'trip_at_utc' => '2027-01-10 09:00:00', 'offset_hours' => 12, 'due_at_utc' => '2027-01-09 21:00:00',
                'event_key' => 'ground_trip_reminder:'.$order.':v1', 'status' => 'notified', 'cancel_reason' => null, 'created_at' => '2026-09-01 08:00:00.000000',
                'notified_at' => '2026-09-02 08:00:00.000000', 'cancelled_at' => null,
            ]);
            $event = $this->database->table('notification_events')->insertGetId([
                'event_key' => 'ground_trip_reminder:'.$order.':v1', 'kind' => 'ground_trip_reminder', 'source_module' => 'reservations', 'department_id' => $this->staff['department'],
                'finance_notification_id' => null, 'ground_trip_reminder_id' => $reminder, 'state' => 'open', 'occurred_at' => '2026-09-02 08:00:00.000000',
            ]);
            $this->database->table('user_notifications')->insert([
                'notification_event_id' => $event, 'recipient_user_id' => $this->staff['id'], 'title_key' => 'notifications.ground_trip.title', 'safe_summary' => 'Seed '.$number,
                'target_path' => '/x', 'priority' => 'normal', 'read_at' => null, 'acknowledged_at' => null, 'created_at' => '2026-09-02 08:00:00.000000',
            ]);
        }
        $first = $this->httpRequest('/staff/notifications?lang=en&type=ground_trip')->assertOk()->getContent();
        $this->assertSame(25, substr_count($first, 'class="notification-item"'));
        $this->assertStringContainsString('Seed passenger 26.', $first);
        $this->assertStringNotContainsString('Seed passenger 1.', $first);
        $this->assertStringContainsString('type=ground_trip', $first);
        $this->assertStringContainsString('page=2', $first);
        $second = $this->httpRequest('/staff/notifications?lang=en&type=ground_trip&page=2')->assertOk()->getContent();
        $this->assertSame(1, substr_count($second, 'class="notification-item"'));
        $this->assertStringContainsString('Seed passenger 1.', $second);
        // Following from page 2 returns to page 2 with the same filter.
        $last = (int) $this->database->table('user_notifications')->min('id');
        $this->httpRequest('/staff/notifications/'.$last.'/follow?lang=en', ['type' => 'ground_trip', 'page' => '2', 'status' => 'bogus'])
            ->assertRedirect(route('staff.notifications.index', ['lang' => 'en', 'type' => 'ground_trip', 'page' => 2]).'#notification-'.$last);
    }

    public function test_home_summary_and_ground_detail_show_the_real_reminder_state(): void
    {
        $this->signIn();
        $order = $this->createOrder(['trip_datetime' => $this->tripIn(3 * 86400)]);
        $home = $this->httpRequest('/staff?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString('data-reminder-summary', $home);
        $this->assertStringContainsString(__('notifications.home_none'), $home);
        $this->assertStringNotContainsString('<form method="post" action="'.url('/staff/notifications'), $home);
        $detail = $this->httpRequest('/staff/reservations/ground/'.$order->public_id.'?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString('data-ground-reminder-state="pending"', $detail);
        $this->assertStringContainsString(GroundReminders::local($this->database->table('ground_trip_reminders')->sole()->due_at_utc), $detail);
        $this->assertStringNotContainsString(route('staff.notifications.index', ['lang' => 'en', 'type' => 'ground_trip']), $detail, 'No claim before the inbox row exists.');

        $due = $this->createOrder();
        $this->emit();
        $home = $this->httpRequest('/staff?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString(__('notifications.home_pending', ['count' => 1]), $home);
        $this->assertStringContainsString(e(route('staff.notifications.index', ['lang' => 'en', 'type' => 'ground_trip', 'status' => 'open'])), $home);
        $detail = $this->httpRequest('/staff/reservations/ground/'.$due->public_id.'?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString('data-ground-reminder-state="notified"', $detail);
        $this->assertStringContainsString(e(route('staff.notifications.index', ['lang' => 'en', 'type' => 'ground_trip'])), $detail);
    }

    public function test_owner_calendar_inbox_does_not_grant_staff_inbox_access_and_visitors_must_sign_in(): void
    {
        // Owner overview adds a calendar-only menu and personal read-all, not staff finance or ground follow authority.
        $routes = array_values(array_filter(array_keys(Route::getRoutes()->getRoutesByName()), fn (string $name): bool => str_starts_with($name, 'owner.') && str_contains($name, 'notification')));
        sort($routes);
        $this->assertSame(['owner.notifications.index', 'owner.notifications.menu', 'owner.notifications.read', 'owner.notifications.read-all', 'owner.notifications.summary'], $routes);
        $this->enableHttp();
        $this->httpRequest('/staff/notifications?lang=en')->assertRedirect(route('login', ['lang' => 'en']));
        $this->httpRequest('/owner/notifications?lang=en')->assertRedirect(route('login', ['lang' => 'en']));
        $this->signInHttp();
        $this->httpRequest('/staff/notifications?lang=en')->assertRedirect(route('login', ['lang' => 'en']));
        $this->httpRequest('/owner/notifications?lang=en')->assertOk();
        $this->assertSame(0, $this->database->table('user_notifications')->count());
    }
}
