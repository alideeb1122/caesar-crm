<?php

namespace Tests\Support;

use App\Identity\StaffLogin;
use App\Organization\Departments;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Real MariaDB ground transport fixtures without an outer test transaction: the GRD reservation commits independently.
 * Test-owned rows are removed and the disposable counter restored before the shared staff/Owner cleanup, so the
 * isolated and full rollbacks that run after these tests still see empty ground tables and an unused counter.
 */
abstract class GroundTestCase extends StaffSetupTestCase
{
    protected const TABLES = ['ground_transport_orders', 'command_attempts', 'reservation_suppliers'];

    protected int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->assertSame('1', $this->nextNumber());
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
            $this->database->table('outbox_events')->where('event_type', 'ground_transport.created')->delete();
            if ($this->database->table('ground_sequences')->where('id', 1)->exists()) {
                $this->database->table('ground_sequences')->where('id', 1)->update(['next_value' => 1]);
            } else {
                $this->database->table('ground_sequences')->insert(['id' => 1, 'next_value' => 1, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            }
        }
        parent::tearDown();
    }

    /** Active staff of an active RESERVATIONS department with an authenticated session, and one active supplier. */
    protected function creator(string $role = 'employee'): void
    {
        $this->activeStaff($role);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        $this->supplier = $this->database->table('reservation_suppliers')->insertGetId([
            'name_ar' => 'مورد النقل', 'name_en' => 'Transport supplier', 'normalized_name' => 'مورد النقل', 'status' => 'active',
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    protected function input(array $overrides = []): array
    {
        return array_replace([
            'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'customer_type' => 'cash_customer',
            'customer_name' => '  Ali   Hassan ', 'passenger_name' => 'Ali Hassan', 'supplier_id' => (string) $this->supplier,
            'currency' => 'USD', 'origin_location' => 'Erbil Airport', 'destination_location' => 'Duhok',
            'trip_datetime' => '2026-11-01T14:30', 'reminder_offset_hours' => '24',
            'total_sale_amount' => '150', 'total_cost_amount' => '120.5',
        ], $overrides);
    }

    protected function key(string $suffix = '1'): string
    {
        return 'ground-key-'.str_pad($suffix, 8, '0', STR_PAD_LEFT);
    }

    protected function number(int $value): string
    {
        return 'GRD-'.$this->database->selectOne('SELECT YEAR(UTC_TIMESTAMP()) AS year')->year.'-'.str_pad((string) $value, 6, '0', STR_PAD_LEFT);
    }

    protected function nextNumber(): string
    {
        return (string) $this->database->table('ground_sequences')->where('id', 1)->value('next_value');
    }

    protected function counts(): array
    {
        return [
            'orders' => $this->database->table('ground_transport_orders')->count(),
            'commands' => $this->database->table('command_attempts')->count(),
            'audit' => $this->database->table('audit_events')->where('event_type', 'ground_transport.created')->count(),
            'outbox' => $this->database->table('outbox_events')->where('event_type', 'ground_transport.created')->count(),
        ];
    }

    /** The command is refused before any write or number: rows, counter and transaction level stay as they were. */
    protected function refused(callable $action, string $exception, ?string $field = null): void
    {
        $counts = $this->counts();
        $next = $this->nextNumber();
        try {
            $action();
            $this->fail('Creation must be refused.');
        } catch (AuthorizationException|ValidationException $error) {
            $this->assertInstanceOf($exception, $error);
            if ($field !== null) {
                $this->assertArrayHasKey($field, $error->errors(), json_encode($error->errors(), JSON_UNESCAPED_UNICODE));
                $this->assertStringNotContainsStringIgnoringCase('sql', implode(' ', $error->errors()[$field]));
            }
        }
        $this->assertSame($counts, $this->counts());
        $this->assertSame($next, $this->nextNumber(), 'A refused precheck must not consume a GRD number.');
        $this->assertSame(0, $this->database->transactionLevel());
    }

    protected function order(string $publicId): object
    {
        return $this->database->table('ground_transport_orders')->where('public_id', $publicId)->sole();
    }
}
