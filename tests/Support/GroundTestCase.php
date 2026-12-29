<?php

namespace Tests\Support;

use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Reservations\TicketPendingUploads;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * Real MariaDB ground transport fixtures without an outer test transaction: the GRD reservation commits independently.
 * Test-owned rows are removed child first (alerts, reminders, attempts, finance snapshots, files, orders) and the disposable counter
 * restored before the shared staff/Owner cleanup, so the isolated and full rollbacks that run after these tests still see empty
 * ground tables, no ground file or finance row and an unused counter. Files are staged on a disposable private disk root.
 */
abstract class GroundTestCase extends StaffSetupTestCase
{
    protected const TABLES = ['user_notifications', 'notification_events', 'ground_trip_reminders', 'finance_manual_retries', 'finance_delivery_attempts', 'finance_notification_attachments',
        'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_attachments', 'ground_transport_orders', 'command_attempts', 'reservation_suppliers'];

    protected int $supplier;

    protected string $files;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->assertSame('1', $this->nextNumber());
        $this->files = sys_get_temp_dir().'/crm-ground-create-'.bin2hex(random_bytes(8));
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
                $this->database->table($table)->delete();
            }
            $this->database->table('outbox_events')->where('event_type', 'ground_transport.created')->delete();
            if ($this->database->table('ground_sequences')->where('id', 1)->exists()) {
                $this->database->table('ground_sequences')->where('id', 1)->update(['next_value' => 1]);
            } else {
                $this->database->table('ground_sequences')->insert(['id' => 1, 'next_value' => 1, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            }
        }
        Storage::forgetDisk(TicketPendingUploads::DISK);
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    /**
     * Active staff of an active RESERVATIONS department with an authenticated session, one active supplier and, since creation
     * freezes a finance notice, an effective request recipient of that department.
     */
    protected function creator(string $role = 'employee'): void
    {
        $this->activeStaff($role);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        $this->database->table('finance_routes')->insert([
            'department_id' => $this->staff['department'], 'event_type' => 'request', 'email_address' => 'finance@example.test',
            'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
        ]);
        $this->supplier = $this->database->table('reservation_suppliers')->insertGetId([
            'name_ar' => 'مورد النقل', 'name_en' => 'Transport supplier', 'normalized_name' => 'مورد النقل', 'status' => 'active',
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    protected function input(array $overrides = []): array
    {
        return array_replace([
            'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'customer_type' => 'cash_customer',
            'customer_name' => '  Ali   Hassan ', 'passenger_name' => 'Ali Hassan', 'supplier_id' => (string) $this->supplier,
            'currency' => 'USD', 'origin_location' => 'Erbil Airport', 'destination_location' => 'Duhok',
            'trip_datetime' => '2026-11-01T14:30', 'reminder_offset_hours' => '24',
            'total_sale_amount' => '150', 'total_cost_amount' => '120.5',
        ], $overrides);
    }

    /** A real uploaded file of the shared ticket fixture bytes; never a placeholder. */
    protected function upload(string $name = 'ground.png', string $type = 'png'): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, TicketPendingUploadsTest::bytes($type));

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }

    protected function stored(): int
    {
        return count(Storage::disk(TicketPendingUploads::DISK)->allFiles());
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
            'files' => $this->database->table('reservation_attachments')->count(),
            'notices' => $this->database->table('finance_notifications')->count(),
        ];
    }

    /** The command is refused before any write, number or staged copy: rows, counter, disk and transaction level stay as they were. */
    protected function refused(callable $action, string $exception, ?string $field = null): void
    {
        $counts = $this->counts();
        $next = $this->nextNumber();
        $stored = $this->stored();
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
        $this->assertSame($stored, $this->stored(), 'A refused precheck must not leave staged files.');
        $this->assertSame(0, $this->database->transactionLevel());
    }

    protected function order(string $publicId): object
    {
        return $this->database->table('ground_transport_orders')->where('public_id', $publicId)->sole();
    }
}
