<?php

namespace Tests\Feature;

use App\Finance\FinanceDelivery;
use App\Finance\FinanceManualRetry;
use App\Identity\StaffLogin;
use App\Identity\StaffSessions;
use App\Organization\Departments;
use App\Reservations\TicketCreation;
use App\Reservations\TicketFinancePreparation;
use App\Reservations\TicketNumbers;
use App\Reservations\TicketPendingUploads;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Process\Process;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * Real MariaDB ticket creation without an outer test transaction: the TKT reservation commits independently.
 * Test-owned rows are removed and the disposable counter restored before the shared staff/Owner fixture cleanup.
 * Files are staged on a disposable private disk root that is deleted afterwards.
 */
class TicketCreationTest extends StaffSetupTestCase
{
    private const TABLES = ['user_notifications', 'notification_events', 'finance_manual_retries', 'finance_delivery_attempts', 'finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_attachments', 'ticket_fare_lines', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private TicketCreation $creation;

    private int $supplier;

    private string $files;

    private ?EsmtpTransport $ticketTransport = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->assertSame('1', $this->nextNumber());
        $this->files = sys_get_temp_dir().'/crm-ticket-create-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.reservation_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
        $this->creation = app(TicketCreation::class);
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

    /** Reuse the existing scripted SMTP server, not its test case: no network connection or business service is mocked. */
    private function smtp(): FinanceSmtpStream
    {
        require_once __DIR__.'/FinanceDeliveryTest.php';
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('mail.from', ['address' => 'crm-sender@example.test', 'name' => 'Caesar CRM']);
        config()->set('finance.delivery_delays', [0, 1, 1]);
        $smtp = new FinanceSmtpStream;
        $smtp->setTimeout(30);
        Mail::purge('smtp');
        $this->ticketTransport = new EsmtpTransport('127.0.0.1', 2525, false, null, null, $smtp);
        Mail::mailer('smtp')->setSymfonyTransport($this->ticketTransport);

        return $smtp;
    }

    /** Test fixture only: a future scanner's coherent state; the application has no command that marks a file clean. */
    private function readyFiles(): void
    {
        $this->database->table('reservation_attachments')->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(TicketFinancePreparation::class)->prepare();
    }

    public static function financeOperations(): array
    {
        return [['issued'], ['change'], ['split'], ['full_refund'], ['partial_refund']];
    }

    #[DataProvider('financeOperations')]
    public function test_worker_sends_the_frozen_ticket_and_files_only_after_readiness(string $operation): void
    {
        $this->creator();
        $smtp = $this->smtp();
        $input = in_array($operation, ['full_refund', 'partial_refund'], true) ? $this->refundInput('75.25', '80') : $this->input();
        $input['operation_type'] = $operation;
        $this->create($this->staffSession, $this->key(), $input);
        $worker = app(FinanceDelivery::class);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertSame(0, $this->database->table('finance_delivery_attempts')->count());
        $this->assertCount(0, $smtp->accepted);

        // Later changes of a record/name must not rewrite the frozen email being delivered.
        $this->database->table('air_tickets')->update(['customer_name' => 'Changed after snapshot', 'pnr' => 'NEWPNR']);
        $this->readyFiles();
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertCount(1, $smtp->accepted);
        $wire = $smtp->accepted[0][1];
        $this->assertSame('finance@example.test', $smtp->accepted[0][0]);
        $this->assertStringContainsString('ab12Cd', $wire);
        $this->assertStringNotContainsString('NEWPNR', $wire);
        $this->assertStringContainsString(base64_encode(TicketPendingUploadsTest::bytes('png')), preg_replace('/\s+/', '', $wire));
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertCount(1, $smtp->accepted);
        $this->assertSame(1, $this->database->table('finance_notifications')->count());
        $this->assertSame('delivered', $this->database->table('finance_notifications')->sole()->status);
    }

    public function test_unknown_ticket_delivery_is_never_automatically_sent_again(): void
    {
        $this->creator();
        $smtp = $this->smtp();
        $smtp->replies['.'] = null;
        $this->create($this->staffSession, $this->key(), $this->input());
        $this->readyFiles();
        $worker = app(FinanceDelivery::class);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 1], $worker->deliverDue());
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertSame(1, $smtp->dataCount);
        $this->assertSame(1, $this->database->table('finance_delivery_attempts')->count());
    }

    public function test_head_manual_retry_reuses_the_failed_ticket_notice_and_resolves_its_alert(): void
    {
        $this->creator('department_head');
        $smtp = $this->smtp();
        $smtp->replies['.'] = "550 rejected\r\n";
        $this->create($this->staffSession, $this->key(), $this->input());
        $this->readyFiles();
        $worker = app(FinanceDelivery::class);
        foreach (range(1, 3) as $attempt) {
            $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $worker->deliverDue());
            $this->database->statement('SET timestamp = UNIX_TIMESTAMP() + 2');
        }
        $notice = $this->database->table('finance_notifications')->sole();
        $this->assertSame('failed_attention', $notice->status);
        $this->assertSame('reservations', $this->database->table('notification_events')->sole()->source_module);
        $retry = app(FinanceManualRetry::class);
        $first = $retry->head($this->staffSession, 'ticket-finance-manual-0001', (int) $notice->id);
        $this->assertFalse($first['replayed']);
        $this->assertTrue($retry->head($this->staffSession, 'ticket-finance-manual-0001', (int) $notice->id)['replayed']);
        $smtp->replies['.'] = "250 accepted\r\n";
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertSame(1, $this->database->table('finance_notifications')->count());
        $this->assertSame(4, $this->database->table('finance_delivery_attempts')->count());
        $this->assertSame('resolved', $this->database->table('notification_events')->sole()->state);
    }

    /** The real service with one valid PNG unless a test passes its own files; the service itself has no default. */
    private function create(Session $session, string $key, array $input, mixed $files = null): array
    {
        return $this->creation->create($session, $key, $input, $files ?? [$this->upload()]);
    }

    private function upload(string $name = 'ticket.png', string $type = 'png'): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, TicketPendingUploadsTest::bytes($type));

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }

    private function stored(): int
    {
        return count(Storage::disk(TicketPendingUploads::DISK)->allFiles());
    }

    /** Active staff of an active RESERVATIONS department with an authenticated session, and one active supplier. */
    private function creator(string $role = 'employee'): void
    {
        $this->activeStaff($role);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        // D-087: creation freezes a finance notice, so the department needs an effective request recipient first.
        $this->database->table('finance_routes')->insert([
            'department_id' => $this->staff['department'], 'event_type' => 'request', 'email_address' => 'finance@example.test',
            'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
        ]);
        $this->supplier = $this->database->table('reservation_suppliers')->insertGetId([
            'name_ar' => 'مورد الطيران', 'name_en' => 'Air supplier', 'normalized_name' => 'مورد الطيران', 'status' => 'active',
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function input(array $overrides = []): array
    {
        return array_replace([
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'cash_channel' => null,
            'customer_type' => 'cash_customer', 'customer_name' => '  Ali   Hassan ', 'passenger_name' => 'Ali Hassan',
            'pnr' => 'ab12Cd', 'supplier_id' => (string) $this->supplier, 'currency' => 'USD', 'flight_datetime' => '2026-11-01T14:30',
            'fare_mode' => 'total_only', 'adult_count' => '1', 'child_count' => '0', 'infant_count' => '0',
            'total_sale_amount' => '500', 'total_cost_amount' => '420.5',
        ], $overrides);
    }

    private function refundInput(string $toCustomer, string $fromSupplier): array
    {
        $input = $this->input(['operation_type' => 'full_refund', 'refund_to_customer' => $toCustomer, 'refund_from_supplier' => $fromSupplier]);
        unset($input['fare_mode'], $input['total_sale_amount'], $input['total_cost_amount']);

        return $input;
    }

    private function key(string $suffix = '1'): string
    {
        return 'ticket-key-'.str_pad($suffix, 8, '0', STR_PAD_LEFT);
    }

    private function number(int $value): string
    {
        return 'TKT-'.$this->database->selectOne('SELECT YEAR(UTC_TIMESTAMP()) AS year')->year.'-'.str_pad((string) $value, 6, '0', STR_PAD_LEFT);
    }

    private function nextNumber(): string
    {
        return (string) $this->database->table('ticket_sequences')->where('id', 1)->value('next_value');
    }

    private function counts(): array
    {
        return array_map(fn (string $table): int => $this->database->table($table)->count(), ['ticket_fare_lines' => 'ticket_fare_lines', 'air_tickets' => 'air_tickets', 'command_attempts' => 'command_attempts'])
            + ['audit' => $this->database->table('audit_events')->where('event_type', 'air_ticket.created')->count(),
                'outbox' => $this->database->table('outbox_events')->where('event_type', 'air_ticket.created')->count(),
                'attachments' => $this->database->table('reservation_attachments')->count()];
    }

    private function refused(callable $action, string $exception, ?string $field = null): void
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
        $this->assertSame($next, $this->nextNumber(), 'A refused precheck must not consume a TKT number.');
        $this->assertSame($stored, $this->stored(), 'A refused precheck must not leave staged files.');
        $this->assertSame(0, $this->database->transactionLevel());
    }

    private function ticket(string $publicId): object
    {
        return $this->database->table('air_tickets')->where('public_id', $publicId)->sole();
    }

    private function audit(int $ticketId): array
    {
        return json_decode($this->database->table('audit_events')->where('event_type', 'air_ticket.created')->where('subject_id', $ticketId)->sole()->after_json, true);
    }

    public function test_employee_creates_one_linked_canonical_ticket_with_command_audit_and_outbox(): void
    {
        $this->creator();
        $this->assertSame(['public_id' => $this->number(1), 'replayed' => false], $this->create($this->staffSession, $this->key(), $this->input()));

        $ticket = $this->ticket($this->number(1));
        $user = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $now = $this->database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $this->assertEquals((object) [
            'id' => $ticket->id, 'public_id' => $this->number(1), 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'],
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'cash_channel' => null, 'customer_type' => 'cash_customer',
            'agent_rep_name' => null, 'customer_name' => 'Ali Hassan', 'passenger_name' => 'Ali Hassan', 'supplier_id' => $this->supplier,
            'supplier_name_snapshot' => 'مورد الطيران', 'pnr' => 'ab12Cd', 'booking_reference' => null, 'flight_at_utc' => '2026-11-01 11:30:00.000000', 'currency' => 'USD',
            'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only', 'total_sale_amount' => '500.000',
            'total_cost_amount' => '420.500', 'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000', 'notes' => null, 'version' => 1,
            'creation_command_id' => $ticket->creation_command_id, 'created_at' => $now, 'updated_at' => $now,
        ], $ticket);

        $command = $this->database->table('command_attempts')->sole();
        $this->assertSame([(int) $command->id, $this->staff['id'], 'air_ticket.create', 'new', $this->key(), 'completed', 'air_ticket', (int) $ticket->id, $now],
            [(int) $ticket->creation_command_id, (int) $command->actor_user_id, $command->command_type, $command->scope_key, $command->idempotency_key,
                $command->state, $command->result_kind, (int) $command->result_id, $command->completed_at]);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $command->payload_hash);
        $this->assertSame(0, $this->database->table('ticket_fare_lines')->count());

        $audit = $this->database->table('audit_events')->where('event_type', 'air_ticket.created')->sole();
        $this->assertSame([(int) $user->id, (int) $user->current_role_id, (int) $user->current_department_id, 'air_ticket', (int) $ticket->id, 'success'],
            [(int) $audit->actor_user_id, (int) $audit->actor_role_id, (int) $audit->actor_department_id, $audit->subject_type, (int) $audit->subject_id, $audit->result]);
        $this->assertSame(['public_id' => $this->number(1), 'operation_type' => 'issued', 'currency' => 'USD', 'version' => 1, 'loss_amount' => null, 'loss_confirmed' => false], $this->audit($ticket->id));
        $this->assertStringNotContainsString('Ali', $audit->after_json);

        $outbox = $this->database->table('outbox_events')->where('event_type', 'air_ticket.created')->sole();
        $this->assertSame(['air_ticket.created:'.$ticket->id, 'air_ticket', (int) $ticket->id, 'air_tickets:'.$ticket->id.':v1', 'queued', 0],
            [$outbox->event_key, $outbox->aggregate_kind, (int) $outbox->aggregate_id, $outbox->payload_ref, $outbox->state, (int) $outbox->attempt_count]);
        $notice = $this->database->table('finance_notifications')->sole();
        $this->assertSame([null, (int) $ticket->id, 1, (int) $this->staff['department'], $this->staff['id'], 'request', 'air_ticket:'.$ticket->id.':v1:request', 'queued', $now, null, null, null],
            [$notice->visa_request_id, (int) $notice->air_ticket_id, (int) $notice->record_version, (int) $notice->department_id, (int) $notice->creator_user_id,
                $notice->event_type, $notice->event_key, $notice->status, $notice->created_at, $notice->next_attempt_at, $notice->delivered_at, $notice->previous_notification_id]);
        $payload = json_decode($notice->payload_snapshot, true);
        $this->assertSame(['air_ticket', $this->number(1), '79.500', '2026-11-01 14:30', 'مورد الطيران', 'Air supplier', []],
            [$payload['module'], $payload['public_id'], $payload['record']['result_amount'], $payload['record']['flight_at_local'],
                $payload['record']['supplier_name_ar_snapshot'], $payload['record']['supplier_name_en_snapshot'], $payload['record']['fare_lines']]);
        $this->assertSame(['finance@example.test'], $this->database->table('finance_recipients')->where('finance_notification_id', $notice->id)->pluck('email_snapshot')->all());
        $this->assertSame(0, $this->database->table('finance_delivery_attempts')->count());
        $this->assertSame('2', $this->nextNumber());

        $file = $this->database->table('reservation_attachments')->sole();
        $this->assertSame([(int) $ticket->id, 'ticket.png', 'ticket.png', 'image/png', strlen(TicketPendingUploadsTest::bytes('png')), hash('sha256', TicketPendingUploadsTest::bytes('png')),
            'pending_scan', $this->staff['id'], $now, null, null],
            [(int) $file->air_ticket_id, $file->original_name, $file->safe_name, $file->mime_type, (int) $file->size_bytes, $file->sha256,
                $file->scan_status, (int) $file->uploaded_by_user_id, $file->created_at, $file->removed_at, $file->removed_by_user_id]);
        $this->assertSame(TicketPendingUploadsTest::bytes('png'), Storage::disk(TicketPendingUploads::DISK)->get($file->storage_key));
        $this->assertSame([$file->storage_key], Storage::disk(TicketPendingUploads::DISK)->allFiles());
    }

    public function test_files_are_mandatory_ordered_and_validated_before_any_number_or_copy(): void
    {
        $this->creator();
        foreach ([[], 'file', [1 => $this->upload()], array_fill(0, 11, $this->upload())] as $files) {
            $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(), $files), ValidationException::class, 'attachments');
        }
        $this->refused(fn () => $this->create($this->staffSession, $this->key(), $this->input(), [$this->upload(), $this->upload('scan.pdf', 'png')]), ValidationException::class, 'attachments.1');

        $result = $this->create($this->staffSession, $this->key(), $this->input(), [$this->upload('b.pdf', 'pdf'), $this->upload('a.png')]);
        $ticket = $this->ticket($result['public_id']);
        $this->assertSame(['b.pdf', 'a.png'], $this->database->table('reservation_attachments')->where('air_ticket_id', $ticket->id)->orderBy('id')->pluck('original_name')->all());
        $this->assertSame(2, $this->stored());
    }

    public function test_same_key_replays_identical_files_without_new_copies_and_refuses_changed_files(): void
    {
        $this->creator();
        $first = $this->create($this->staffSession, $this->key(), $this->input());
        $counts = $this->counts();

        $this->assertSame(['public_id' => $first['public_id'], 'replayed' => true], $this->create($this->staffSession, $this->key(), $this->input()));
        $this->assertSame([$counts, 1], [$this->counts(), $this->stored()]);
        foreach ([[$this->upload('other.png')], [$this->upload('ticket.pdf', 'pdf')], [$this->upload(), $this->upload()]] as $files) {
            $this->refused(fn () => $this->create($this->staffSession, $this->key(), $this->input(), $files), ValidationException::class, 'idempotency_key');
        }
        $this->assertSame('2', $this->nextNumber());
    }

    public function test_per_category_ticket_stores_recomputed_exact_lines_and_totals(): void
    {
        $this->creator();
        $result = $this->create($this->staffSession, $this->key(), $this->input([
            'fare_mode' => 'per_category', 'adult_count' => '2', 'child_count' => '0', 'infant_count' => '3',
            'adult_unit_sale_amount' => '100.5', 'adult_unit_cost_amount' => '80', 'infant_unit_sale_amount' => '0.333', 'infant_unit_cost_amount' => '0.1',
            'child_unit_sale_amount' => '999', 'total_sale_amount' => '1', 'total_cost_amount' => '1',
        ]));

        $ticket = $this->ticket($result['public_id']);
        $this->assertSame(['per_category', '201.999', '160.300', 2, 0, 3], [$ticket->fare_mode, $ticket->total_sale_amount, $ticket->total_cost_amount, $ticket->adult_count, $ticket->child_count, $ticket->infant_count]);
        $lines = $this->database->table('ticket_fare_lines')->where('air_ticket_id', $ticket->id)->orderBy('id')
            ->get(['fare_mode', 'passenger_category', 'passenger_count_snapshot', 'unit_sale_amount', 'unit_cost_amount', 'line_sale_amount', 'line_cost_amount'])
            ->map(fn (object $line): array => array_values((array) $line))->all();
        $this->assertSame([
            ['per_category', 'adult', 2, '100.500', '80.000', '201.000', '160.000'],
            ['per_category', 'infant', 3, '0.333', '0.100', '0.999', '0.300'],
        ], $lines);
    }

    #[DataProvider('clients')]
    public function test_payment_and_client_combinations_store_only_their_canonical_fields(array $overrides, ?string $location, ?string $customer, ?string $agent): void
    {
        $this->creator();
        $ticket = $this->ticket($this->create($this->staffSession, $this->key(), $this->input($overrides))['public_id']);

        $this->assertSame([$location, $customer, $agent], [$ticket->cash_location, $ticket->customer_name, $ticket->agent_rep_name]);
    }

    public static function clients(): array
    {
        return [
            'cash customer' => [[], 'erbil', 'Ali Hassan', null],
            'installment drops hidden location' => [['payment_status' => 'installment', 'cash_location' => 'uae'], null, 'Ali Hassan', null],
            'cash agent without customer' => [['customer_type' => 'agent_representative', 'agent_rep_name' => ' وكيل ', 'customer_name' => null, 'cash_location' => 'syria'], 'syria', null, 'وكيل'],
            'installment agent with customer' => [['payment_status' => 'installment', 'customer_type' => 'agent_representative', 'agent_rep_name' => 'وكيل'], null, 'Ali Hassan', 'وكيل'],
        ];
    }

    #[DataProvider('refunds')]
    public function test_refunds_store_amounts_with_zero_fares_and_need_no_loss_confirmation(string $operation, string $toCustomer, string $fromSupplier): void
    {
        $this->creator();
        $input = array_replace($this->refundInput($toCustomer, $fromSupplier), ['operation_type' => $operation, 'adult_unit_sale_amount' => 'stale']);
        $ticket = $this->ticket($this->create($this->staffSession, $this->key(), $input)['public_id']);

        $this->assertSame([$operation, 'total_only', '0.000', '0.000', $toCustomer, $fromSupplier],
            [$ticket->operation_type, $ticket->fare_mode, $ticket->total_sale_amount, $ticket->total_cost_amount, $ticket->refund_to_customer, $ticket->refund_from_supplier]);
        $this->assertSame(0, $this->database->table('ticket_fare_lines')->count());
        $this->assertSame([null, false], array_slice(array_values($this->audit($ticket->id)), 4));
    }

    public static function refunds(): array
    {
        return [
            'full refund with negative result' => ['full_refund', '300.000', '250.000'],
            'partial refund with gain' => ['partial_refund', '100.000', '120.500'],
        ];
    }

    public function test_ordinary_loss_requires_confirmation_and_is_audited_when_confirmed(): void
    {
        $this->creator();
        $loss = $this->input(['total_sale_amount' => '400', 'total_cost_amount' => '420.5']);
        $this->refused(fn () => $this->create($this->staffSession, $this->key(), $loss), ValidationException::class, 'loss_confirmed');

        $ticket = $this->ticket($this->create($this->staffSession, $this->key(), $loss + ['loss_confirmed' => '1'])['public_id']);
        $this->assertSame(['400.000', '420.500'], [$ticket->total_sale_amount, $ticket->total_cost_amount]);
        $this->assertSame(['loss_amount' => '-20.500', 'loss_confirmed' => true], array_slice($this->audit($ticket->id), 4));
        $this->assertSame($this->number(1), $ticket->public_id);
    }

    public function test_reservations_head_creates_like_an_employee(): void
    {
        $this->creator('department_head');
        $this->assertSame(['public_id' => $this->number(1), 'replayed' => false], $this->create($this->staffSession, $this->key(), $this->input()));
        $this->assertSame($this->staff['id'], (int) $this->ticket($this->number(1))->creator_user_id);
    }

    public function test_hr_owner_and_other_department_staff_cannot_create_even_with_malformed_input(): void
    {
        $this->creator();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'VISA']);
        $this->refused(fn () => $this->create($this->staffSession, 'bad', ['public_id' => 'TKT-1']), AuthorizationException::class);
        $this->refused(fn () => $this->create($this->session, $this->key(), $this->input()), ValidationException::class, 'login');
    }

    public function test_hr_cannot_create(): void
    {
        $this->activeStaff('hr');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->refused(fn () => $this->create($this->staffSession, 'bad', []), AuthorizationException::class);
    }

    public function test_unprepared_staff_cannot_create(): void
    {
        $this->prepareStaff('employee');
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        // D-087: creation freezes a finance notice, so the department needs an effective request recipient first.
        $this->database->table('finance_routes')->insert([
            'department_id' => $this->staff['department'], 'event_type' => 'request', 'email_address' => 'finance@example.test',
            'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
        ]);
        $this->refused(fn () => $this->create($this->staffSession, $this->key(), []), ValidationException::class, 'login');
    }

    #[DataProvider('unavailableCreators')]
    public function test_changed_authority_or_logged_out_session_cannot_create(string $change): void
    {
        $this->creator();
        if ($change === 'department') {
            $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        } elseif ($change === 'role') {
            $headRole = $this->database->table('roles')->where('key', 'department_head')->value('id') ?? $this->database->table('roles')->insertGetId([
                'key' => 'department_head', 'name_ar' => 'رئيس قسم', 'name_en' => 'Department head', 'is_system' => 1,
                'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
            $this->database->table('users')->where('id', $this->staff['id'])->update(['current_role_id' => $headRole]);
        } elseif ($change === 'user') {
            $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
        } else {
            app(StaffSessions::class)->logout($this->staffSession);
        }
        $this->refused(fn () => $this->create($this->staffSession, $this->key(), $this->input()), ValidationException::class, 'login');
    }

    public static function unavailableCreators(): array
    {
        return ['inactive department' => ['department'], 'changed role' => ['role'], 'suspended user' => ['user'], 'logged out' => ['logout']];
    }

    public function test_malformed_keys_and_server_fields_are_refused_without_a_number(): void
    {
        $this->creator();
        foreach (['short', str_repeat('a', 65), 'ticket key with spaces', "ticket-key-0001\n"] as $key) {
            $this->refused(fn () => $this->create($this->staffSession, $key, $this->input()), ValidationException::class, 'idempotency_key');
        }
        foreach (['public_id' => 'TKT-2026-999999', 'creator_user_id' => '1', 'department_id' => '1', 'profit_amount' => '9', 'supplier_name_snapshot' => 'x', 'version' => '2'] as $field => $value) {
            $this->refused(fn () => $this->create($this->staffSession, $this->key(), $this->input([$field => $value])), ValidationException::class, $field);
        }
    }

    public function test_missing_or_inactive_supplier_is_refused_without_a_number(): void
    {
        $this->creator();
        $this->refused(fn () => $this->create($this->staffSession, $this->key(), $this->input(['supplier_id' => (string) ($this->supplier + 1000)])), ValidationException::class, 'supplier_id');
        $this->database->table('reservation_suppliers')->where('id', $this->supplier)->update(['status' => 'inactive']);
        $this->refused(fn () => $this->create($this->staffSession, $this->key(), $this->input()), ValidationException::class, 'supplier_id');
    }

    public function test_replay_returns_the_original_even_after_supplier_rename_or_deactivation_without_new_rows(): void
    {
        $this->creator();
        $first = $this->create($this->staffSession, $this->key(), $this->input());
        $counts = $this->counts();
        $this->database->table('reservation_suppliers')->where('id', $this->supplier)->update(['name_ar' => 'اسم جديد', 'normalized_name' => 'اسم جديد', 'status' => 'inactive']);

        // A discarded hidden field and a retained confirmation on a non-loss ticket do not change the canonical payload.
        $retained = $this->input(['customer_name' => 'Ali Hassan', 'loss_confirmed' => '1', 'refund_to_customer' => '0']);
        $this->assertSame(['public_id' => $first['public_id'], 'replayed' => true], $this->create($this->staffSession, $this->key(), $retained));
        $this->assertSame($counts, $this->counts());
        $this->assertSame('2', $this->nextNumber());
        $this->assertSame('مورد الطيران', $this->ticket($first['public_id'])->supplier_name_snapshot);
    }

    public function test_same_key_with_changed_payload_is_refused_and_a_new_key_creates_the_next_number(): void
    {
        $this->creator();
        $this->create($this->staffSession, $this->key(), $this->input());
        $this->refused(fn () => $this->create($this->staffSession, $this->key(), $this->input(['pnr' => 'ZZ99'])), ValidationException::class, 'idempotency_key');
        $this->refused(fn () => $this->create($this->staffSession, $this->key(), $this->input(['payment_status' => 'installment'])), ValidationException::class, 'idempotency_key');

        $this->assertSame(['public_id' => $this->number(2), 'replayed' => false], $this->create($this->staffSession, $this->key('2'), $this->input(['pnr' => 'ZZ99'])));
    }

    public function test_inconsistent_creation_reference_fails_explicitly_without_a_second_ticket(): void
    {
        $this->creator();
        $first = $this->create($this->staffSession, $this->key(), $this->input());
        $this->database->table('air_tickets')->update(['creation_command_id' => null]);
        $counts = $this->counts();

        try {
            $this->create($this->staffSession, $this->key(), $this->input());
            $this->fail('A missing creation link must not be treated as a new command.');
        } catch (RuntimeException $error) {
            $this->assertSame('Air ticket create command result is inconsistent.', $error->getMessage());
        }
        $this->assertSame($counts, $this->counts());
        $this->assertSame($first['public_id'], $this->database->table('air_tickets')->sole()->public_id);
    }

    #[DataProvider('failingStatements')]
    public function test_any_failed_write_rolls_back_every_row_and_only_burns_the_reserved_number(string $statement): void
    {
        $this->creator();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed, $statement): void {
            if ($armed && str_starts_with($query, $statement)) {
                $armed = false;
                throw new QueryException('mariadb', $query, [], new RuntimeException('Injected write failure.'));
            }
        });
        $input = $this->input(['fare_mode' => 'per_category', 'adult_unit_sale_amount' => '10', 'adult_unit_cost_amount' => '5']);
        try {
            $this->create($this->staffSession, $this->key(), $input);
            $this->fail('A write failure must propagate.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('Injected write failure.', $error->getMessage());
        }
        $this->assertFalse($armed);
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertSame(['ticket_fare_lines' => 0, 'air_tickets' => 0, 'command_attempts' => 0, 'audit' => 0, 'outbox' => 0, 'attachments' => 0], $this->counts());
        $this->assertSame('2', $this->nextNumber());
        $this->assertSame(0, $this->stored(), 'Staged copies of a rolled-back save are removed.');
        foreach (['finance_notifications', 'finance_recipients', 'finance_notification_attachments'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }

        $this->assertSame(['public_id' => $this->number(2), 'replayed' => false], $this->create($this->staffSession, $this->key(), $input));
        $this->assertSame(1, $this->stored());
        $this->assertSame(['ticket_fare_lines' => 1, 'air_tickets' => 1, 'command_attempts' => 1, 'audit' => 1, 'outbox' => 1, 'attachments' => 1], $this->counts());
    }

    public static function failingStatements(): array
    {
        return [
            'ticket' => ['insert into `air_tickets`'],
            'fare line' => ['insert into `ticket_fare_lines`'],
            'attachment' => ['insert into `reservation_attachments`'],
            'command completion' => ['update `command_attempts`'],
            'audit' => ['insert into `audit_events`'],
            'outbox' => ['insert into `outbox_events`'],
            'finance notice' => ['insert into `finance_notifications`'],
            'finance recipient' => ['insert into `finance_recipients`'],
            'finance attachment' => ['insert into `finance_notification_attachments`'],
        ];
    }

    #[DataProvider('staleChanges')]
    public function test_save_transaction_rechecks_access_and_supplier_after_the_number_is_reserved(array $change, string $exception, ?string $field): void
    {
        $this->creator();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed, $change): void {
            if ($armed && str_starts_with($query, 'update `ticket_sequences`')) {
                $armed = false;
                [$table, $values] = $change;
                $this->database->table($table)->where('id', $table === 'departments' ? $this->staff['department'] : $this->supplier)->update($values);
            }
        });
        try {
            $this->create($this->staffSession, $this->key(), $this->input());
            $this->fail('A stale precheck must not save.');
        } catch (AuthorizationException|ValidationException $error) {
            $this->assertInstanceOf($exception, $error);
            if ($field !== null) {
                $this->assertArrayHasKey($field, $error->errors());
            }
        }
        $this->assertFalse($armed);
        $this->assertSame(['ticket_fare_lines' => 0, 'air_tickets' => 0, 'command_attempts' => 0, 'audit' => 0, 'outbox' => 0, 'attachments' => 0], $this->counts());
        $this->assertSame('2', $this->nextNumber());
        $this->assertSame(0, $this->stored());
    }

    public static function staleChanges(): array
    {
        return [
            'department moved out of reservations' => [['departments', ['code' => 'VISA']], AuthorizationException::class, null],
            'supplier deactivated' => [['reservation_suppliers', ['status' => 'inactive']], ValidationException::class, 'supplier_id'],
        ];
    }

    public function test_numbers_are_global_unpadded_beyond_six_digits_refuse_overflow_and_nested_transactions(): void
    {
        $this->creator();
        $this->database->table('ticket_sequences')->where('id', 1)->update(['next_value' => 1234567]);
        $this->assertSame($this->number(1234567), $this->create($this->staffSession, $this->key(), $this->input())['public_id']);

        $this->database->table('ticket_sequences')->where('id', 1)->update(['next_value' => PHP_INT_MAX - 1]);
        $this->assertSame($this->number(PHP_INT_MAX - 1), app(TicketNumbers::class)->reserve());
        try {
            app(TicketNumbers::class)->reserve();
            $this->fail('The counter must not advance past PHP_INT_MAX.');
        } catch (OverflowException) {
        }
        $this->assertSame((string) PHP_INT_MAX, $this->nextNumber());

        $this->database->beginTransaction();
        try {
            app(TicketNumbers::class)->reserve();
            $this->fail('A number must not be reserved inside an outer transaction.');
        } catch (RuntimeException $error) {
            $this->assertSame('Reserve a ticket number before starting the ticket transaction.', $error->getMessage());
        } finally {
            $this->database->rollBack();
        }
    }

    public function test_creation_link_is_a_unique_restrictive_foreign_key_and_rollbacks_refuse_used_state(): void
    {
        $this->creator();
        $ticket = $this->ticket($this->create($this->staffSession, $this->key(), $this->input())['public_id']);
        $commandId = (int) $ticket->creation_command_id;
        $copy = array_replace((array) $ticket, ['public_id' => 'TKT-COPY']);
        unset($copy['id']);
        foreach ([
            1452 => fn () => $this->database->table('air_tickets')->where('id', $ticket->id)->update(['creation_command_id' => $commandId + 1000]),
            1451 => fn () => $this->database->table('command_attempts')->where('id', $commandId)->delete(),
            1062 => fn () => $this->database->table('air_tickets')->insert($copy),
        ] as $code => $statement) {
            try {
                $statement();
                $this->fail("Statement expected to fail with $code.");
            } catch (QueryException $error) {
                $this->assertSame($code, (int) $error->errorInfo[1], $error->getMessage());
            }
        }

        config()->set('database.default', 'mariadb');
        foreach ([
            '2026_10_26_000053_add_air_ticket_finance_references.php' => 'Refusing rollback of populated air ticket finance notifications.',
            '2026_10_26_000052_create_reservation_attachments_table.php' => 'Refusing rollback of populated reservation attachments.',
            '2026_10_26_000051_add_creation_command_to_air_tickets.php' => 'Refusing rollback of air ticket creation command links.',
            '2026_10_26_000050_initialize_ticket_sequences.php' => 'Cannot roll back ticket sequence initialization after any number was reserved.',
            '2026_10_26_000049_create_ticket_sequences_table.php' => 'Refusing rollback of an initialized ticket sequence.',
        ] as $file => $message) {
            try {
                (require database_path('migrations/'.$file))->down();
                $this->fail("$file must refuse rollback.");
            } catch (RuntimeException $error) {
                $this->assertSame($message, $error->getMessage());
            }
        }
        $this->assertTrue($this->database->getSchemaBuilder()->hasColumn('air_tickets', 'creation_command_id'));
        $this->assertSame(1, $this->database->table('ticket_sequences')->count());
    }

    public function test_concurrent_identical_commands_create_exactly_one_ticket(): void
    {
        $this->creator();
        $results = $this->concurrently([[$this->key(), $this->input()], [$this->key(), $this->input()]]);

        usort($results, fn (array $a, array $b): int => (int) $a['replayed'] <=> (int) $b['replayed']);
        $winner = $this->database->table('air_tickets')->sole()->public_id;
        $this->assertContains($winner, [$this->number(1), $this->number(2)]);
        $this->assertSame([['public_id' => $winner, 'replayed' => false], ['public_id' => $winner, 'replayed' => true]], $results);
        $this->assertSame(['ticket_fare_lines' => 0, 'air_tickets' => 1, 'command_attempts' => 1, 'audit' => 1, 'outbox' => 1, 'attachments' => 1], $this->counts());
        $this->assertSame('3', $this->nextNumber());
        $this->assertSame(1, $this->stored(), 'The losing worker removes its own staged copy.');
    }

    public function test_concurrent_same_key_with_different_payload_creates_one_and_refuses_the_other(): void
    {
        $this->creator();
        $results = $this->concurrently([[$this->key(), $this->input()], [$this->key(), $this->input(['pnr' => 'ZZ99'])]]);

        $created = array_values(array_filter($results, fn (array $result): bool => isset($result['public_id'])));
        $refused = array_values(array_filter($results, fn (array $result): bool => isset($result['errors'])));
        $this->assertCount(1, $created);
        $this->assertCount(1, $refused);
        $this->assertArrayHasKey('idempotency_key', $refused[0]['errors']);
        $this->assertSame([$this->database->table('air_tickets')->sole()->public_id, false], [$created[0]['public_id'], $created[0]['replayed']]);
        $this->assertSame(1, $this->database->table('command_attempts')->count());
    }

    public function test_concurrent_distinct_commands_receive_distinct_sequential_numbers(): void
    {
        $this->creator();
        $results = $this->concurrently([[$this->key('1'), $this->input()], [$this->key('2'), $this->input()]]);

        $numbers = array_column($results, 'public_id');
        sort($numbers);
        $this->assertSame([$this->number(1), $this->number(2)], $numbers);
        $this->assertSame([false, false], array_column($results, 'replayed'));
        $stored = $this->database->table('air_tickets')->orderBy('public_id')->pluck('public_id')->all();
        $this->assertSame($numbers, $stored);
    }

    /** Real PHP workers share the creator session; a held sequence lock keeps both after their prechecks until released. */
    private function concurrently(array $commands): array
    {
        $this->staffSession->save();
        $script = <<<'PHP'
            require getcwd().'/vendor/autoload.php';
            $app = require getcwd().'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            [, $sessionId, $directory, $timestamp, $key, $payload, $diskRoot, $filePath] = $argv;
            config()->set('filesystems.disks.reservation_attachments.root', $diskRoot);
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
                'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            ]));
            config()->set('session.driver', 'file');
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = '.(int) $timestamp);
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, $directory, 120));
            $session->setId($sessionId);
            $session->start();
            fwrite(STDERR, "READY\n");
            try {
                $files = [new Illuminate\Http\UploadedFile($filePath, 'ticket.png', null, UPLOAD_ERR_OK, true)];
                echo json_encode(app(App\Reservations\TicketCreation::class)->create($session, $key, json_decode($payload, true), $files));
            } catch (Illuminate\Validation\ValidationException $error) {
                echo json_encode(['errors' => $error->errors()]);
            }
            PHP;
        $timestamp = (string) $this->database->selectOne('SELECT UNIX_TIMESTAMP() AS now')->now;
        $processes = [];
        foreach ($commands as [$key, $input]) {
            $processes[] = new Process([PHP_BINARY, '-r', $script, $this->staffSession->getId(), $this->sessionDirectory, $timestamp, $key,
                json_encode($input, JSON_THROW_ON_ERROR), $this->files.'/disk', $this->upload()->getRealPath()], base_path(), ['APP_KEY' => config('app.key')], null, 60);
        }
        $this->database->beginTransaction();
        $this->database->table('ticket_sequences')->where('id', 1)->lockForUpdate()->first();
        try {
            foreach ($processes as $process) {
                $process->start();
            }
            foreach ($processes as $process) {
                $this->waitUntilReady($process);
            }
            usleep(1000000);
            foreach ($processes as $process) {
                $this->assertTrue($process->isRunning(), $process->getErrorOutput().$process->getOutput());
            }
        } finally {
            $this->database->rollBack();
        }
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    private function waitUntilReady(Process $process): void
    {
        $deadline = microtime(true) + 20;
        while (! str_contains($process->getErrorOutput(), 'READY')) {
            if (! $process->isRunning() || microtime(true) >= $deadline) {
                $this->fail('Create worker did not become ready: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(10000);
        }
    }

    public function test_missing_finance_recipients_refuse_creation_before_any_number_file_or_row(): void
    {
        $this->creator();
        $this->database->table('finance_routes')->where('department_id', $this->staff['department'])->update(['effective_until' => DB::raw('UTC_TIMESTAMP(6)'), 'ended_by_user_id' => $this->staff['id']]);

        $this->refused(fn () => $this->create($this->staffSession, $this->key(), $this->input()), ValidationException::class, 'finance_recipients');
        $this->assertSame(0, $this->database->table('finance_notifications')->count());
        $this->assertSame(0, $this->database->table('air_tickets')->count());
    }

    public function test_refund_notice_freezes_supplier_minus_customer_and_replay_adds_no_second_notice(): void
    {
        $this->creator();
        $first = $this->create($this->staffSession, $this->key(), $this->refundInput('75.25', '80'));
        $this->assertTrue($this->create($this->staffSession, $this->key(), $this->refundInput('75.25', '80'))['replayed']);

        $notice = $this->database->table('finance_notifications')->sole();
        $payload = json_decode($notice->payload_snapshot, true);
        $this->assertSame([$first['public_id'], 'full_refund', '80.000', '75.250', '4.750'],
            [$payload['public_id'], $payload['record']['operation_type'], $payload['record']['refund_from_supplier'], $payload['record']['refund_to_customer'], $payload['record']['result_amount']]);
        $file = $this->database->table('reservation_attachments')->sole();
        $this->assertSame([[(int) $file->id, $file->safe_name, $file->sha256]], array_map(fn (array $item): array => [$item['id'], $item['name'], $item['sha256']], $payload['files']));
        $this->assertSame([[null, (int) $file->id, $file->safe_name, $file->sha256]], $this->database->table('finance_notification_attachments')->get()
            ->map(fn (object $row): array => [$row->visa_attachment_id, (int) $row->reservation_attachment_id, $row->filename_snapshot, $row->sha256_snapshot])->all());
    }

    public function test_pending_files_keep_the_notice_waiting_until_genuinely_available_without_using_attempts(): void
    {
        $this->creator();
        $this->create($this->staffSession, $this->key(), $this->input());
        $preparation = app(TicketFinancePreparation::class);

        // pending_scan: nothing is released, scanned, marked clean or attempted.
        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        $this->assertSame(['queued', null], array_values((array) $this->database->table('finance_notifications')->sole(['status', 'next_attempt_at'])));
        $this->assertSame('pending_scan', $this->database->table('reservation_attachments')->sole()->scan_status);

        // Disposable test data only: a coherent available state as a future real scanner would write it, but with altered bytes.
        $file = $this->database->table('reservation_attachments')->sole();
        $this->database->table('reservation_attachments')->where('id', $file->id)
            ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $original = Storage::disk(TicketPendingUploads::DISK)->get($file->storage_key);
        Storage::disk(TicketPendingUploads::DISK)->put($file->storage_key, $original.'x');
        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        $this->assertNull($this->database->table('finance_notifications')->sole()->next_attempt_at);

        Storage::disk(TicketPendingUploads::DISK)->put($file->storage_key, $original);
        usleep(1000);
        $this->assertSame(['prepared' => 1, 'waiting' => 0], $preparation->prepare());
        $notice = $this->database->table('finance_notifications')->sole();
        $this->assertSame('queued', $notice->status);
        $this->assertNotNull($notice->next_attempt_at);
        $this->assertGreaterThanOrEqual($notice->created_at, $notice->next_attempt_at);
        $this->assertSame(['prepared' => 0, 'waiting' => 0], $preparation->prepare());
        $this->assertSame(0, $this->database->table('finance_delivery_attempts')->count());
    }

    public function test_waiting_notices_beyond_the_batch_cannot_starve_a_later_ready_notice(): void
    {
        $this->creator();
        foreach (range(1, 3) as $index) {
            $this->create($this->staffSession, $this->key((string) $index), $this->input(['pnr' => 'PNR'.$index]), [$this->upload('t'.$index.'.png')]);
        }
        // Only the last ticket's file becomes genuinely available (disposable test data); the first two keep waiting.
        $last = $this->database->table('reservation_attachments')->orderByDesc('id')->first();
        $this->database->table('reservation_attachments')->where('id', $last->id)
            ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        usleep(1000);
        $preparation = app(TicketFinancePreparation::class);

        $this->assertSame(['prepared' => 0, 'waiting' => 2], $preparation->prepare(2));
        $this->assertSame(['prepared' => 1, 'waiting' => 1], $preparation->prepare(2));
        $ready = $this->database->table('finance_notifications')->whereNotNull('next_attempt_at')->sole();
        $this->assertSame((int) $last->air_ticket_id, (int) $ready->air_ticket_id);
        $this->assertSame(2, $this->database->table('finance_notifications')->whereNull('next_attempt_at')->where('status', 'queued')->whereNotNull('preparation_checked_at')->count());
        $this->assertSame(['pending_scan', 'pending_scan'], $this->database->table('reservation_attachments')->where('id', '<>', $last->id)->orderBy('id')->pluck('scan_status')->all());
        $this->assertSame(0, $this->database->table('finance_delivery_attempts')->count());
    }
}
