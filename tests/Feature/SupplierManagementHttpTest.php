<?php

namespace Tests\Feature;

use App\Organization\Departments;
use App\Reservations\TicketPendingUploads;
use App\Reservations\TicketSuppliers;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/** S-08-B through real routes, staff sessions, CSRF and MariaDB: supplier management pages and the one-field ticket chooser. */
#[RequiresPhpExtension('intl')]
class SupplierManagementHttpTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_attachments', 'ticket_fare_lines',
        'reservation_revisions', 'air_tickets', 'command_attempts', 'reservation_suppliers', 'visa_suppliers'];

    private string $files;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-supplier-http-'.bin2hex(random_bytes(8));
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
            $this->database->table('audit_events')->where('subject_type', 'reservation_supplier')->delete();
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

    private function signIn(string $role, string $code = 'RESERVATIONS'): void
    {
        $this->activeStaff($role);
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل القسم']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => $code]);
        $this->database->table('finance_routes')->insert([
            'department_id' => $this->staff['department'], 'event_type' => 'request', 'email_address' => 'finance@example.test',
            'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
        ]);
        $this->supplier = $this->supplierRow('مورد الطيران', 'Sky Air');
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function supplierRow(string $nameAr, ?string $nameEn = null, string $status = 'active'): int
    {
        return (int) $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => $nameAr, 'name_en' => $nameEn, 'normalized_name' => mb_strtolower($nameAr),
            'status' => $status, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    private function upload(string $name = 'ticket.png', string $type = 'png'): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, TicketPendingUploadsTest::bytes($type));

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }

    private function formKey(string $query = ''): string
    {
        $html = $this->httpRequest('/staff/reservations/tickets/create?lang=ar'.$query)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));

        return $match[1];
    }

    private function fields(string $key, array $overrides = []): array
    {
        return array_replace([
            'idempotency_key' => $key, 'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'syria', 'cash_method' => 'cash',
            'customer_type' => 'cash_customer', 'customer_name' => 'زبون', 'agent_rep_name' => '', 'passenger_name' => 'مسافر', 'pnr' => 'AB12CD',
            'supplier_id' => (string) $this->supplier, 'currency' => 'USD', 'flight_datetime' => '2026-11-01T14:30', 'notes' => '',
            'fare_mode' => 'per_category', 'adult_count' => '1', 'child_count' => '0', 'infant_count' => '0',
            'total_sale_amount' => '', 'total_cost_amount' => '', 'adult_unit_sale_amount' => '100', 'adult_unit_cost_amount' => '80',
            'child_unit_sale_amount' => '', 'child_unit_cost_amount' => '', 'infant_unit_sale_amount' => '', 'infant_unit_cost_amount' => '',
            'refund_to_customer' => '', 'refund_from_supplier' => '', 'attachments' => [$this->upload()],
        ], $overrides);
    }

    private function statusUrl(int $id, string $query = ''): string
    {
        return '/staff/reservations/suppliers/'.$id.'/status?lang=ar'.$query;
    }

    private function deleteUrl(int $id): string
    {
        return '/staff/reservations/suppliers/'.$id.'/delete?lang=ar';
    }

    public function test_head_disables_a_used_supplier_and_is_refused_its_delete_while_history_keeps_its_name(): void
    {
        $this->signIn('department_head');
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($this->formKey()))->assertStatus(303);
        $ticket = $this->database->table('air_tickets')->sole();

        $page = $this->httpRequest('/staff/reservations/suppliers?lang=ar')->assertOk();
        $page->assertSee('action="'.route('staff.reservation-suppliers.status', ['id' => $this->supplier, 'lang' => 'ar']).'"', false)
            ->assertSee('action="'.route('staff.reservation-suppliers.delete', ['id' => $this->supplier, 'lang' => 'ar']).'"', false)
            ->assertSee('name="confirm" value="1"', false)->assertSee(__('supplier_feedback.manage_help'));

        $refused = $this->httpRequest($this->deleteUrl($this->supplier), ['confirm' => '1'])->assertStatus(422)->assertSee(__('supplier_feedback.delete_used'));
        $this->assertStringNotContainsStringIgnoringCase('sqlstate', $refused->getContent());
        $this->assertTrue($this->database->table('reservation_suppliers')->where('id', $this->supplier)->exists());

        // Disable keeps the page context, is audited once, and a repeat is a reported no-op.
        $this->httpRequest($this->statusUrl($this->supplier, '&status=active&q=Sky'), ['status' => 'inactive'])->assertStatus(303)
            ->assertRedirect(route('staff.reservation-suppliers.index', ['lang' => 'ar', 'q' => 'Sky', 'status' => 'active']));
        $this->httpRequest($this->statusUrl($this->supplier), ['status' => 'inactive'])->assertStatus(303);
        $this->httpRequest('/staff/reservations/suppliers?lang=ar')->assertOk()->assertSee(__('supplier_feedback.unchanged'));
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', TicketSuppliers::STATUS_EVENT)->count());
        $this->httpRequest('/staff/reservations/tickets/options?lang=ar&q=Sky')->assertOk()->assertJsonPath('total', 0);
        $this->httpRequest('/staff/reservations/suppliers?lang=ar&status=inactive')->assertOk()->assertSee('مورد الطيران')->assertSee(__('supplier_feedback.reactivate'));
        $this->httpRequest('/staff/reservations/tickets/'.$ticket->public_id.'?lang=ar')->assertOk()->assertSee('مورد الطيران');
        $this->httpRequest($this->statusUrl($this->supplier), ['status' => 'bogus'])->assertStatus(422)->assertSee(__('supplier_feedback.status_invalid'));

        // A supplier replaced by a correction is named only in the frozen revision snapshot, and is still never deleted.
        $replaced = $this->supplierRow('مورد سابق');
        $this->database->table('reservation_revisions')->insert([
            'air_ticket_id' => $ticket->id, 'command_id' => $this->database->table('command_attempts')->sole()->id, 'from_version' => 1, 'to_version' => 2,
            'before_snapshot' => json_encode(['supplier_id' => $replaced]), 'after_snapshot' => json_encode(['supplier_id' => $this->supplier]),
            'changed_fields' => '["supplier_id"]', 'reason' => 'تصحيح', 'actor_user_id' => $this->staff['id'], 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $this->httpRequest($this->deleteUrl($replaced), ['confirm' => '1'])->assertStatus(422)->assertSee(__('supplier_feedback.delete_used'));
        $this->assertSame(2, $this->database->table('reservation_suppliers')->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', TicketSuppliers::DELETE_EVENT)->count());
    }

    public function test_head_deletes_an_unused_supplier_only_with_the_confirmation(): void
    {
        $this->signIn('department_head');
        $unused = $this->supplierRow('مورد غير مستخدم');
        $this->httpRequest($this->deleteUrl($unused), [])->assertStatus(422)->assertSee(__('supplier_feedback.delete_confirm_required'));
        $this->assertTrue($this->database->table('reservation_suppliers')->where('id', $unused)->exists());
        $this->httpRequest($this->deleteUrl($unused), ['confirm' => '1'])->assertStatus(303)->assertRedirect(route('staff.reservation-suppliers.index', ['lang' => 'ar']));
        $this->assertFalse($this->database->table('reservation_suppliers')->where('id', $unused)->exists());
        $this->httpRequest('/staff/reservations/suppliers?lang=ar')->assertOk()->assertSee(__('supplier_feedback.deleted'))->assertDontSee('مورد غير مستخدم');
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', TicketSuppliers::DELETE_EVENT)->where('subject_id', $unused)->count());
        $this->httpRequest($this->deleteUrl($unused), ['confirm' => '1'])->assertStatus(422)->assertSee(__('supplier_feedback.not_found'));
    }

    public function test_employee_sees_active_suppliers_only_and_every_management_write_is_refused(): void
    {
        $this->signIn('employee');
        $inactive = $this->supplierRow('مورد معطل', null, 'inactive');
        $this->httpRequest('/staff/reservations/suppliers?lang=ar&status=inactive')->assertOk()->assertSee('مورد الطيران')->assertDontSee('مورد معطل')
            ->assertDontSee('data-supplier-manage', false)->assertDontSee('name="confirm"', false);
        $this->httpRequest($this->statusUrl($this->supplier), ['status' => 'inactive'])->assertForbidden();
        $this->httpRequest($this->deleteUrl($inactive), ['confirm' => '1'])->assertForbidden();
        $this->assertSame(['active', 'inactive'], $this->database->table('reservation_suppliers')->orderBy('id')->pluck('status')->all());
        // The Owner has no supplier management route at all.
        foreach (['index', 'store', 'status', 'delete'] as $name) {
            $this->assertFalse(Route::has('owner.reservation-suppliers.'.$name), $name);
        }
    }

    public static function roles(): array
    {
        return ['head' => ['department_head'], 'employee' => ['employee']];
    }

    /** Laravel's default links() is Tailwind markup, unstyled here: its bare SVG arrows blew the page up on Staging. */
    #[DataProvider('roles')]
    public function test_list_pages_with_the_shared_previous_next_links_in_both_directions(string $role): void
    {
        $this->signIn($role);
        for ($i = 1; $i <= TicketSuppliers::PER_PAGE; $i++) {
            $this->supplierRow(sprintf('مورد صفحة %02d', $i));
        }
        $query = $role === 'department_head' ? '&status=active' : '';
        foreach (['ar' => 'tabler-arrow-left', 'en' => 'tabler-arrow-right'] as $locale => $nextArrow) {
            $html = $this->httpRequest('/staff/reservations/suppliers?lang='.$locale.$query)->assertOk()
                ->assertSee('css/visa-request.css', false)->assertSee('class="visa-request-pagination"', false)->assertSee($nextArrow, false)
                ->assertDontSee('<svg', false)->assertDontSee('relative inline-flex', false)->getContent();
            $this->assertSame(1, preg_match('/href="([^"]+)" rel="next"/', $html, $next), $locale);
            $this->assertStringContainsString('page=2', $next[1]);
            $this->assertStringContainsString('lang='.$locale, $next[1]);
            if ($query !== '') {
                $this->assertStringContainsString('status=active', $next[1]);
            }
            $this->httpRequest('/staff/reservations/suppliers?lang='.$locale.$query.'&page=2')->assertOk()->assertSee('rel="prev"', false)->assertDontSee('rel="next"', false);
        }
    }

    public function test_ticket_form_offers_one_chooser_and_keeps_the_chosen_supplier_after_a_failed_save(): void
    {
        $this->signIn('employee');
        $html = $this->httpRequest('/staff/reservations/tickets/create?lang=ar')->assertOk()->getContent();
        foreach (['role="combobox"', 'aria-controls="ticket-supplier-list"', 'data-ticket-supplier-fallback', 'data-message-choose=', 'role="listbox"'] as $marker) {
            $this->assertStringContainsString($marker, $html);
        }
        // Before the script runs the chooser is hidden and its ID input disabled, so only the fallback select is posted.
        $this->assertMatchesRegularExpression('/<div data-ticket-supplier-combo hidden>/', $html);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="supplier_id" value="" disabled data-ticket-supplier-id>/', $html);
        $this->assertSame(1, substr_count($html, 'name="supplier_id" required'));

        $failed = $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($this->formKey(), ['pnr' => '']))->assertStatus(422)->getContent();
        $this->assertMatchesRegularExpression('/<input type="hidden" name="supplier_id" value="'.$this->supplier.'" disabled data-ticket-supplier-id>/', $failed);
        $this->assertMatchesRegularExpression('/id="ticket-supplier-combo" value="مورد الطيران"/', $failed);
        $this->assertSame(0, $this->database->table('air_tickets')->count());

        // A typed name is never a supplier: only a real active ID is saved.
        $this->httpRequest('/staff/reservations/tickets?lang=ar', $this->fields($this->formKey(), ['supplier_id' => 'مورد الطيران']))->assertStatus(422);
        $this->assertSame(0, $this->database->table('air_tickets')->count());
    }

    public function test_visa_head_deletes_an_unused_supplier_from_its_edit_page_only_after_confirming(): void
    {
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $this->httpRequest('/staff/visa/catalog/supplier?lang=ar', ['name_ar' => 'مورد فيزا', 'name_en' => '', 'status' => 'active', 'display_order' => '1'])->assertRedirect();
        $id = (int) $this->database->table('visa_suppliers')->sole()->id;
        $edit = route('staff.visa-catalog.edit', ['kind' => 'supplier', 'id' => $id, 'lang' => 'ar']);
        $delete = '/staff/visa/catalog/supplier/'.$id.'/delete?lang=ar';

        $this->httpRequest($edit)->assertOk()->assertSee('action="'.route('staff.visa-catalog.delete', ['kind' => 'supplier', 'id' => $id, 'lang' => 'ar']).'"', false)
            ->assertSee(__('supplier_feedback.delete_help'));
        $this->httpRequest($delete, [])->assertRedirect($edit);
        $this->httpRequest($edit)->assertOk()->assertSee(__('supplier_feedback.delete_confirm_required'));
        $this->assertTrue($this->database->table('visa_suppliers')->where('id', $id)->exists());
        $this->httpRequest($delete, ['confirm' => '1'])->assertRedirect(route('staff.visa-catalog.index', ['kind' => 'supplier', 'lang' => 'ar']));
        $this->assertFalse($this->database->table('visa_suppliers')->where('id', $id)->exists());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'visa_supplier.deleted')->where('subject_id', $id)->count());
        // Keep the no-route probe last: the HTTP fixture resets its session driver before requests, and a 404 never starts
        // the web session. A following POST would then carry a new fixture token, unlike a browser's existing form token.
        $this->httpRequest('/staff/visa/catalog/country/'.$id.'/delete?lang=ar', ['confirm' => '1'])->assertNotFound();
    }
}
