<?php

namespace Tests\Feature;

use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Reservations\TicketSuppliers;
use App\Visa\CatalogManagement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\Support\StaffSetupTestCase;

/**
 * S-08-B on real MariaDB: the department head alone disables, reactivates or deletes an unused supplier, in the
 * reservations and visa catalogs. Used suppliers (rows or frozen snapshots) are refused; history is never removed.
 */
#[RequiresPhpExtension('intl')]
class SupplierManagementTest extends StaffSetupTestCase
{
    /** Deletion order: requests and their versions before the catalog rows they name. */
    private const TABLES = ['visa_request_versions', 'visa_requests', 'visa_types', 'visa_suppliers', 'visa_countries', 'reservation_suppliers'];

    private const CREATED = '2026-10-29 08:00:00.000000';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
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
        }
        parent::tearDown();
    }

    private function signedIn(string $role, string $code): void
    {
        $this->activeStaff($role);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل القسم']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => $code]);
    }

    private function reservationSupplier(string $name, string $status = 'active'): int
    {
        return (int) $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => $name, 'name_en' => null, 'normalized_name' => $name,
            'status' => $status, 'created_at' => self::CREATED, 'updated_at' => self::CREATED]);
    }

    private function visaSupplier(string $name): int
    {
        return (int) $this->database->table('visa_suppliers')->insertGetId(['name_ar' => $name, 'name_en' => null, 'normalized_name' => $name,
            'status' => 'active', 'display_order' => 1, 'created_at' => self::CREATED, 'updated_at' => self::CREATED]);
    }

    private function refused(callable $action, string $field, ?string $message = null): void
    {
        $audits = $this->database->table('audit_events')->count();
        try {
            $action();
            $this->fail('The supplier change must be refused.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
            $text = implode(' ', $error->errors()[$field]);
            $this->assertStringNotContainsStringIgnoringCase('sql', $text);
            if ($message !== null) {
                $this->assertSame($message, $text);
            }
        }
        $this->assertSame($audits, $this->database->table('audit_events')->count());
        $this->assertSame(0, $this->database->transactionLevel());
    }

    private function forbidden(callable $action): void
    {
        try {
            $action();
            $this->fail('Only the department head may manage suppliers.');
        } catch (AuthorizationException) {
            $this->assertSame(0, $this->database->transactionLevel());
        }
    }

    public function test_reservations_head_disables_and_reactivates_with_audit_and_an_unaudited_no_op(): void
    {
        $this->signedIn('department_head', 'RESERVATIONS');
        $suppliers = app(TicketSuppliers::class);
        $id = $this->reservationSupplier('مورد الطيران');

        $this->assertTrue($suppliers->setStatus($this->staffSession, $id, 'inactive'));
        $this->assertSame('inactive', $this->database->table('reservation_suppliers')->where('id', $id)->value('status'));
        // Choosing lists active suppliers only; the head's management list keeps the disabled one with a status filter.
        $this->assertSame(0, $suppliers->options($this->staffSession, null)->total());
        $this->assertNull($suppliers->active($this->staffSession, $id));
        $this->assertSame([['inactive'], 0], [
            array_column($suppliers->managed($this->staffSession, null, null)->items(), 'status'), $suppliers->managed($this->staffSession, null, 'active')->total(),
        ]);
        $this->assertFalse($suppliers->setStatus($this->staffSession, $id, 'inactive'));
        $this->assertTrue($suppliers->setStatus($this->staffSession, $id, 'active'));

        $events = $this->database->table('audit_events')->where('event_type', TicketSuppliers::STATUS_EVENT)->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame([['status' => 'active'], ['status' => 'inactive'], 'reservation_supplier', $id, $this->staff['id']], [
            json_decode($events[0]->before_json, true), json_decode($events[0]->after_json, true), $events[0]->subject_type, (int) $events[0]->subject_id, (int) $events[0]->actor_user_id,
        ]);
        $this->refused(fn () => $suppliers->setStatus($this->staffSession, $id, 'deleted'), 'status');
        $this->refused(fn () => $suppliers->setStatus($this->staffSession, $id, ['inactive']), 'status');
        $this->refused(fn () => $suppliers->setStatus($this->staffSession, $id + 1000, 'inactive'), 'supplier', __('supplier_feedback.not_found'));
    }

    public function test_reservations_unused_supplier_is_deleted_only_when_explicitly_confirmed(): void
    {
        $this->signedIn('department_head', 'RESERVATIONS');
        $suppliers = app(TicketSuppliers::class);
        $id = $this->reservationSupplier('مورد مؤقت', 'inactive');

        foreach ([null, '', 'yes', 1, true] as $confirmation) {
            $this->refused(fn () => $suppliers->delete($this->staffSession, $id, $confirmation), 'confirm', __('supplier_feedback.delete_confirm_required'));
        }
        $this->assertTrue($this->database->table('reservation_suppliers')->where('id', $id)->exists());

        $suppliers->delete($this->staffSession, $id, '1');
        $this->assertFalse($this->database->table('reservation_suppliers')->where('id', $id)->exists());
        $event = $this->database->table('audit_events')->where('event_type', TicketSuppliers::DELETE_EVENT)->sole();
        $this->assertSame([$id, ['status' => 'inactive'], null], [(int) $event->subject_id, json_decode($event->before_json, true), $event->after_json]);
        // A second delete of the same supplier is a readable refusal, never an error page.
        $this->refused(fn () => $suppliers->delete($this->staffSession, $id, '1'), 'supplier', __('supplier_feedback.not_found'));
    }

    public function test_reservations_employee_reads_active_suppliers_only_and_manages_nothing(): void
    {
        $this->signedIn('employee', 'RESERVATIONS');
        $suppliers = app(TicketSuppliers::class);
        $active = $this->reservationSupplier('مورد نشط');
        $inactive = $this->reservationSupplier('مورد معطل', 'inactive');

        // A status filter from an employee is ignored: only active suppliers are ever listed.
        $this->assertSame([$active], array_map('intval', array_column($suppliers->managed($this->staffSession, null, 'inactive')->items(), 'id')));
        $this->assertFalse($suppliers->canManage($this->staffSession));
        $this->forbidden(fn () => $suppliers->setStatus($this->staffSession, $active, 'inactive'));
        $this->forbidden(fn () => $suppliers->delete($this->staffSession, $inactive, '1'));
        $this->assertSame(['active', 'inactive'], $this->database->table('reservation_suppliers')->orderBy('id')->pluck('status')->all());
        $this->assertSame(0, $this->database->table('audit_events')->where('subject_type', 'reservation_supplier')->count());
    }

    public function test_a_visa_head_cannot_manage_reservation_suppliers(): void
    {
        $this->signedIn('department_head', 'VISA');
        $id = $this->reservationSupplier('مورد الطيران');
        $this->forbidden(fn () => app(TicketSuppliers::class)->setStatus($this->staffSession, $id, 'inactive'));
        $this->forbidden(fn () => app(TicketSuppliers::class)->delete($this->staffSession, $id, '1'));
        $this->assertSame('active', $this->database->table('reservation_suppliers')->where('id', $id)->value('status'));
    }

    public function test_visa_head_deletes_only_an_unused_supplier_and_keeps_request_and_version_history(): void
    {
        $this->signedIn('department_head', 'VISA');
        $catalog = app(CatalogManagement::class);
        $item = fn (string $name): array => ['name_ar' => $name, 'name_en' => null, 'status' => 'active', 'display_order' => 1];
        $onRequest = $catalog->create($this->staffSession, 'supplier', $item('مورد الطلب'));
        $inVersion = $catalog->create($this->staffSession, 'supplier', $item('مورد النسخة'));
        $unused = $catalog->create($this->staffSession, 'supplier', $item('مورد غير مستخدم'));
        $country = $catalog->create($this->staffSession, 'country', $item('مصر'));
        $type = $catalog->create($this->staffSession, 'type', $item('سياحية') + ['country_id' => $country]);
        $times = ['created_at' => self::CREATED, 'updated_at' => self::CREATED];
        $request = $this->database->table('visa_requests')->insertGetId([
            'public_id' => 'VIS-000801', 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'], 'request_mode' => 'visa',
            'country_id' => $country, 'visa_type_id' => $type, 'country_name_ar_snapshot' => 'مصر', 'visa_type_name_ar_snapshot' => 'سياحية',
            'supplier_id' => $onRequest, 'supplier_name_ar_snapshot' => 'مورد الطلب',
            'requires_transport_route_snapshot' => 0, 'payment_status' => 'cash_customer', 'cash_location' => null, 'customer_type' => 'regular_customer', 'customer_name' => 'عميل',
            'submission_date' => '2026-10-29', 'status' => 'submitted', 'preparation_status' => 'preparing', 'currency_code' => 'USD',
            'sale_amount' => '1.000', 'cost_amount' => '0.000', 'initial_notes' => 'ملاحظة', 'current_version' => 1,
        ] + $times);
        // An earlier approved version still names a supplier the request row no longer uses.
        $this->database->table('visa_request_versions')->insert([
            'visa_request_id' => $request, 'version_number' => 1, 'approved_snapshot' => json_encode(['request_mode' => 'visa', 'supplier_id' => $inVersion]),
            'traveler_passports_snapshot' => '["N1234567"]', 'attachment_ids_snapshot' => '[]', 'source_kind' => 'create', 'source_id' => null,
            'approved_by_user_id' => $this->staff['id'], 'approved_at' => self::CREATED, 'locked_at' => null,
        ]);

        foreach ([$onRequest, $inVersion] as $used) {
            $this->refused(fn () => $catalog->deleteSupplier($this->staffSession, $used, '1'), 'supplier', __('supplier_feedback.delete_used'));
        }
        $this->refused(fn () => $catalog->deleteSupplier($this->staffSession, $unused, null), 'confirm', __('supplier_feedback.delete_confirm_required'));
        $this->assertSame(3, $this->database->table('visa_suppliers')->count());

        // The disable alternative keeps the request's frozen name.
        $this->assertTrue($catalog->update($this->staffSession, 'supplier', $onRequest, ['name_ar' => 'مورد الطلب', 'name_en' => null, 'status' => 'inactive', 'display_order' => 1]));
        $this->assertSame('مورد الطلب', $this->database->table('visa_requests')->where('id', $request)->value('supplier_name_ar_snapshot'));

        $catalog->deleteSupplier($this->staffSession, $unused, '1');
        $this->assertFalse($this->database->table('visa_suppliers')->where('id', $unused)->exists());
        $events = $this->database->table('audit_events')->where('subject_type', 'visa_supplier')->where('subject_id', $unused)->orderBy('id')->pluck('event_type')->all();
        $this->assertSame(['visa_supplier.created', 'visa_supplier.deleted'], $events);
        $deleted = $this->database->table('audit_events')->where('event_type', 'visa_supplier.deleted')->sole();
        $this->assertSame(['name_ar' => 'مورد غير مستخدم', 'name_en' => null, 'status' => 'active', 'display_order' => 1], json_decode($deleted->before_json, true));
        $this->refused(fn () => $catalog->deleteSupplier($this->staffSession, $unused, '1'), 'catalog', __('visa_catalog.not_found'));
    }

    public function test_only_the_active_visa_head_deletes_visa_suppliers(): void
    {
        $this->signedIn('employee', 'VISA');
        $id = $this->visaSupplier('مورد');
        $this->forbidden(fn () => app(CatalogManagement::class)->deleteSupplier($this->staffSession, $id, '1'));
        $this->assertTrue($this->database->table('visa_suppliers')->where('id', $id)->exists());
        $this->assertSame(0, $this->database->table('audit_events')->where('subject_type', 'visa_supplier')->count());
    }

    public function test_a_reservations_head_cannot_delete_visa_suppliers(): void
    {
        $this->signedIn('department_head', 'RESERVATIONS');
        $id = $this->visaSupplier('مورد');
        $this->forbidden(fn () => app(CatalogManagement::class)->deleteSupplier($this->staffSession, $id, '1'));
        $this->assertTrue($this->database->table('visa_suppliers')->where('id', $id)->exists());
    }
}
