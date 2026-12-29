<?php

namespace Tests\Feature;

use App\Organization\Departments;
use App\Reservations\TicketPendingUploads;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * Real routes, staff and Owner sessions, CSRF, uploads, GroundCreation and MariaDB for the S-07-U1 ground transport
 * screens. Test-owned rows are removed newest notice first and the GRD counter restored before the shared cleanup.
 */
class GroundRequestHttpTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_attachments',
        'ground_trip_reminders', 'ground_transport_orders', 'command_attempts', 'reservation_suppliers'];

    private const PASSENGER = 'مسافر بري سري';

    private string $files;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-ground-http-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.reservation_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (self::TABLES as $table) {
                if ($table === 'finance_notifications') {
                    foreach ($this->database->table($table)->orderByDesc('id')->pluck('id') as $id) {
                        $this->database->table($table)->where('id', $id)->delete();
                    }
                } else {
                    $this->database->table($table)->delete();
                }
            }
            $this->database->table('outbox_events')->where('event_type', 'ground_transport.created')->delete();
            $this->database->table('ground_sequences')->where('id', 1)->update(['next_value' => 1]);
        }
        Storage::forgetDisk(TicketPendingUploads::DISK);
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    private function signIn(string $role = 'employee', string $code = 'RESERVATIONS', bool $recipients = true): void
    {
        $this->activeStaff($role);
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => $code]);
        if ($recipients) {
            $this->database->table('finance_routes')->insert([
                'department_id' => $this->staff['department'], 'event_type' => 'request', 'email_address' => 'finance@example.test',
                'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
            ]);
        }
        $this->supplier = (int) $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد النقل', 'name_en' => 'Road Co', 'normalized_name' => 'مورد النقل',
            'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function upload(string $name = 'voucher.png', string $type = 'png'): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, TicketPendingUploadsTest::bytes($type));

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }

    private function formKey(): string
    {
        $html = $this->httpRequest('/staff/reservations/ground/create?lang=ar')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));

        return $match[1];
    }

    /** Exactly the GroundInput fields plus the protocol key; no PNR, passenger count, fare mode or refund field. */
    private function fields(string $key, array $overrides = []): array
    {
        return array_replace([
            'idempotency_key' => $key, 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'customer_type' => 'cash_customer',
            'customer_name' => 'زبون النقل', 'agent_rep_name' => '', 'passenger_name' => self::PASSENGER, 'supplier_id' => (string) $this->supplier,
            'currency' => 'USD', 'origin_location' => 'مطار أربيل', 'destination_location' => 'دهوك', 'trip_datetime' => '2026-11-01T14:30',
            'reminder_offset_hours' => '24', 'total_sale_amount' => '150', 'total_cost_amount' => '120.5', 'notes' => '',
        ], $overrides);
    }

    private function order(): object
    {
        return $this->database->table('ground_transport_orders')->sole();
    }

    private function assertSessionsFreeOf(string ...$values): void
    {
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            foreach ($values as $value) {
                $this->assertStringNotContainsString($value, file_get_contents($file));
            }
        }
    }

    /** Direct fixture rows for paging and filters: each order needs its own creation command. */
    private function seedOrders(int $count, array $overrides = []): void
    {
        $year = $this->database->selectOne('SELECT YEAR(UTC_TIMESTAMP()) AS year')->year;
        foreach (range(1, $count) as $number) {
            $command = $this->database->table('command_attempts')->insertGetId([
                'actor_user_id' => $this->staff['id'], 'command_type' => 'ground_transport.create', 'scope_key' => 'new', 'idempotency_key' => 'seed-ground-'.str_pad((string) $number, 8, '0', STR_PAD_LEFT),
                'payload_hash' => hash('sha256', 'seed'.$number), 'state' => 'processing', 'result_kind' => null, 'result_id' => null, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'completed_at' => null,
            ]);
            $this->database->table('ground_transport_orders')->insert(array_replace([
                'public_id' => 'GRD-'.$year.'-'.str_pad((string) (500000 + $number), 6, '0', STR_PAD_LEFT), 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'],
                'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'Seed customer '.$number,
                'passenger_name' => 'Seed passenger', 'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد النقل', 'origin_location' => 'Seed origin',
                'destination_location' => 'Seed destination', 'trip_at_utc' => '2027-01-10 09:00:00', 'reminder_offset_hours' => 12, 'currency' => 'IQD',
                'total_sale_amount' => '10.000', 'total_cost_amount' => '5.000', 'notes' => null, 'version' => 1, 'creation_command_id' => $command,
                // Same created_at for all: the id tie-break must keep the order stable.
                'created_at' => '2026-10-01 08:00:00.000000', 'updated_at' => '2026-10-01 08:00:00.000000',
            ], $overrides));
        }
    }

    public function test_employee_creates_cash_order_without_files_and_sees_honest_detail_and_list(): void
    {
        $this->signIn();
        // S-08-A: home keeps one New ticket action; ground is reached from the sidebar list, whose page offers New order.
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee(route('staff.reservation-ground.index', ['lang' => 'ar']), false)
            ->assertDontSee(route('staff.reservation-ground.create', ['lang' => 'ar']), false);
        $create = $this->httpRequest('/staff/reservations/ground/create?lang=ar')->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $create->headers->get('Cache-Control'));
        $html = $create->getContent();
        foreach (['name="origin_location"', 'name="destination_location"', 'name="trip_datetime"', 'type="datetime-local"', 'name="reminder_offset_hours"', 'name="attachments[]"', 'name="loss_confirmed"'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        foreach (['name="pnr"', 'adult_count', 'fare_mode', 'refund_'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        // Route text has no 190-character cap; the optional file input is not natively required.
        $this->assertDoesNotMatchRegularExpression('/name="(origin|destination)_location"[^>]*maxlength/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="attachments\[\]"[^>]*required/', $html);
        // The shared toolbar searches ground orders from the ground screens.
        $this->assertStringContainsString('class="workspace-request-search" method="get" action="'.route('staff.reservation-ground.index').'"', $html);
        $this->assertStringContainsString(__('reservation_ground_ui.search_label'), $html);

        $key = $this->formKey();
        $response = $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($key));
        $order = $this->order();
        $response->assertStatus(303)->assertRedirect(route('staff.reservation-ground.show', ['publicId' => $order->public_id, 'lang' => 'ar']));
        $this->assertSame(['erbil', 'cash_customer', null, '150.000', '120.500', '2026-11-01 11:30:00', 24, 'مورد النقل'],
            [$order->cash_location, $order->customer_type, $order->agent_rep_name, $order->total_sale_amount, $order->total_cost_amount,
                substr($order->trip_at_utc, 0, 19), (int) $order->reminder_offset_hours, $order->supplier_name_snapshot]);
        $this->assertSame(0, $this->database->table('reservation_attachments')->count());
        $this->assertSessionsFreeOf(self::PASSENGER, 'مطار أربيل');

        // A refresh/retry of the same submission replays without a duplicate order.
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($key))->assertStatus(303);
        $this->assertSame(1, $this->database->table('ground_transport_orders')->count());

        $detail = $this->httpRequest('/staff/reservations/ground/'.$order->public_id.'?lang=ar')->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $html = $detail->getContent();
        foreach ([self::PASSENGER, 'مطار أربيل', 'دهوك', '2026-11-01 14:30', '150.000 USD', '120.500 USD', '29.500 USD', 'مورد النقل',
            __('reservation_ground_ui.reminders.24'), __('reservation_ground_ui.cash_locations.erbil'), __('reservation_ground_ui.files_none')] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('data-ground-finance-status="missing"', $html);
        $this->assertStringNotContainsString('finance@example.test', $html);
        $this->assertStringNotContainsString(__('reservation_ground_ui.finance_tracking'), $html);
        $this->assertStringNotContainsString('data-ground-loss', $html);

        $list = $this->httpRequest('/staff/reservations/ground?lang=ar')->assertOk()->getContent();
        $this->assertStringContainsString($order->public_id, $list);
        $this->assertStringContainsString('29.500 USD', $list);
    }

    public function test_agency_installment_with_optional_file_freezes_a_waiting_notice(): void
    {
        $this->signIn('department_head');
        $fields = $this->fields($this->formKey(), ['payment_status' => 'installment', 'cash_location' => 'syria', 'customer_type' => 'agent_representative',
            'customer_name' => '', 'agent_rep_name' => 'وكالة الشام', 'attachments' => [$this->upload('voucher.pdf', 'pdf')]]);
        $this->httpRequest('/staff/reservations/ground?lang=en', $fields)->assertStatus(303);
        $order = $this->order();
        // Installment discards the retained hidden cash location; the agency keeps its own name independently.
        $this->assertSame([null, null, 'وكالة الشام'], [$order->cash_location, $order->customer_name, $order->agent_rep_name]);
        $file = $this->database->table('reservation_attachments')->sole();
        $this->assertSame([(int) $order->id, 'pending_scan'], [(int) $file->ground_transport_order_id, $file->scan_status]);
        $html = $this->httpRequest('/staff/reservations/ground/'.$order->public_id.'?lang=en')->assertOk()
            ->assertSee('data-ground-finance-status="waiting_files"', false)->getContent();
        $this->assertStringContainsString('voucher.pdf', $html);
        $this->assertStringContainsString(__('reservation_ground_ui.file_pending'), $html);
        $noticeId = $this->database->table('finance_notifications')->where('ground_transport_order_id', $order->id)->value('id');
        $this->assertStringContainsString(route('staff.finance-delivery.show', ['id' => $noticeId, 'lang' => 'en']), $html);
        foreach ([$file->storage_key, $file->sha256, '/files/', 'finance@example.test'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }

    public function test_loss_requires_confirmation_on_the_server_and_is_shown_as_text(): void
    {
        $this->signIn();
        $key = $this->formKey();
        $html = $this->httpRequest('/staff/reservations/ground?lang=en', $this->fields($key, ['total_sale_amount' => '100', 'total_cost_amount' => '120.5']))
            ->assertStatus(422)->getContent();
        $this->assertStringContainsString(__('reservation_ground.loss_confirmation_required'), $html);
        $this->assertStringContainsString('id="ground-error-summary"', $html);
        $this->assertSame(0, $this->database->table('ground_transport_orders')->count());

        $this->httpRequest('/staff/reservations/ground?lang=en', $this->fields($key, ['total_sale_amount' => '100', 'total_cost_amount' => '120.5', 'loss_confirmed' => '1']))
            ->assertStatus(303);
        $html = $this->httpRequest('/staff/reservations/ground/'.$this->order()->public_id.'?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString('-20.500 USD', $html);
        $this->assertStringContainsString(__('reservation_ground_ui.loss_saved', ['amount' => '20.500 USD']), $html);
        $this->assertStringContainsString('>'.__('reservation_ground_ui.loss').'<', $html);
    }

    public function test_invalid_input_rerenders_422_with_values_and_key_and_never_saves(): void
    {
        $this->signIn();
        $key = $this->formKey();
        $response = $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($key, ['destination_location' => '', 'attachments' => [$this->upload('x.pdf', 'png')]]))
            ->assertStatus(422);
        $html = $response->getContent();
        $this->assertStringContainsString('value="'.$key.'"', $html);
        $this->assertStringContainsString(self::PASSENGER, $html);
        $this->assertStringContainsString('id="ground-error-summary"', $html);
        $this->assertStringContainsString(__('reservation_ground_ui.files_reselect'), $html);
        // Input never moves into the query string or a redirect after a failed POST.
        $this->assertNull($response->headers->get('Location'));
        $this->assertStringContainsString('action="'.route('staff.reservation-ground.store', ['lang' => 'ar']).'"', $html);
        $this->assertSame([0, 0, '1'], [$this->database->table('ground_transport_orders')->count(), count(Storage::disk(TicketPendingUploads::DISK)->allFiles()),
            (string) $this->database->table('ground_sequences')->value('next_value')]);
        $this->assertSessionsFreeOf(self::PASSENGER);

        foreach ([['public_id' => 'GRD-2026-000009'], ['pnr' => 'AB12CD'], ['adult_count' => '1'], ['supplier_id' => (string) ($this->supplier + 99)],
            ['reminder_offset_hours' => '6'], ['trip_datetime' => '2026-02-30T10:00'], ['origin_location' => 'دهوك']] as $override) {
            $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($key, $override))->assertStatus(422)->assertSee('ground-error-summary', false)
                ->assertSee('value="'.$key.'"', false);
        }
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($key, ['stray' => $this->upload()]))->assertStatus(422);
        $this->assertSame(0, $this->database->table('ground_transport_orders')->count());
    }

    public function test_route_text_is_not_capped_at_190_characters(): void
    {
        $this->signIn();
        $long = str_repeat('طريق ', 80);
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($this->formKey(), ['origin_location' => $long]))->assertStatus(303);
        $this->assertSame(trim($long), $this->order()->origin_location);
    }

    public function test_missing_finance_recipients_is_a_form_error_that_keeps_the_draft(): void
    {
        $this->signIn('department_head', 'RESERVATIONS', false);
        $key = $this->formKey();
        $html = $this->httpRequest('/staff/reservations/ground?lang=en', $this->fields($key))->assertStatus(422)->getContent();
        $this->assertStringContainsString(e(__('finance_recipients.ground_missing')), $html);
        $this->assertStringContainsString('id="ground-error-summary"', $html);
        $this->assertStringContainsString('value="'.$key.'"', $html);
        $this->assertStringContainsString(self::PASSENGER, $html);
        $this->assertSame(0, $this->database->table('ground_transport_orders')->count());
    }

    public function test_repeated_native_batches_drop_empty_controls_and_cap_at_ten(): void
    {
        $this->signIn();
        $empty = new UploadedFile($this->upload()->getRealPath(), '', null, UPLOAD_ERR_NO_FILE, true);
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($this->formKey(), ['attachments' => [$empty, $this->upload('b.pdf', 'pdf'), $this->upload('c.png')]]))
            ->assertStatus(303);
        $this->assertSame(['b.pdf', 'c.png'], $this->database->table('reservation_attachments')->orderBy('id')->pluck('original_name')->all());
        // Only empty controls are an empty, valid file list.
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($this->formKey(), ['attachments' => [$empty]]))->assertStatus(303);
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($this->formKey(), ['attachments' => array_map(fn () => $this->upload(), range(1, 11))]))->assertStatus(422);
        $this->assertSame(2, $this->database->table('ground_transport_orders')->count());
    }

    public function test_storage_failure_is_an_honest_503_that_keeps_the_key(): void
    {
        $this->signIn();
        $key = $this->formKey();
        file_put_contents($this->files.'/blocker', 'x');
        config()->set('filesystems.disks.reservation_attachments.root', $this->files.'/blocker/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
        $html = $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($key, ['attachments' => [$this->upload()]]))->assertStatus(503)->getContent();
        $this->assertStringContainsString(__('reservation_ground_ui.uncertain'), $html);
        $this->assertStringContainsString('value="'.$key.'"', $html);
        $this->assertStringContainsString(self::PASSENGER, $html);
        $this->assertStringNotContainsString('blocker', $html);
        $this->assertSame(0, $this->database->table('ground_transport_orders')->count());
    }

    public function test_same_key_with_changed_data_is_a_conflict(): void
    {
        $this->signIn();
        $key = $this->formKey();
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($key))->assertStatus(303);
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($key, ['passenger_name' => 'آخر']))
            ->assertStatus(422)->assertSee(__('reservation_ground_ui.key_problem'));
        $this->assertSame(1, $this->database->table('ground_transport_orders')->count());
    }

    public function test_employee_reads_only_own_orders_and_head_reads_department_only(): void
    {
        $this->signIn();
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($this->formKey()))->assertStatus(303);
        $order = $this->order();
        $other = $this->database->table('users')->where('id', '<>', $this->staff['id'])->value('id');
        $this->database->table('ground_transport_orders')->where('id', $order->id)->update(['creator_user_id' => $other]);
        $this->httpRequest('/staff/reservations/ground/'.$order->public_id.'?lang=ar')->assertNotFound();
        $this->assertStringNotContainsString($order->public_id, $this->httpRequest('/staff/reservations/ground?lang=ar')->getContent());
        $this->httpRequest('/staff/reservations/ground/GRD-2026-999999?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/reservations/ground/TKT-2026-000001?lang=ar')->assertNotFound();
    }

    public function test_head_reads_another_creator_but_not_a_foreign_department(): void
    {
        $this->signIn('department_head');
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($this->formKey()))->assertStatus(303);
        $order = $this->order();
        $other = $this->database->table('users')->where('id', '<>', $this->staff['id'])->value('id');
        $this->database->table('ground_transport_orders')->where('id', $order->id)->update(['creator_user_id' => $other]);
        $this->httpRequest('/staff/reservations/ground/'.$order->public_id.'?lang=ar')->assertOk()->assertSee(self::PASSENGER);
        $this->httpRequest('/staff/reservations/ground?lang=ar')->assertOk()->assertSee($order->public_id);

        $foreign = app(Departments::class)->createForOwner($this->session, ['code' => 'OTHER', 'name_ar' => 'قسم آخر', 'name_en' => 'Other', 'display_order' => 2]);
        $this->database->table('ground_transport_orders')->where('id', $order->id)->update(['department_id' => $foreign]);
        $this->httpRequest('/staff/reservations/ground/'.$order->public_id.'?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/reservations/ground?lang=ar')->assertOk()->assertDontSee($order->public_id);
    }

    public function test_other_department_is_forbidden_and_logged_out_is_redirected(): void
    {
        $this->signIn('employee', 'VISA');
        $this->httpRequest('/staff/reservations/ground?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/reservations/ground/create?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/reservations/ground/options?lang=ar&q=مورد')->assertForbidden();
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields('a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6'))->assertForbidden();
        $this->assertSame(0, $this->database->table('ground_transport_orders')->count());
        $this->httpRequest('/staff/logout', []);
        $this->httpRequest('/staff/reservations/ground?lang=ar')->assertRedirect();
        $this->httpRequest('/staff/reservations/ground/options?lang=ar')->assertRedirect();
    }

    public function test_search_filters_dates_and_pagination_are_bounded_scoped_and_kept(): void
    {
        $this->signIn();
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($this->formKey()))->assertStatus(303);
        $real = $this->order()->public_id;
        $this->seedOrders(26);
        $first = $this->httpRequest('/staff/reservations/ground?lang=en&currency=IQD')->assertOk()->getContent();
        $second = $this->httpRequest('/staff/reservations/ground?lang=en&currency=IQD&page=2')->assertOk()->getContent();
        preg_match_all('/GRD-[0-9]{4}-5[0-9]{5}/', $first, $one);
        preg_match_all('/GRD-[0-9]{4}-5[0-9]{5}/', $second, $two);
        $ids = [...array_unique($one[0]), ...array_unique($two[0])];
        $this->assertSame([25, 26], [count(array_unique($one[0])), count(array_unique($ids))]);
        // Newest first with the id tie-break: the highest seeded number leads.
        $this->assertStringEndsWith('500026', $one[0][0]);
        // The one-time creation banner may still name the real order; it must be absent from the filtered rows themselves.
        $this->assertSame(1, preg_match('/<tbody>(.*?)<\/tbody>/s', $first, $rows));
        $this->assertStringNotContainsString($real, $rows[1]);
        // Page links keep the filter and language.
        $this->assertStringContainsString('currency=IQD', $first);
        $this->assertMatchesRegularExpression('/href="[^"]*lang=en[^"]*page=2/', html_entity_decode($first));

        foreach (['q='.urlencode('مطار') => true, 'q='.urlencode('دهوك') => true, 'q='.urlencode('زبون النقل') => true, 'q='.urlencode(self::PASSENGER) => true, 'q='.$real => true,
            'q=nothing' => false, 'payment=cash_payment' => true, 'payment=installment' => false, 'customer=agent_representative' => false,
            'trip_from=2026-11-01&trip_to=2026-11-01' => true, 'trip_from=2026-11-02' => false, 'trip_to=2026-10-31' => false,
            // Boundary dates include every seeded IQD order too; narrow to USD so the real order is not merely on page 2.
            'trip_from=1000-01-01&currency=USD' => true, 'trip_to=9999-12-31&currency=USD' => true, 'currency=USD' => true] as $query => $found) {
            $html = $this->httpRequest('/staff/reservations/ground?lang=ar&'.$query)->assertOk()->getContent();
            $this->assertSame($found, str_contains($html, $real), $query);
        }
        foreach (['q='.str_repeat('a', 101) => 'search_invalid', 'q[]=x' => 'search_invalid', 'currency=XXX' => 'filter_invalid', 'payment[]=cash_payment' => 'filter_invalid',
            'trip_from=2026-02-30' => 'date_invalid', 'trip_from=2026-11-02&trip_to=2026-11-01' => 'date_order', 'q=%27%20OR%201=1--' => null] as $query => $message) {
            $html = $this->httpRequest('/staff/reservations/ground?lang=en&'.$query)->assertOk()->getContent();
            if ($message !== null) {
                $this->assertStringContainsString(e(__('reservation_ground_ui.'.$message, ['max' => 100])), $html, $query);
            }
            $this->assertStringNotContainsStringIgnoringCase('sqlstate', $html);
            $this->assertStringNotContainsString('Stack trace', $html);
        }
    }

    public function test_supplier_lookup_reuses_active_suppliers_25_per_page(): void
    {
        $this->signIn();
        foreach (range(1, 30) as $number) {
            $name = 'Paging supplier '.str_pad((string) $number, 2, '0', STR_PAD_LEFT);
            $this->database->table('reservation_suppliers')->insert(['name_ar' => $name, 'name_en' => $name, 'normalized_name' => mb_strtolower($name),
                'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        }
        $this->httpRequest('/staff/reservations/ground/options?lang=en')->assertOk()->assertJsonPath('total', 31)->assertJsonCount(25, 'items');
        $this->httpRequest('/staff/reservations/ground/options?lang=en&q=Paging&page=2')->assertOk()->assertJsonPath('page', 2)->assertJsonCount(5, 'items');
        $this->httpRequest('/staff/reservations/ground/options?lang=ar&q=م')->assertOk()->assertJsonPath('short', true);
        $this->httpRequest('/staff/reservations/ground/options?lang=ar&page=x')->assertStatus(422);
        $this->httpRequest('/staff/reservations/ground/options?lang=ar&q='.str_repeat('a', 101))->assertStatus(422);
        // Without JavaScript the same page lists suppliers with GET and keeps the chosen one and the language.
        $html = $this->httpRequest('/staff/reservations/ground/create?lang=en&q=Paging&supplier_id='.$this->supplier)->assertOk()->getContent();
        $this->assertStringContainsString('Paging supplier 01', $html);
        $this->assertStringContainsString('<option value="'.$this->supplier.'" selected>', $html);
        $this->database->table('reservation_suppliers')->where('id', $this->supplier)->update(['status' => 'inactive']);
        $this->httpRequest('/staff/reservations/ground/create?lang=en&supplier_id='.$this->supplier)->assertOk()->assertSee(__('reservation_ground_ui.supplier_dropped', [], 'en'));
    }

    public function test_owner_reads_ground_through_owner_routes_only_and_cannot_create(): void
    {
        $this->signIn();
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields($this->formKey()))->assertStatus(303);
        $order = $this->order();
        $this->httpRequest('/staff/logout', []);
        $this->signInHttp();

        $this->httpRequest('/owner/workspace/reservations?lang=ar')->assertOk()->assertSee(route('owner.reservation-ground.index', ['lang' => 'ar']), false)
            // The reservations workspace keeps searching tickets; only the ground screens switch the destination.
            ->assertSee('class="workspace-request-search" method="get" action="'.route('owner.reservation-tickets.index').'"', false);
        $this->httpRequest('/owner/workspace/transport?lang=ar')->assertOk()->assertSee(route('owner.reservation-ground.index', ['lang' => 'ar']), false)
            ->assertDontSee(e(__('owner_workspace.unconnected')), false);
        $this->httpRequest('/owner/reservations/tickets?lang=ar')->assertOk()
            ->assertSee('class="workspace-request-search" method="get" action="'.route('owner.reservation-tickets.index').'"', false);
        $list = $this->httpRequest('/owner/reservations/ground?lang=ar')->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('class="workspace-request-search" method="get" action="'.route('owner.reservation-ground.index').'"', false)->getContent();
        $this->assertStringContainsString($order->public_id, $list);
        $this->assertStringNotContainsString(route('staff.reservation-ground.create'), $list);
        $this->assertStringContainsString(route('owner.reservation-ground.show', ['publicId' => $order->public_id, 'lang' => 'ar']), $list);
        $this->assertStringContainsString($order->public_id, $this->httpRequest('/owner/reservations/ground?lang=ar&q='.urlencode(self::PASSENGER))->getContent());

        $detail = $this->httpRequest('/owner/reservations/ground/'.$order->public_id.'?lang=ar')->assertOk()->assertSee(self::PASSENGER)->getContent();
        $this->assertStringNotContainsString('<form class="ticket-form', $detail);
        $this->assertStringNotContainsString('finance@example.test', $detail);
        $noticeId = $this->database->table('finance_notifications')->where('ground_transport_order_id', $order->id)->value('id');
        $this->assertStringContainsString(route('owner.finance-delivery.show', ['id' => $noticeId, 'lang' => 'ar']), $detail);
        $this->httpRequest('/owner/reservations/ground/GRD-2026-999999?lang=ar')->assertNotFound();

        $this->httpRequest('/owner/reservations/ground/create?lang=ar')->assertNotFound();
        // Unmatched routes do not start a session: reload a real authenticated page so the next POST uses its CSRF token.
        $this->httpRequest('/owner/reservations/ground?lang=ar')->assertOk();
        $this->httpRequest('/owner/reservations/ground?lang=ar', $this->fields(bin2hex(random_bytes(16))))->assertStatus(405);
        // The Owner session never opens the staff create screen or posts a staff order.
        $this->httpRequest('/owner/reservations/ground?lang=ar')->assertOk();
        $this->httpRequest('/staff/reservations/ground/create?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/staff/reservations/ground?lang=ar', $this->fields(bin2hex(random_bytes(16))))->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame(1, $this->database->table('ground_transport_orders')->count());
    }

    public function test_staff_ticket_toolbar_destination_is_unchanged_outside_ground(): void
    {
        $this->signIn();
        $this->httpRequest('/staff/reservations/tickets?lang=ar')->assertOk()
            ->assertSee('class="workspace-request-search" method="get" action="'.route('staff.reservation-tickets.index').'"', false)
            ->assertSee(route('staff.reservation-ground.index', ['lang' => 'ar']), false);
        $this->httpRequest('/staff/reservations/ground?lang=ar')->assertOk()
            ->assertSee('class="workspace-request-search" method="get" action="'.route('staff.reservation-ground.index').'"', false)
            ->assertSee(__('reservation_ground_ui.search_label'));
    }
}
