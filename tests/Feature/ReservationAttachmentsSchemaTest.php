<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/** Real MariaDB constraints of reservation_attachments (migration 52, typed ground owner from 58) and its rollback guard. */
class ReservationAttachmentsSchemaTest extends StaffSetupTestCase
{
    private int $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(0, $this->database->table('reservation_attachments')->count());
        $this->assertSame(0, $this->database->table('air_tickets')->count());
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (['reservation_attachments', 'air_tickets', 'reservation_suppliers'] as $table) {
                $this->database->table($table)->delete();
            }
        }
        parent::tearDown();
    }

    private function seedTicket(): void
    {
        $this->activeStaff('employee');
        $now = DB::raw('UTC_TIMESTAMP(6)');
        $supplier = $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد', 'name_en' => null, 'normalized_name' => 'مورد', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $this->ticket = $this->database->table('air_tickets')->insertGetId([
            'public_id' => 'TKT-2026-000001', 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'], 'operation_type' => 'issued',
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'Ali',
            'passenger_name' => 'Ali', 'supplier_id' => $supplier, 'supplier_name_snapshot' => 'مورد', 'pnr' => 'AB12', 'flight_at_utc' => '2026-11-01 10:00:00',
            'currency' => 'USD', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only', 'total_sale_amount' => '1.000',
            'total_cost_amount' => '1.000', 'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000', 'notes' => null, 'version' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function row(array $overrides = []): array
    {
        return array_replace([
            'air_ticket_id' => $this->ticket, 'storage_key' => str_repeat('a', 64), 'original_name' => 'a.png', 'safe_name' => 'a.png', 'mime_type' => 'image/png',
            'size_bytes' => 10, 'sha256' => str_repeat('b', 64), 'scan_status' => 'pending_scan', 'uploaded_by_user_id' => $this->staff['id'],
            'created_at' => '2026-10-26 10:00:00', 'scanned_at' => null, 'available_at' => null, 'removed_at' => null, 'removed_by_user_id' => null,
        ], $overrides);
    }

    private function refused(array $row, int $code): void
    {
        try {
            $this->database->table('reservation_attachments')->insert($row);
            $this->fail("Insert expected to fail with $code.");
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1], $error->getMessage());
        }
    }

    public function test_valid_pending_row_is_accepted_and_every_constraint_refuses_bad_values(): void
    {
        $this->seedTicket();
        $this->database->table('reservation_attachments')->insert($this->row());
        $this->refused($this->row(['sha256' => str_repeat('c', 64)]), 1062);
        foreach ([
            ['storage_key' => str_repeat('A', 64)], ['storage_key' => str_repeat('g', 64)], ['original_name' => ' '], ['original_name' => "a\nb"], ['safe_name' => ''], ['safe_name' => "a\nb"],
            ['mime_type' => 'image/gif'], ['mime_type' => 'IMAGE/PNG'], ['size_bytes' => 0], ['size_bytes' => 10485761], ['sha256' => str_repeat('z', 64)],
            ['scan_status' => 'clean'], ['scan_status' => 'removed'], ['removed_at' => '2026-10-27 10:00:00'],
            ['scan_status' => 'available'], ['scan_status' => 'available', 'scanned_at' => '2026-10-26 11:00:00'], ['scan_status' => 'available', 'available_at' => '2026-10-26 11:00:00'],
            ['scan_status' => 'available', 'scanned_at' => '2026-10-26 12:00:00', 'available_at' => '2026-10-26 11:00:00'],
            ['scanned_at' => '2026-10-26 11:00:00'], ['available_at' => '2026-10-26 11:00:00'],
            ['scan_status' => 'removed', 'removed_at' => '2026-10-25 10:00:00', 'removed_by_user_id' => $this->staff['id']],
            ['storage_backend' => 's3'], ['storage_backend' => 'B2'], ['purged_at' => '2026-10-25 10:00:00'],
            ['storage_backend' => 'b2', 'offload_pending_at' => '2026-10-26 10:00:00'], ['purged_at' => '2026-10-27 10:00:00', 'offload_pending_at' => '2026-10-26 10:00:00'],
        ] as $index => $change) {
            $this->refused($this->row(array_replace(['storage_key' => str_pad(dechex($index + 1), 64, '0', STR_PAD_LEFT)], $change)), 4025);
        }
        $this->database->table('reservation_attachments')->insert($this->row(['storage_key' => str_repeat('d', 64), 'scan_status' => 'removed',
            'removed_at' => '2026-10-27 10:00:00', 'removed_by_user_id' => $this->staff['id']]));
        // Schema shape only: a coherent available row is storable for a future scanner; no runtime path writes one.
        $this->database->table('reservation_attachments')->insert($this->row(['storage_key' => str_repeat('f', 64), 'scan_status' => 'available',
            'scanned_at' => '2026-10-26 11:00:00', 'available_at' => '2026-10-26 11:00:00']));
        $this->assertSame('local', $this->database->table('reservation_attachments')->where('storage_key', str_repeat('a', 64))->value('storage_backend'), 'Existing rows default to the local disk.');
        $this->database->table('reservation_attachments')->insert($this->row(['storage_key' => str_repeat('c', 64), 'storage_backend' => 'b2', 'purged_at' => '2026-12-01 00:00:00']));
        $this->refused($this->row(['storage_key' => str_repeat('e', 64), 'air_ticket_id' => $this->ticket + 1000]), 1452);
        // 000058: exactly one owner; a file without a ticket or ground order is refused, and a missing order is a real FK failure.
        $this->refused($this->row(['storage_key' => str_repeat('e', 64), 'air_ticket_id' => null]), 4025);
        $this->refused($this->row(['storage_key' => str_repeat('e', 64), 'air_ticket_id' => null, 'ground_transport_order_id' => PHP_INT_MAX]), 1452);
        $this->refused($this->row(['storage_key' => str_repeat('e', 64), 'uploaded_by_user_id' => $this->staff['id'] + 1000]), 1452);
        try {
            $this->database->table('air_tickets')->where('id', $this->ticket)->delete();
            $this->fail('A ticket with files must not be deleted.');
        } catch (QueryException $error) {
            $this->assertSame(1451, (int) $error->errorInfo[1]);
        }
    }

    public function test_columns_are_exact_and_rollback_refuses_populated_table(): void
    {
        // 000097 (RES-B2-30) adds storage_backend and offload_pending_at after storage_key and purged_at at the end.
        $this->assertSame(['id', 'air_ticket_id', 'ground_transport_order_id', 'storage_key', 'storage_backend', 'offload_pending_at', 'original_name', 'safe_name', 'mime_type', 'size_bytes', 'sha256', 'scan_status',
            'uploaded_by_user_id', 'created_at', 'scanned_at', 'available_at', 'removed_at', 'removed_by_user_id', 'purged_at'],
            array_column($this->database->select("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservation_attachments' ORDER BY ORDINAL_POSITION"), 'COLUMN_NAME'));
        $this->seedTicket();
        $this->database->table('reservation_attachments')->insert($this->row());
        config()->set('database.default', 'mariadb');
        try {
            (require database_path('migrations/2026_10_26_000052_create_reservation_attachments_table.php'))->down();
            $this->fail('A populated table must refuse rollback.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated reservation attachments.', $error->getMessage());
        }
        $this->assertTrue($this->database->getSchemaBuilder()->hasTable('reservation_attachments'));
    }
}
