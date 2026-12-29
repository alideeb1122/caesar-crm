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

/** Real routes, staff session, CSRF, uploads and MariaDB for the S-04-U2 ticket screens. */
class TicketRequestHttpTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_attachments', 'ticket_fare_lines', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private const PASSENGER = 'مسافر سري';

    private string $files;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-ticket-http-'.bin2hex(random_bytes(8));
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
            $this->database->table('audit_events')->where('event_type', 'reservation_supplier.created')->delete();
            foreach (self::TABLES as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->table('ticket_sequences')->where('id', 1)->update(['next_value' => 1]);
        }
        Storage::forgetDisk(TicketPendingUploads::DISK);
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    private function signIn(string $role = 'employee', string $code = 'RESERVATIONS'): void
    {
        $this->activeStaff($role);
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => $code]);
        // D-087: ticket creation freezes a finance notice, so the department needs an effective request recipient first.
        $this->database->table('finance_routes')->insert([
            'department_id' => $this->staff['department'], 'event_type' => 'request', 'email_address' => 'finance@example.test',
            'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
        ]);
        $this->supplier = (int) $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد الطيران', 'name_en' => 'Sky Air', 'normalized_name' => 'مورد الطيران',
            'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function upload(string $name = 'ticket.png', string $type = 'png'): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, TicketPendingUploadsTest::bytes($type));

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }

    private function formKey(): string
    {
        $html = $this->httpRequest('/staff/reservations/tickets/create?lang=ar')->assertOk()->getContent();
        // A new form starts with one adult and no children or infants.
        foreach (['adult-count' => '1', 'child-count' => '0', 'infant-count' => '0'] as $id => $value) {
            $this->assertMatchesRegularExpression('/id="ticket-'.$id.'" name="[a-z_]+"\s+value="'.$value.'"/', $html);
        }
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));

        return $match[1];
    }

    private function fields(string $key, array $overrides = []): array
    {
        return array_replace([
            'idempotency_key' => $key, 'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'syria', 'cash_method' => 'cash',
            'customer_type' => 'cash_customer', 'customer_name' => 'زبون', 'agent_rep_name' => '', 'passenger_name' => self::PASSENGER, 'pnr' => 'AB12CD',
            'supplier_id' => (string) $this->supplier, 'currency' => 'USD', 'flight_datetime' => '2026-11-01T14:30', 'notes' => '',
            'fare_mode' => 'per_category', 'adult_count' => '2', 'child_count' => '0', 'infant_count' => '1',
            'total_sale_amount' => '', 'total_cost_amount' => '', 'adult_unit_sale_amount' => '100', 'adult_unit_cost_amount' => '80',
            'child_unit_sale_amount' => '', 'child_unit_cost_amount' => '', 'infant_unit_sale_amount' => '10', 'infant_unit_cost_amount' => '5',
            'refund_to_customer' => '', 'refund_from_supplier' => '', 'attachments' => [$this->upload(), $this->upload('ticket.pdf', 'pdf')],
        ], $overrides);
    }

    private function assertSessionsFreeOf(string ...$values): void
    {
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            foreach ($values as $value) {
                $this->assertStringNotContainsString($value, file_get_contents($file));
            }
        }
    }

    public function test_employee_creates_a_ticket_and_sees_an_honest_detail_and_list(): void
    {
        $this->signIn();
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee(route('staff.reservation-tickets.create', ['lang' => 'ar']), false)
            ->assertSee('class="workspace-request-search" method="get" action="'.route('staff.reservation-tickets.index').'"', false)
            ->assertSee(__('reservation_ticket_ui.search_label'));
        $key = $this->formKey();
        $response = $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($key));
        $publicId = $this->database->table('air_tickets')->sole()->public_id;
        $response->assertStatus(303)->assertRedirect(route('staff.reservation-tickets.show', ['publicId' => $publicId, 'lang' => 'ar']));
        $this->assertSame(2, $this->database->table('reservation_attachments')->where('scan_status', 'pending_scan')->count());
        $this->assertSessionsFreeOf(self::PASSENGER, 'AB12CD');

        // A refresh/retry of the same submission replays without a duplicate ticket or file copy.
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($key))->assertStatus(303);
        $this->assertSame([1, 2, 2], [$this->database->table('air_tickets')->count(), $this->database->table('reservation_attachments')->count(), count(Storage::disk(TicketPendingUploads::DISK)->allFiles())]);

        $detail = $this->httpRequest('/staff/reservations/tickets/'.$publicId.'?lang=ar')->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertSee(self::PASSENGER);
        $this->assertStringContainsString('no-store', $detail->headers->get('Cache-Control'));
        $html = $detail->getContent();
        foreach (['200.000 USD', '160.000 USD', '210.000 USD', '165.000 USD', '45.000 USD', '2026-11-01 14:30', 'ticket.pdf', __('reservation_ticket_ui.file_pending')] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $file = $this->database->table('reservation_attachments')->first();
        $this->assertStringNotContainsString($file->storage_key, $html);
        $this->assertStringNotContainsString($file->sha256, $html);
        $this->assertStringNotContainsString('/files/', $html);

        $list = $this->httpRequest('/staff/reservations/tickets?lang=ar&q=AB12')->assertOk()->getContent();
        $this->assertStringContainsString($publicId, $list);
        $this->assertStringNotContainsString($publicId, $this->httpRequest('/staff/reservations/tickets?lang=ar&q=nothing')->assertOk()->getContent());
        $this->assertStringNotContainsString($publicId, $this->httpRequest('/staff/reservations/tickets?lang=ar&operation=split')->assertOk()->getContent());
    }

    public function test_refund_detail_shows_refund_amounts_and_result(): void
    {
        $this->signIn('department_head');
        $fields = $this->fields($this->formKey(), ['operation_type' => 'full_refund', 'payment_status' => 'installment', 'refund_to_customer' => '300', 'refund_from_supplier' => '250.5']);
        $this->httpRequest('/staff/reservations/tickets?lang=en', $fields)->assertStatus(303);
        $ticket = $this->database->table('air_tickets')->sole();
        $this->assertSame([null, '0.000', '300.000', '250.500'], [$ticket->cash_location, $ticket->total_sale_amount, $ticket->refund_to_customer, $ticket->refund_from_supplier]);
        $html = $this->httpRequest('/staff/reservations/tickets/'.$ticket->public_id.'?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString('-49.500 USD', $html);
        $this->assertStringContainsString(__('reservation_ticket_ui.loss'), $html);
    }

    public function test_invalid_input_rerenders_422_with_values_key_and_no_rows_files_or_session_copy(): void
    {
        $this->signIn();
        $key = $this->formKey();
        $html = $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($key, ['pnr' => '', 'attachments' => [$this->upload('x.pdf', 'png')]]))
            ->assertStatus(422)->getContent();
        $this->assertStringContainsString('value="'.$key.'"', $html);
        $this->assertStringContainsString(self::PASSENGER, $html);
        $this->assertStringContainsString('id="ticket-error-summary"', $html);
        $this->assertStringContainsString(__('reservation_ticket_ui.files_reselect'), $html);
        $this->assertSame([0, 0, '1'], [$this->database->table('air_tickets')->count(), count(Storage::disk(TicketPendingUploads::DISK)->allFiles()),
            (string) $this->database->table('ticket_sequences')->value('next_value')]);
        $this->assertSessionsFreeOf(self::PASSENGER);

        $this->httpRequest('/staff/reservations/tickets?lang=ar', array_diff_key($this->fields($key), ['attachments' => true]))->assertStatus(422);
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($key, ['public_id' => 'TKT-2026-000009']))->assertStatus(422)->assertSee('ticket-error-summary', false);
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($key, ['supplier_id' => (string) ($this->supplier + 99)]))->assertStatus(422);
        $this->assertSame(0, $this->database->table('air_tickets')->count());
    }

    public function test_repeated_native_batches_drop_only_empty_controls_and_keep_order(): void
    {
        $this->signIn();
        $empty = new UploadedFile($this->upload()->getRealPath(), '', null, UPLOAD_ERR_NO_FILE, true);
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($this->formKey(), ['attachments' => [$empty, $this->upload('b.pdf', 'pdf'), $this->upload('c.png')]]))
            ->assertStatus(303);
        $this->assertSame(['b.pdf', 'c.png'], $this->database->table('reservation_attachments')->orderBy('id')->pluck('original_name')->all());

        $html = $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($this->formKey(), ['attachments' => [$empty]]))->assertStatus(422)->getContent();
        $this->assertStringContainsString(__('reservation_ticket.files_count', ['max' => 10]), $html);
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($this->formKey(), ['attachments' => array_map(fn () => $this->upload(), range(1, 11))]))->assertStatus(422);
        $this->assertSame(1, $this->database->table('air_tickets')->count());
    }

    public function test_same_key_with_changed_file_is_a_conflict(): void
    {
        $this->signIn();
        $key = $this->formKey();
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($key))->assertStatus(303);
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($key, ['attachments' => [$this->upload('other.png')]]))
            ->assertStatus(422)->assertSee(__('reservation_ticket_ui.key_problem'));
        $this->assertSame(1, $this->database->table('air_tickets')->count());
    }

    public function test_storage_failure_is_an_honest_503_that_keeps_the_key(): void
    {
        $this->signIn();
        $key = $this->formKey();
        file_put_contents($this->files.'/blocker', 'x');
        config()->set('filesystems.disks.reservation_attachments.root', $this->files.'/blocker/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
        $html = $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($key))->assertStatus(503)->getContent();
        $this->assertStringContainsString(__('reservation_ticket_ui.uncertain'), $html);
        $this->assertStringContainsString('value="'.$key.'"', $html);
        $this->assertStringNotContainsString('blocker', $html);
        $this->assertSame(0, $this->database->table('air_tickets')->count());
    }

    public function test_employee_cannot_read_another_creator_or_missing_ticket(): void
    {
        $this->signIn();
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($this->formKey()))->assertStatus(303);
        $ticket = $this->database->table('air_tickets')->sole();
        $this->database->table('air_tickets')->where('id', $ticket->id)->update(['creator_user_id' => $this->database->table('users')->where('id', '<>', $this->staff['id'])->value('id')]);
        $this->httpRequest('/staff/reservations/tickets/'.$ticket->public_id.'?lang=ar')->assertNotFound();
        $this->assertStringNotContainsString($ticket->public_id, $this->httpRequest('/staff/reservations/tickets?lang=ar')->getContent());
        $this->httpRequest('/staff/reservations/tickets/TKT-2026-999999?lang=ar')->assertNotFound();
    }

    public function test_other_department_is_forbidden_and_logged_out_is_redirected(): void
    {
        $this->signIn('employee', 'VISA');
        $this->httpRequest('/staff/reservations/tickets?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/reservations/tickets/create?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/reservations/tickets/options?lang=ar&q=مورد')->assertForbidden();
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields('a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6'))->assertForbidden();
        $this->httpRequest('/staff/reservations/suppliers?lang=ar', ['name_ar' => 'مورد جديد'])->assertForbidden();
        $this->assertSame(1, $this->database->table('reservation_suppliers')->count());
        $this->httpRequest('/staff/logout', []);
        $this->httpRequest('/staff/reservations/tickets?lang=ar')->assertRedirect();
    }

    public function test_head_reads_another_creator_in_own_department_but_not_foreign_department(): void
    {
        $this->signIn('department_head');
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($this->formKey()))->assertStatus(303);
        $ticket = $this->database->table('air_tickets')->sole();
        // The fixture changes ownership only; the head's current department, role and session remain unchanged.
        $otherUser = $this->database->table('users')->where('id', '<>', $this->staff['id'])->value('id');
        $this->database->table('air_tickets')->where('id', $ticket->id)->update(['creator_user_id' => $otherUser]);
        $this->httpRequest('/staff/reservations/tickets/'.$ticket->public_id.'?lang=ar')->assertOk()->assertSee(self::PASSENGER);
        $this->httpRequest('/staff/reservations/tickets?lang=ar')->assertOk()->assertSee($ticket->public_id);

        $foreign = app(Departments::class)->createForOwner($this->session, ['code' => 'OTHER', 'name_ar' => 'قسم آخر', 'name_en' => 'Other', 'display_order' => 2]);
        $this->database->table('air_tickets')->where('id', $ticket->id)->update(['department_id' => $foreign]);
        $this->httpRequest('/staff/reservations/tickets/'.$ticket->public_id.'?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/reservations/tickets?lang=ar')->assertOk()->assertDontSee($ticket->public_id);
    }

    public function test_supplier_search_reaches_all_pages_without_duplicates(): void
    {
        $this->signIn();
        foreach (range(1, 30) as $number) {
            $name = 'Paging supplier '.str_pad((string) $number, 2, '0', STR_PAD_LEFT);
            $this->database->table('reservation_suppliers')->insert(['name_ar' => $name, 'name_en' => $name, 'normalized_name' => mb_strtolower($name),
                'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        }
        $url = '/staff/reservations/tickets/options?lang=en&q=Paging';
        $first = $this->httpRequest($url.'&page=1')->assertOk()->assertJsonPath('total', 30)->assertJsonPath('last_page', 2)->json('items');
        $second = $this->httpRequest($url.'&page=2')->assertOk()->assertJsonPath('page', 2)->json('items');
        $this->assertCount(25, $first);
        $this->assertCount(5, $second);
        $this->assertCount(30, array_unique(array_column([...$first, ...$second], 'id')));
    }

    public function test_supplier_lookup_is_bounded_and_head_alone_adds_suppliers(): void
    {
        $this->signIn();
        $this->httpRequest('/staff/reservations/tickets/options?lang=ar&q=Sky')->assertOk()->assertJsonPath('items.0.id', $this->supplier)->assertJsonPath('total', 1);
        $this->httpRequest('/staff/reservations/tickets/options?lang=ar&q=م')->assertOk()->assertJsonPath('short', true);
        $this->httpRequest('/staff/reservations/tickets/options?lang=ar&q=%25')->assertOk()->assertJsonPath('total', 0);
        $this->httpRequest('/staff/reservations/tickets/options?lang=ar&page=x')->assertStatus(422);
        $this->httpRequest('/staff/reservations/tickets/options?lang=ar&q='.str_repeat('a', 101))->assertStatus(422);
        $this->database->table('reservation_suppliers')->update(['status' => 'inactive']);
        $this->httpRequest('/staff/reservations/tickets/options?lang=ar')->assertOk()->assertJsonPath('total', 0);
        $this->httpRequest('/staff/reservations/suppliers?lang=ar', ['name_ar' => 'مورد'])->assertForbidden();
        $this->httpRequest('/staff/reservations/suppliers?lang=ar')->assertOk()->assertSee(__('reservation_ticket_ui.suppliers_employee_help'));
    }

    public function test_head_adds_unique_supplier_and_lists_department_tickets(): void
    {
        $this->signIn('department_head');
        $this->httpRequest('/staff/reservations/suppliers?lang=ar', ['name_ar' => '  طيران   الشام ', 'name_en' => 'Sham Air'])->assertStatus(303);
        $row = $this->database->table('reservation_suppliers')->where('name_en', 'Sham Air')->sole();
        $this->assertSame(['طيران الشام', 'طيران الشام', 'active'], [$row->name_ar, $row->normalized_name, $row->status]);
        $this->httpRequest('/staff/reservations/suppliers?lang=ar', ['name_ar' => 'طيران الشام'])->assertStatus(422)->assertSee(__('reservation_ticket_ui.supplier_duplicate'));
        $this->httpRequest('/staff/reservations/suppliers?lang=ar', ['name_ar' => 'x', 'status' => 'inactive'])->assertStatus(422);
        // 190 accepted characters that NFKC expands far beyond the 190-character key, and an invisible filler, are field errors.
        $this->httpRequest('/staff/reservations/suppliers?lang=ar', ['name_ar' => str_repeat("\u{FDFA}", 190)])->assertStatus(422)->assertSee(__('reservation_ticket_ui.supplier_name_normalized'));
        // Laravel trims invisible fillers at input edges before the controller; put it inside to exercise refusal.
        $this->httpRequest('/staff/reservations/suppliers?lang=ar', ['name_ar' => "مور\u{3164}د"])->assertStatus(422);
        $this->httpRequest('/staff/reservations/suppliers?lang=ar', ['name_ar' => "مورد\u{200C}ي"])->assertStatus(303);
        $this->assertSame(2, $this->database->table('audit_events')->where('event_type', 'reservation_supplier.created')->count());
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($this->formKey()))->assertStatus(303);
        $this->assertStringContainsString($this->database->table('air_tickets')->value('public_id'), $this->httpRequest('/staff/reservations/tickets?lang=ar')->assertOk()->getContent());
    }

    public function test_employee_sees_finance_waiting_but_cannot_read_addresses_or_retry(): void
    {
        $this->signIn();
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($this->formKey()))->assertStatus(303);
        $ticket = $this->database->table('air_tickets')->sole();
        $notice = $this->database->table('finance_notifications')->sole();
        $this->httpRequest('/staff/reservations/tickets/'.$ticket->public_id.'?lang=ar')->assertOk()
            ->assertSee('data-ticket-finance-status="waiting_files"', false)->assertDontSee('finance@example.test');
        $this->httpRequest('/staff/finance/recipients?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/finance/delivery?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/finance/delivery/'.$notice->id.'?lang=ar')->assertForbidden();
    }

    public function test_reservations_head_can_follow_finance_but_not_a_foreign_notice(): void
    {
        $this->signIn('department_head');
        $this->httpRequest('/staff/finance/recipients?lang=ar')->assertOk()->assertSee('finance@example.test');
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($this->formKey()))->assertStatus(303);
        $notice = $this->database->table('finance_notifications')->sole();
        $this->httpRequest('/staff/finance/delivery/'.$notice->id.'?lang=ar')->assertOk()->assertSee('finance@example.test');
        $foreign = app(Departments::class)->createForOwner($this->session, ['code' => 'OTHER', 'name_ar' => 'قسم آخر', 'name_en' => 'Other', 'display_order' => 2]);
        $this->database->table('finance_notifications')->where('id', $notice->id)->update(['department_id' => $foreign]);
        $this->httpRequest('/staff/finance/delivery/'.$notice->id.'?lang=ar')->assertNotFound();
    }
}
