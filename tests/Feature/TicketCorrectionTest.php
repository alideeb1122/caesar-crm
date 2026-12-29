<?php

namespace Tests\Feature;

use App\Finance\FinanceDelivery;
use App\Finance\FinanceMessage;
use App\Finance\FinanceNotifications;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Reservations\TicketCorrection;
use App\Reservations\TicketCreation;
use App\Reservations\TicketFinancePreparation;
use App\Reservations\TicketPendingUploads;
use App\Reservations\TicketRequests;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * Real MariaDB head correction of saved air tickets (S-06-C1) through the real creation and correction services, without an
 * outer test transaction. Test-owned rows are removed and the disposable counter restored before the shared fixture cleanup.
 */
class TicketCorrectionTest extends StaffSetupTestCase
{
    private const TABLES = ['user_notifications', 'notification_events', 'finance_manual_retries', 'finance_delivery_attempts', 'finance_notification_attachments',
        'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_revisions', 'reservation_attachments', 'ticket_fare_lines', 'air_tickets',
        'command_attempts', 'reservation_suppliers'];

    private TicketCorrection $correction;

    private int $supplier;

    private string $files;

    private ?EsmtpTransport $ticketTransport = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-ticket-correct-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.reservation_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
        $this->correction = app(TicketCorrection::class);
    }

    protected function tearDown(): void
    {
        $this->ticketTransport?->stop();
        if (isset($this->database)) {
            $this->database->statement('SET timestamp = DEFAULT');
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (self::TABLES as $table) {
                if ($table === 'finance_notifications') {
                    // Corrections reference older notices: remove test-owned children first without disabling real FKs.
                    foreach ($this->database->table($table)->orderByDesc('id')->pluck('id') as $id) {
                        $this->database->table($table)->where('id', $id)->delete();
                    }
                } else {
                    $this->database->table($table)->delete();
                }
            }
            $this->database->table('ticket_sequences')->where('id', 1)->update(['next_value' => 1]);
        }
        Storage::forgetDisk(TicketPendingUploads::DISK);
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    /** Active RESERVATIONS staff with request and approved_change finance recipients and one active supplier. */
    private function staffOf(string $role): void
    {
        $this->activeStaff($role);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        foreach (['request', 'approved_change'] as $event) {
            $this->database->table('finance_routes')->insert([
                'department_id' => $this->staff['department'], 'event_type' => $event, 'email_address' => 'finance@example.test',
                'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
            ]);
        }
        $this->supplier = $this->supplier('مورد الطيران', 'active');
    }

    private function supplier(string $name, string $status): int
    {
        return $this->database->table('reservation_suppliers')->insertGetId([
            'name_ar' => $name, 'name_en' => null, 'normalized_name' => $name, 'status' => $status,
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function input(array $overrides = []): array
    {
        return array_replace([
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'customer_type' => 'cash_customer',
            'customer_name' => 'Ali Hassan', 'passenger_name' => 'Ali Hassan', 'pnr' => 'AB12CD', 'supplier_id' => (string) $this->supplier, 'currency' => 'USD',
            'flight_datetime' => '2026-11-01T14:30', 'fare_mode' => 'per_category', 'adult_count' => '2', 'child_count' => '1', 'infant_count' => '0',
            'adult_unit_sale_amount' => '100', 'adult_unit_cost_amount' => '90', 'child_unit_sale_amount' => '50', 'child_unit_cost_amount' => '40',
        ], $overrides);
    }

    private function refund(string $operation): array
    {
        return ['operation_type' => $operation, 'fare_mode' => null, 'refund_to_customer' => '75.25', 'refund_from_supplier' => '80'];
    }

    /** A ticket saved by the real creation service with one pending PNG; returns its public ID. */
    private function created(array $input = []): string
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, TicketPendingUploadsTest::bytes('png'));

        return app(TicketCreation::class)->create($this->staffSession, 'ticket-create-'.bin2hex(random_bytes(6)), $this->input($input),
            [new UploadedFile($path, 'ticket.png', null, UPLOAD_ERR_OK, true)])['public_id'];
    }

    private function correct(string $publicId, array $input, int $version = 1, string $key = 'ticket-correct-0001', mixed $reason = 'تصحيح رقم الحجز'): array
    {
        return $this->correction->correct($this->staffSession, $publicId, $version, $key, $input, $reason);
    }

    /** Every table and row a correction writes, so a refusal can prove it wrote nothing. */
    private function state(): array
    {
        return [
            'tickets' => $this->database->table('air_tickets')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'lines' => $this->database->table('ticket_fare_lines')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'revisions' => $this->database->table('reservation_revisions')->count(), 'commands' => $this->database->table('command_attempts')->count(),
            'audit' => $this->database->table('audit_events')->where('event_type', TicketCorrection::EVENT)->count(),
            'outbox' => $this->database->table('outbox_events')->where('event_type', TicketCorrection::EVENT)->count(),
            'notices' => $this->database->table('finance_notifications')->orderBy('id')->pluck('payload_snapshot')->all(),
            'recipients' => $this->database->table('finance_recipients')->count(), 'frozen' => $this->database->table('finance_notification_attachments')->count(),
        ];
    }

    private function refused(callable $action, string $exception, ?string $field = null): void
    {
        $state = $this->state();
        try {
            $action();
            $this->fail('The correction must be refused.');
        } catch (AuthorizationException|ValidationException $error) {
            $this->assertInstanceOf($exception, $error);
            if ($field !== null) {
                $this->assertArrayHasKey($field, $error->errors(), json_encode($error->errors(), JSON_UNESCAPED_UNICODE));
            }
        }
        $this->assertSame($state, $this->state());
        $this->assertSame(0, $this->database->transactionLevel());
    }

    public function test_only_an_existing_installment_can_keep_installment(): void
    {
        $this->staffOf('department_head');
        $input = ['payment_status' => 'installment', 'notes' => 'Legacy'];
        $this->refused(fn () => $this->created($input), ValidationException::class, 'payment_status');
        $id = $this->created();
        $this->refused(fn () => $this->correct($id, $this->input($input)), ValidationException::class, 'payment_status');
        $row = $this->database->table('air_tickets')->where('public_id', $id);
        $row->update(['payment_status' => 'installment', 'cash_method' => null, 'cash_location' => null]);
        $this->correct($id, $this->input($input));
        $this->assertSame('installment', $row->sole()->payment_status);
    }

    public function test_legacy_cash_correction_preserves_unknown_and_cannot_erase_a_recorded_method(): void
    {
        $this->staffOf('department_head');
        $id = $this->created();
        $row = $this->database->table('air_tickets')->where('public_id', $id);
        $row->update(['cash_method' => null]);
        $this->correct($id, $this->input(['cash_method' => null, 'notes' => 'Legacy']));
        $this->assertNull($row->sole()->cash_method);
        $this->refused(fn () => $this->correct($id, $this->input(['cash_method' => null, 'cash_location' => 'uae']), 2, 'ticket-correct-move'), ValidationException::class, 'cash_method');
        $this->correct($id, $this->input(['cash_method' => 'transfer', 'cash_channel' => 'fib']), 2, 'ticket-correct-transfer');
        $this->assertSame('fib', $row->sole()->cash_channel);
        $this->refused(fn () => $this->correct($id, $this->input(['cash_method' => null]), 3, 'ticket-correct-erase'), ValidationException::class, 'cash_method');
        $this->correct($id, $this->input(['payment_status' => 'on_account']), 3, 'ticket-correct-account');
        $ticket = $row->sole();
        $this->assertSame(['on_account', null, null, null], [$ticket->payment_status, $ticket->cash_location, $ticket->cash_method, $ticket->cash_channel]);
    }

    public function test_head_correction_stores_row_lines_revision_command_audit_outbox_and_linked_notice_together(): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created();
        $before = $this->database->table('air_tickets')->where('public_id', $publicId)->sole();
        $creationNotice = $this->database->table('finance_notifications')->sole();

        $result = $this->correct($publicId, $this->input(['pnr' => 'ZZ99YY', 'adult_count' => '3', 'notes' => 'تعديل']));
        $this->assertSame(['public_id' => $publicId, 'version' => 2, 'replayed' => false], $result);

        $after = $this->database->table('air_tickets')->where('id', $before->id)->sole();
        foreach (['public_id', 'creator_user_id', 'department_id', 'created_at', 'creation_command_id', 'supplier_name_snapshot'] as $field) {
            $this->assertSame($before->$field, $after->$field, $field);
        }
        $this->assertSame(['ZZ99YY', 2, 3, '350.000', '310.000'], [$after->pnr, (int) $after->version, (int) $after->adult_count, $after->total_sale_amount, $after->total_cost_amount]);
        $this->assertSame(['adult' => 3, 'child' => 1], $this->database->table('ticket_fare_lines')->where('air_ticket_id', $before->id)->pluck('passenger_count_snapshot', 'passenger_category')->map(fn ($count): int => (int) $count)->all());

        $revision = $this->database->table('reservation_revisions')->sole();
        $command = $this->database->table('command_attempts')->where('id', $revision->command_id)->sole();
        $this->assertSame([1, 2, $this->staff['id'], 'تصحيح رقم الحجز', $after->updated_at], [(int) $revision->from_version, (int) $revision->to_version, (int) $revision->actor_user_id, $revision->reason, $revision->created_at]);
        $this->assertSame(['pnr', 'adult_count', 'total_sale_amount', 'total_cost_amount', 'notes', 'fare_lines'], json_decode($revision->changed_fields, true));
        $old = json_decode($revision->before_snapshot, true);
        $new = json_decode($revision->after_snapshot, true);
        $this->assertSame(['AB12CD', 'ZZ99YY'], [$old['pnr'], $new['pnr']]);
        $this->assertSame($old['files'], $new['files']);
        // Additive S-06-U1 contract: the scan status seen by the revision is the only proof a later removal may rely on.
        $this->assertSame(['id', 'name', 'scan_status'], array_keys($new['files'][0]));
        $this->assertSame('pending_scan', $new['files'][0]['scan_status']);
        foreach (['storage_key', 'sha256', 'password', 'session', 'token'] as $secret) {
            $this->assertStringNotContainsString($secret, $revision->before_snapshot.$revision->after_snapshot);
        }
        $this->assertSame(['completed', 'reservation_revision', (int) $revision->id, 'air_ticket:'.$before->id], [$command->state, $command->result_kind, (int) $command->result_id, $command->scope_key]);
        $this->assertStringNotContainsString('ZZ99YY', json_encode($command));
        $audit = json_decode($this->database->table('audit_events')->where('event_type', TicketCorrection::EVENT)->sole()->after_json, true);
        $this->assertSame([(int) $revision->id, 1, 2], [$audit['revision_id'], $audit['from_version'], $audit['version']]);
        $this->assertStringNotContainsString('تصحيح', json_encode($audit, JSON_UNESCAPED_UNICODE));
        $outbox = $this->database->table('outbox_events')->where('event_type', TicketCorrection::EVENT)->sole();
        $this->assertSame('air_tickets:'.$before->id.':v2', $outbox->payload_ref);

        // The creation notice is untouched; the correction notice links it and waits for the same pending files.
        $this->assertEquals($creationNotice, $this->database->table('finance_notifications')->where('id', $creationNotice->id)->sole());
        $notice = $this->database->table('finance_notifications')->where('id', '<>', $creationNotice->id)->sole();
        $this->assertSame(['approved_change', 2, (int) $creationNotice->id, 'queued', null, 'air_ticket:'.$before->id.':v2:approved_change'],
            [$notice->event_type, (int) $notice->record_version, (int) $notice->previous_notification_id, $notice->status, $notice->next_attempt_at, $notice->event_key]);
        $payload = json_decode($notice->payload_snapshot, true);
        $this->assertSame(['before' => 'AB12CD', 'after' => 'ZZ99YY'], $payload['changes']['pnr']);
        $this->assertSame(['تصحيح رقم الحجز', 1, 2, (int) $revision->id], [$payload['reason'], $payload['previous_version'], $payload['record_version'], $payload['revision_id']]);
        $this->assertSame('ZZ99YY', $payload['record']['pnr']);
        $this->assertArrayNotHasKey('flight_at_utc', $payload['changes']);
        $this->assertSame(1, $this->database->table('finance_recipients')->where('finance_notification_id', $notice->id)->count());
        $this->assertSame(1, $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notice->id)->count());
        $this->assertTrue(FinanceNotifications::ticketNoticeBacked($notice));
        $this->assertFalse(FinanceNotifications::ticketNoticeBacked((object) ['event_type' => 'approved_change', 'record_version' => 3, 'air_ticket_id' => $before->id]));
        $this->assertSame((int) $notice->id, (int) app(TicketRequests::class)->detail($this->staffSession, $publicId)->finance->id);
    }

    public static function transitions(): array
    {
        return [
            'issued to change totals' => [[], ['operation_type' => 'change', 'fare_mode' => 'total_only', 'total_sale_amount' => '500', 'total_cost_amount' => '420.5'], 'total_only', 0],
            'issued to split with infant' => [[], ['operation_type' => 'split', 'infant_count' => '1', 'infant_unit_sale_amount' => '10', 'infant_unit_cost_amount' => '5'], 'per_category', 3],
            'issued to full refund' => [[], 'full_refund', 'total_only', 0],
            'issued to partial refund' => [[], 'partial_refund', 'total_only', 0],
            'refund back to issued lines' => ['full_refund', [], 'per_category', 2],
        ];
    }

    #[DataProvider('transitions')]
    public function test_every_operation_and_category_transition_recomputes_the_canonical_row_and_lines(array|string $from, array|string $to, string $mode, int $lines): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created(is_string($from) ? $this->refund($from) : $from);
        $this->correct($publicId, $this->input(is_string($to) ? $this->refund($to) : $to));
        $ticket = $this->database->table('air_tickets')->where('public_id', $publicId)->sole();
        $operation = is_string($to) ? $to : ($to['operation_type'] ?? 'issued');
        $this->assertSame([$operation, $mode, 2], [$ticket->operation_type, $ticket->fare_mode, (int) $ticket->version]);
        $this->assertSame($lines, $this->database->table('ticket_fare_lines')->where('air_ticket_id', $ticket->id)->count());
        $refund = is_string($to);
        $this->assertSame($refund ? ['0.000', '0.000', '75.250', '80.000'] : ['0.000', '0.000'], $refund
            ? [$ticket->total_sale_amount, $ticket->total_cost_amount, $ticket->refund_to_customer, $ticket->refund_from_supplier]
            : [$ticket->refund_to_customer, $ticket->refund_from_supplier]);
        $this->assertSame('approved_change', $this->database->table('finance_notifications')->orderByDesc('id')->first()->event_type);
    }

    public function test_replay_conflict_stale_noop_and_reason_rules(): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created();
        $first = $this->input(['pnr' => 'ZZ99YY']);
        $this->correct($publicId, $first);
        $this->correct($publicId, $this->input(['pnr' => 'QQ11WW']), 2, 'ticket-correct-0002');

        // The same actor, key and payload return the committed result even after the next version; nothing is added.
        $state = $this->state();
        $this->assertSame(['public_id' => $publicId, 'version' => 2, 'replayed' => true], $this->correct($publicId, $first));
        $this->assertSame($state, $this->state());
        $this->refused(fn () => $this->correct($publicId, $this->input(['pnr' => 'OTHER1'])), ValidationException::class, 'idempotency_key');
        $this->refused(fn () => $this->correct($publicId, $first, 1, 'ticket-correct-0003'), ValidationException::class, 'expected_version');
        $this->refused(fn () => $this->correct($publicId, $this->input(['pnr' => 'QQ11WW', 'customer_name' => '  Ali   Hassan ']), 3, 'ticket-correct-0004'), ValidationException::class, 'correction');
        foreach (['', "   \n ", str_repeat('س', TicketCorrection::REASON_MAX + 1), "سبب\u{202E}", ['array'], null] as $reason) {
            $this->refused(fn () => $this->correct($publicId, $this->input(['pnr' => 'NEW123']), 3, 'ticket-correct-0005', $reason), ValidationException::class, 'reason');
        }
        $this->refused(fn () => $this->correct($publicId, $this->input(['pnr' => 'NEW123']), 3, 'bad'), ValidationException::class, 'idempotency_key');
        $this->assertSame(3, (int) $this->database->table('air_tickets')->where('public_id', $publicId)->value('version'));
        $this->assertSame(2, $this->database->table('reservation_revisions')->count());
    }

    public function test_employee_who_created_the_ticket_cannot_correct_it(): void
    {
        $this->staffOf('employee');
        $publicId = $this->created();
        $this->refused(fn () => $this->correct($publicId, $this->input(['pnr' => 'ZZ99YY'])), AuthorizationException::class);
        $this->refused(fn () => $this->correct($publicId, ['public_id' => 'x'], 1, 'bad', null), AuthorizationException::class);
    }

    /** A fresh authenticated HR session (valid role and department) is refused by the head-only check, not by a stale session. */
    public function test_authenticated_hr_cannot_correct(): void
    {
        $this->activeStaff('hr');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->refused(fn () => $this->correct('TKT-2026-000001', ['pnr' => 'x']), AuthorizationException::class);
    }

    /** The same still-valid head session, but heading a non-RESERVATIONS department, is refused before any ticket lookup. */
    public function test_authenticated_head_of_another_department_cannot_correct(): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'VISA']);
        $this->refused(fn () => $this->correct($publicId, $this->input(['pnr' => 'ZZ99YY'])), AuthorizationException::class);
    }

    /** Regression: files scanned and made available before the correction still release the later correction notice. */
    public function test_correction_after_files_were_already_available_prepares_and_delivers_without_rescanning(): void
    {
        require_once __DIR__.'/FinanceDeliveryTest.php';
        $this->staffOf('department_head');
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('mail.from', ['address' => 'crm-sender@example.test', 'name' => 'Caesar CRM']);
        $smtp = new FinanceSmtpStream;
        $smtp->setTimeout(30);
        Mail::purge('smtp');
        $this->ticketTransport = new EsmtpTransport('127.0.0.1', 2525, false, null, null, $smtp);
        Mail::mailer('smtp')->setSymfonyTransport($this->ticketTransport);

        $publicId = $this->created();
        $this->database->table('reservation_attachments')->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->assertSame(['prepared' => 1, 'waiting' => 0], app(TicketFinancePreparation::class)->prepare());
        $worker = app(FinanceDelivery::class);
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $file = $this->database->table('reservation_attachments')->sole(['scanned_at', 'available_at']);

        // The fake database clock moves on, so the correction notice is written strictly after the file became available.
        $this->database->statement('SET timestamp = UNIX_TIMESTAMP() + 5');
        $this->correct($publicId, $this->input(['pnr' => 'ZZ99YY']));
        $notice = $this->database->table('finance_notifications')->where('event_type', 'approved_change')->sole();
        $this->assertGreaterThan($file->available_at, $notice->created_at);
        $this->assertNull($notice->next_attempt_at);
        $this->assertSame(['prepared' => 1, 'waiting' => 0], app(TicketFinancePreparation::class)->prepare());
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertSame((array) $file, (array) $this->database->table('reservation_attachments')->sole(['scanned_at', 'available_at']));
        $this->assertCount(2, $smtp->accepted);
        $this->assertStringContainsString('ZZ99YY', quoted_printable_decode($smtp->accepted[1][1]));
        $this->assertSame(['delivered', 'delivered'], $this->database->table('finance_notifications')->orderBy('id')->pluck('status')->all());
    }

    public function test_pending_scan_files_still_hold_the_correction_notice(): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created();
        $this->correct($publicId, $this->input(['pnr' => 'ZZ99YY']));
        $this->assertSame(['prepared' => 0, 'waiting' => 2], app(TicketFinancePreparation::class)->prepare());
        $this->assertSame(0, $this->database->table('finance_notifications')->whereNotNull('next_attempt_at')->count());
    }

    public function test_head_cannot_correct_a_ticket_of_another_department(): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created();
        $other = app(Departments::class)->createForOwner($this->session, [
            'code' => 'OTHER', 'name_ar' => 'قسم آخر', 'name_en' => 'Other department', 'display_order' => 2,
        ]);
        $this->database->table('air_tickets')->where('public_id', $publicId)->update(['department_id' => $other]);
        $this->refused(fn () => $this->correct($publicId, $this->input(['pnr' => 'ZZ99YY'])), AuthorizationException::class);
        $this->refused(fn () => $this->correct('TKT-2026-999999', $this->input(['pnr' => 'ZZ99YY'])), AuthorizationException::class);
    }

    public function test_retained_inactive_supplier_is_kept_but_a_changed_supplier_must_be_active(): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created();
        $this->database->table('reservation_suppliers')->where('id', $this->supplier)->update(['status' => 'inactive', 'name_ar' => 'اسم لاحق']);
        $inactive = $this->supplier('مورد موقوف', 'inactive');
        $this->refused(fn () => $this->correct($publicId, $this->input(['supplier_id' => (string) $inactive])), ValidationException::class, 'supplier_id');
        $this->correct($publicId, $this->input(['pnr' => 'ZZ99YY']));
        $this->assertSame('مورد الطيران', $this->database->table('air_tickets')->where('public_id', $publicId)->value('supplier_name_snapshot'));

        $active = $this->supplier('مورد جديد', 'active');
        $this->correct($publicId, $this->input(['pnr' => 'ZZ99YY', 'supplier_id' => (string) $active]), 2, 'ticket-correct-0002');
        $this->assertSame([$active, 'مورد جديد'], array_values(array_map(fn ($value) => is_numeric($value) ? (int) $value : $value,
            (array) $this->database->table('air_tickets')->where('public_id', $publicId)->first(['supplier_id', 'supplier_name_snapshot']))));
        $changes = json_decode($this->database->table('finance_notifications')->orderByDesc('id')->value('payload_snapshot'), true)['changes'];
        $this->assertSame(['before' => $this->supplier, 'after' => $active], $changes['supplier_id']);
    }

    public static function failures(): array
    {
        return ['revision' => ['insert into `reservation_revisions`'], 'lines' => ['insert into `ticket_fare_lines`'], 'audit' => ['insert into `audit_events`'],
            'outbox' => ['insert into `outbox_events`'], 'notice' => ['insert into `finance_notifications`'], 'frozen file' => ['insert into `finance_notification_attachments`']];
    }

    #[DataProvider('failures')]
    public function test_any_failed_write_including_finance_rolls_back_the_whole_correction(string $statement): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created();
        $state = $this->state();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed, $statement): void {
            if ($armed && str_starts_with($query, $statement)) {
                $armed = false;
                throw new QueryException('mariadb', $query, [], new RuntimeException('injected failure'));
            }
        });
        try {
            $this->correct($publicId, $this->input(['pnr' => 'ZZ99YY', 'adult_count' => '3']));
            $this->fail('The injected failure must surface.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('injected failure', $error->getMessage());
        }
        $this->assertFalse($armed);
        $this->assertSame($state, $this->state());
        // The same key then succeeds: nothing of the failed attempt was kept.
        $this->assertSame(2, $this->correct($publicId, $this->input(['pnr' => 'ZZ99YY', 'adult_count' => '3']))['version']);
    }

    public function test_missing_correction_recipients_refuses_without_writing(): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created();
        $this->database->table('finance_routes')->where('event_type', 'approved_change')->delete();
        $this->refused(fn () => $this->correct($publicId, $this->input(['pnr' => 'ZZ99YY'])), ValidationException::class, 'finance_recipients');
    }

    /** Test fixture only: a future scanner's coherent state; the application has no command that marks a file clean. */
    public function test_correction_notice_waits_for_real_file_readiness_then_sends_its_frozen_comparison(): void
    {
        require_once __DIR__.'/FinanceDeliveryTest.php';
        $this->staffOf('department_head');
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('mail.from', ['address' => 'crm-sender@example.test', 'name' => 'Caesar CRM']);
        $smtp = new FinanceSmtpStream;
        $smtp->setTimeout(30);
        Mail::purge('smtp');
        $this->ticketTransport = new EsmtpTransport('127.0.0.1', 2525, false, null, null, $smtp);
        Mail::mailer('smtp')->setSymfonyTransport($this->ticketTransport);

        $publicId = $this->created();
        $this->correct($publicId, $this->input(['pnr' => 'ZZ99YY']));
        $worker = app(FinanceDelivery::class);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertSame(['prepared' => 0, 'waiting' => 2], app(TicketFinancePreparation::class)->prepare());
        $this->assertSame(0, $this->database->table('finance_delivery_attempts')->count());

        $this->database->table('reservation_attachments')->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->assertSame(['prepared' => 2, 'waiting' => 0], app(TicketFinancePreparation::class)->prepare());
        $this->assertSame(['delivered' => 2, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $wires = array_map(fn (array $accepted): string => quoted_printable_decode($accepted[1]), $smtp->accepted);
        $this->assertCount(2, $wires);
        $this->assertSame(1, count(array_filter($wires, fn (string $wire): bool => str_contains($wire, 'AB12CD') && str_contains($wire, 'ZZ99YY'))));
        $this->assertSame(['delivered', 'delivered'], $this->database->table('finance_notifications')->orderBy('id')->pluck('status')->all());
    }

    private function file(string $name = 'new.pdf', string $type = 'pdf'): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, TicketPendingUploadsTest::bytes($type));

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }

    private function correctFiles(string $publicId, mixed $remove, array $add, int $version = 1, string $key = 'ticket-files-0001', array $input = []): array
    {
        return $this->correction->correct($this->staffSession, $publicId, $version, $key, $this->input($input), 'تبديل الملف', ['remove' => $remove, 'attachments' => $add]);
    }

    /** Private bytes on the attachment disk, so cleanup can prove only invocation-owned copies were ever removed. */
    private function disk(): array
    {
        $files = Storage::disk(TicketPendingUploads::DISK)->allFiles();
        sort($files);

        return $files;
    }

    public function test_file_only_replacement_removes_logically_adds_pending_and_replays_after_removal(): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created();
        $old = $this->database->table('reservation_attachments')->sole();
        $creationNotice = $this->database->table('finance_notifications')->sole();
        $new = $this->file();

        $this->assertSame(['public_id' => $publicId, 'version' => 2, 'replayed' => false], $this->correctFiles($publicId, [(string) $old->id], [$new]));
        $revision = $this->database->table('reservation_revisions')->sole();
        $removed = $this->database->table('reservation_attachments')->where('id', $old->id)->sole();
        $this->assertSame(['removed', $revision->created_at, $this->staff['id'], $old->storage_key, $old->sha256, $old->size_bytes, $old->created_at],
            [$removed->scan_status, $removed->removed_at, (int) $removed->removed_by_user_id, $removed->storage_key, $removed->sha256, $removed->size_bytes, $removed->created_at]);
        $added = $this->database->table('reservation_attachments')->where('id', '<>', $old->id)->sole();
        $this->assertSame(['pending_scan', null, null, 'new.pdf'], [$added->scan_status, $added->scanned_at, $added->removed_at, $added->original_name]);
        $this->assertTrue(Storage::disk(TicketPendingUploads::DISK)->exists($old->storage_key), 'old bytes are never deleted');
        $this->assertSame(['files'], json_decode($revision->changed_fields, true));
        $this->assertSame([['id' => (int) $old->id, 'name' => 'ticket.png', 'scan_status' => 'pending_scan']], json_decode($revision->before_snapshot, true)['files']);
        $this->assertSame([['id' => (int) $added->id, 'name' => 'new.pdf', 'scan_status' => 'pending_scan']], json_decode($revision->after_snapshot, true)['files']);

        $notice = $this->database->table('finance_notifications')->where('id', '<>', $creationNotice->id)->sole();
        $payload = json_decode($notice->payload_snapshot, true);
        $this->assertSame(['before' => ['ticket.png'], 'after' => ['new.pdf']], $payload['changes']['attachments']);
        $this->assertSame([(int) $added->id], $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notice->id)->pluck('reservation_attachment_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame([(int) $old->id], $this->database->table('finance_notification_attachments')->where('finance_notification_id', $creationNotice->id)->pluck('reservation_attachment_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertEquals($creationNotice, $this->database->table('finance_notifications')->where('id', $creationNotice->id)->sole());

        // The committed retry replays after its removal and keeps no extra copy; a changed new file under the key is a conflict.
        $disk = $this->disk();
        $this->assertSame(['public_id' => $publicId, 'version' => 2, 'replayed' => true], $this->correctFiles($publicId, [(string) $old->id], [$this->file()]));
        $this->assertSame($disk, $this->disk());
        $this->refused(fn () => $this->correctFiles($publicId, [(string) $old->id], [$this->file('new.png', 'png')]), ValidationException::class, 'idempotency_key');
        $this->assertSame($disk, $this->disk());

        // An attachment-only no-op is refused: nothing to remove or add and identical fields.
        $this->refused(fn () => $this->correctFiles($publicId, [], [], 2, 'ticket-files-0002'), ValidationException::class, 'correction');
    }

    public function test_file_count_and_removal_id_rules_refuse_without_writing_or_staging(): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created();
        $only = (string) $this->database->table('reservation_attachments')->value('id');
        $disk = $this->disk();
        $this->refused(fn () => $this->correctFiles($publicId, [$only], []), ValidationException::class, 'attachments');
        $this->refused(fn () => $this->correctFiles($publicId, [], array_map(fn (): UploadedFile => $this->file(), range(1, 10))), ValidationException::class, 'attachments');
        foreach ([[$only, $only], ['0'], ['01'], [' 1'], 'x', [[$only]], ['a' => $only], [1.5], ['99999999999999999999']] as $malformed) {
            $this->refused(fn () => $this->correctFiles($publicId, $malformed, [$this->file()]), ValidationException::class, 'remove_attachments');
        }
        $this->refused(fn () => $this->correctFiles($publicId, ['999999'], [$this->file()]), ValidationException::class, 'remove_attachments');

        // A file of another ticket, and a file already removed, are refused rather than ignored.
        $second = $this->created(['pnr' => 'SECOND']);
        $foreign = (string) $this->database->table('reservation_attachments')->where('id', '<>', $only)->value('id');
        $this->refused(fn () => $this->correctFiles($publicId, [$foreign], [$this->file()]), ValidationException::class, 'remove_attachments');
        $this->correctFiles($second, [$foreign], [$this->file()], 1, 'ticket-files-0009', ['pnr' => 'SECOND']);
        $this->refused(fn () => $this->correctFiles($second, [$foreign], [$this->file('other.pdf')], 2, 'ticket-files-0010', ['pnr' => 'SECOND']), ValidationException::class, 'remove_attachments');
        $this->assertSame(1, $this->database->table('reservation_revisions')->count());
        $this->assertCount(count($disk) + 2, $this->disk());

        // Nine added to one active reaches the ten-file maximum exactly.
        $this->correctFiles($publicId, [], array_map(fn (int $n): UploadedFile => $this->file('n'.$n.'.pdf'), range(1, 9)), 1, 'ticket-files-0011');
        $this->assertSame(10, $this->database->table('reservation_attachments')->where('air_ticket_id', $this->database->table('air_tickets')->where('public_id', $publicId)->value('id'))->whereNull('removed_at')->count());
    }

    public function test_failed_save_discards_only_new_staged_bytes_and_keeps_old_bytes(): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created();
        $old = $this->database->table('reservation_attachments')->sole();
        $state = $this->state();
        $disk = $this->disk();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `reservation_revisions`')) {
                $armed = false;
                throw new QueryException('mariadb', $query, [], new RuntimeException('injected failure'));
            }
        });
        try {
            $this->correctFiles($publicId, [(string) $old->id], [$this->file()]);
            $this->fail('The injected failure must surface.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('injected failure', $error->getMessage());
        }
        $this->assertSame($state, $this->state());
        $this->assertSame($disk, $this->disk());
        $this->assertSame((array) $old, (array) $this->database->table('reservation_attachments')->sole());
        $this->assertSame(2, $this->correctFiles($publicId, [(string) $old->id], [$this->file()])['version']);
    }

    /**
     * D-194 with proof: a removed file keeps serving the notice written before its removal only when the removing revision saw
     * it available. Pending or quarantined at removal never qualifies, even with an older availability time, and a later scan
     * finding blocks it again.
     */
    public function test_removed_file_serves_earlier_notices_only_with_the_removal_proof(): void
    {
        $this->staffOf('department_head');
        $message = app(FinanceMessage::class);
        $ready = fn (object $notice): bool => $message->ticketFilesReady($notice);
        $scenarios = [];
        foreach (['available', 'pending_scan', 'quarantined'] as $index => $status) {
            $publicId = $this->created(['pnr' => 'PNR00'.$index]);
            $ticketId = (int) $this->database->table('air_tickets')->where('public_id', $publicId)->value('id');
            $times = $status === 'pending_scan' ? [] : ['scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')];
            $this->database->table('reservation_attachments')->where('air_ticket_id', $ticketId)->update(['scan_status' => $status] + $times);
            $scenarios[$status] = [$publicId, $ticketId, $this->database->table('finance_notifications')->where('air_ticket_id', $ticketId)->sole(['id', 'air_ticket_id'])];
        }
        $this->assertTrue($ready($scenarios['available'][2]));
        $this->database->statement('SET timestamp = UNIX_TIMESTAMP() + 5');
        foreach ($scenarios as $status => [$publicId, $ticketId]) {
            $file = (string) $this->database->table('reservation_attachments')->where('air_ticket_id', $ticketId)->value('id');
            $this->correctFiles($publicId, [$file], [$this->file()], 1, 'ticket-proof-'.str_replace('_', '-', $status), ['pnr' => $this->database->table('air_tickets')->where('id', $ticketId)->value('pnr')]);
        }
        $this->database->statement('SET timestamp = UNIX_TIMESTAMP() + 10');

        $this->assertTrue($ready($scenarios['available'][2]), 'the earlier notice still sends its historical available file');
        $this->assertFalse($ready($scenarios['pending_scan'][2]), 'pending at removal is never emailable');
        $this->assertFalse($ready($scenarios['quarantined'][2]), 'quarantined at removal is never emailable, whatever the timestamps');
        $this->assertSame(['prepared' => 1, 'waiting' => 5], app(TicketFinancePreparation::class)->prepare());
        $this->assertNotNull($this->database->table('finance_notifications')->where('id', $scenarios['available'][2]->id)->value('next_attempt_at'));
        foreach ($scenarios as [, $ticketId]) {
            // Each correction notice freezes only its new pending file and waits.
            $notice = $this->database->table('finance_notifications')->where('air_ticket_id', $ticketId)->where('event_type', 'approved_change')->sole(['id', 'air_ticket_id']);
            $this->assertFalse($ready($notice));
            $this->assertSame(1, $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notice->id)->count());
        }

        // A later scan finding after removal blocks the historical file again.
        $this->database->table('reservation_attachments')->where('air_ticket_id', $scenarios['available'][1])->where('scan_status', 'removed')
            ->update(['scanned_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->assertFalse($ready($scenarios['available'][2]));
    }
}
