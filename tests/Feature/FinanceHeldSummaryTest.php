<?php

namespace Tests\Feature;

use App\Dashboards\ExecutiveSummary;
use App\Finance\FinanceMessage;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffSetupTestCase;

/** OWN2-UI-HELD on MariaDB: the executive held count is FinanceMessage::ticketFileState per waiting notice, read in bounded batches. */
class FinanceHeldSummaryTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_delivery_attempts', 'finance_notification_attachments', 'finance_recipients', 'finance_notifications',
        'reservation_attachments', 'air_tickets', 'reservation_suppliers'];

    /** 2026-09-30 21:10 UTC. */
    private const NOW = 1790802600;

    private const NOTICE_AT = '2026-09-30 21:00:00.000000';

    private int $supplier;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل القسم']);
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->supplier = (int) $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد', 'name_en' => 'Supplier', 'normalized_name' => 'مورد-held',
            'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->clock(self::NOW);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (self::TABLES as $table) {
                $this->database->table($table)->orderBy('id')->delete();
            }
        }
        parent::tearDown();
    }

    private function ticket(?int $department = null): int
    {
        $number = ++$this->sequence;

        return (int) $this->database->table('air_tickets')->insertGetId([
            'public_id' => 'TKT-HELD-'.$number, 'creator_user_id' => $this->staff['id'], 'department_id' => $department ?? $this->staff['department'], 'operation_type' => 'issued',
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'عميل',
            'passenger_name' => 'مسافر', 'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد', 'pnr' => 'HD'.$number, 'flight_at_utc' => '2026-12-01 10:00:00',
            'currency' => 'USD', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only',
            'total_sale_amount' => '10.000', 'total_cost_amount' => '5.000', 'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000', 'notes' => null, 'version' => 1,
            'created_at' => '2026-09-30 20:00:00', 'updated_at' => '2026-09-30 20:00:00',
        ]);
    }

    private function notice(int $ticket, string $status = 'queued', ?string $due = null, ?int $department = null): int
    {
        return (int) $this->database->table('finance_notifications')->insertGetId([
            'visa_request_id' => null, 'air_ticket_id' => $ticket, 'ground_transport_order_id' => null, 'record_version' => 1,
            'department_id' => $department ?? $this->staff['department'], 'creator_user_id' => $this->staff['id'], 'event_type' => 'request',
            'event_key' => 'held-'.$ticket, 'payload_snapshot' => '{"a":1}', 'status' => $status, 'created_at' => self::NOTICE_AT, 'next_attempt_at' => $due,
            'delivered_at' => null, 'previous_notification_id' => null, 'superseded_by_id' => null,
        ]);
    }

    /** A frozen file row of $ticket on $notice; available means scanned and available before the notice. */
    private function file(int $notice, int $ticket, string $scan = 'pending_scan', array $overrides = [], ?string $frozenHash = null): void
    {
        $number = ++$this->sequence;
        $hash = hash('sha256', 'held-file-'.$number);
        $ready = in_array($scan, ['available', 'removed'], true);
        $file = (int) $this->database->table('reservation_attachments')->insertGetId(array_replace([
            'air_ticket_id' => $ticket, 'storage_key' => hash('sha256', 'held-key-'.$number), 'original_name' => 'ticket.pdf', 'safe_name' => 'ticket.pdf',
            'mime_type' => 'application/pdf', 'size_bytes' => 100, 'sha256' => $hash, 'scan_status' => $scan, 'uploaded_by_user_id' => $this->staff['id'],
            'created_at' => '2026-09-30 20:00:00', 'scanned_at' => $ready ? '2026-09-30 20:05:00' : null, 'available_at' => $ready ? '2026-09-30 20:05:00' : null,
        ], $overrides));
        $this->database->table('finance_notification_attachments')->insert(['finance_notification_id' => $notice, 'visa_attachment_id' => null,
            'reservation_attachment_id' => $file, 'filename_snapshot' => 'ticket.pdf', 'sha256_snapshot' => $frozenHash ?? $hash]);
    }

    private function held(): array
    {
        return app(ExecutiveSummary::class)->forHead($this->staffSession, [])['finance']['held'];
    }

    public function test_held_waiting_and_usable_counts_equal_the_canonical_classifier_for_every_waiting_notice(): void
    {
        $missing = $this->notice($this->ticket());
        $this->file($pending = $this->notice($ticket = $this->ticket()), $ticket);
        $this->file($usable = $this->notice($ticket = $this->ticket()), $ticket, 'available');
        $this->file($quarantined = $this->notice($ticket = $this->ticket()), $ticket, 'quarantined', ['scanned_at' => '2026-09-30 20:05:00']);
        $this->file($changed = $this->notice($ticket = $this->ticket()), $ticket, 'available', frozenHash: str_repeat('a', 64));
        $foreign = $this->notice($ticket = $this->ticket());
        $this->file($foreign, $this->ticket());
        // Removed after availability without the correction revision that proves it: never sendable, so held.
        $this->file($unproven = $this->notice($ticket = $this->ticket()), $ticket, 'removed', ['removed_at' => '2026-09-30 21:05:00', 'removed_by_user_id' => $this->staff['id']]);
        $tooMany = $this->notice($ticket = $this->ticket());
        for ($index = 0; $index < FinanceMessage::MAX_FILES + 1; $index++) {
            $this->file($tooMany, $ticket);
        }
        // A usable first file does not hide a later pending one: the notice still waits.
        $mixed = $this->notice($ticket = $this->ticket());
        $this->file($mixed, $ticket, 'available');
        $this->file($mixed, $ticket);

        // Not waiting for files: a due time, an attempt, a stored failure, another department, a visa notice shape.
        $this->notice($this->ticket(), due: '2026-09-30 21:20:00');
        $attempted = $this->notice($this->ticket());
        $recipient = (int) $this->database->table('finance_recipients')->insertGetId(['finance_notification_id' => $attempted, 'email_snapshot' => 'finance@example.test',
            'delivery_status' => 'queued', 'delivered_at' => null]);
        $this->database->table('finance_delivery_attempts')->insert(['finance_recipient_id' => $recipient, 'attempt_number' => 1, 'trigger_kind' => 'automatic',
            'actor_user_id' => null, 'scheduled_at' => '2026-09-30 21:01:00', 'started_at' => '2026-09-30 21:01:00', 'finished_at' => '2026-09-30 21:02:00',
            'result' => 'failed', 'safe_error_code' => 'smtp_rejected']);
        $this->notice($this->ticket(), 'failed_attention');
        $other = (int) app(Departments::class)->createForOwner($this->session, ['code' => 'OTHER', 'name_ar' => 'آخر', 'name_en' => 'Other', 'display_order' => 2]);
        $this->notice($this->ticket($other), department: $other);

        $expected = ['held' => 0, 'waiting' => 0, 'usable' => 0];
        $message = app(FinanceMessage::class);
        $notices = $this->database->table('finance_notifications')->whereIn('id', [$missing, $pending, $usable, $quarantined, $changed, $foreign, $unproven, $tooMany, $mixed])->get();
        foreach ($notices as $notice) {
            $expected[$message->ticketFileState($notice)]++;
        }
        $this->assertSame(['held' => 6, 'waiting' => 2, 'usable' => 1], $expected);
        $this->assertSame('usable', $message->ticketFileState($notices->firstWhere('id', $usable)));
        $this->assertSame('waiting', $message->ticketFileState($notices->firstWhere('id', $mixed)));

        $this->assertSame(['status' => 'connected', 'basis' => 'attachment_metadata_only', 'count' => 6, 'waiting' => 2, 'usable' => 1], $this->held());
        $summary = app(ExecutiveSummary::class)->forHead($this->staffSession, []);
        // Stored statuses are unchanged and a held notice is counted once, as queued, never as attention.
        $this->assertSame(11, $summary['finance']['tickets']['queued']);
        $this->assertSame(1, $summary['finance']['tickets']['attention']);
        $this->assertSame(0, $this->database->table('finance_notifications')->whereNotNull('preparation_checked_at')->count());
    }

    public function test_batches_classify_every_waiting_notice_once_with_one_snapshot_read_per_hundred(): void
    {
        $ids = [];
        for ($index = 0; $index < 101; $index++) {
            $ids[] = $notice = $this->notice($ticket = $this->ticket());
            if ($index % 2 === 0) {
                $this->file($notice, $ticket);
            }
        }
        $reads = 0;
        DB::connection('mariadb')->listen(function ($query) use (&$reads): void {
            $reads += str_contains($query->sql, 'ROW_NUMBER() OVER') ? 1 : 0;
        });

        $this->assertSame(['status' => 'connected', 'basis' => 'attachment_metadata_only', 'count' => 50, 'waiting' => 51, 'usable' => 0], $this->held());
        $this->assertSame(2, $reads);
    }

    public function test_owner_scope_and_department_filter_apply_to_held_counts(): void
    {
        $this->notice($this->ticket());
        $other = (int) app(Departments::class)->createForOwner($this->session, ['code' => 'OTHER', 'name_ar' => 'آخر', 'name_en' => 'Other', 'display_order' => 2]);
        $this->notice($this->ticket($other), department: $other);
        $this->notice($this->ticket($other), department: $other);

        $summaries = app(ExecutiveSummary::class);
        $this->assertSame(3, $summaries->forOwner($this->session, [])['finance']['held']['count']);
        $this->assertSame(2, $summaries->forOwner($this->session, ['department' => 'OTHER'])['finance']['held']['count']);
        $this->assertSame(1, $summaries->forOwner($this->session, ['department' => 'RESERVATIONS'])['finance']['held']['count']);
        $this->assertSame(1, $this->held()['count']);
    }
}
