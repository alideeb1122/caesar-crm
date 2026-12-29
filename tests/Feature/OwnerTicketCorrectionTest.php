<?php

namespace Tests\Feature;

use App\Identity\OwnerReauthenticationRequired;
use App\Identity\StaffLogin;
use App\Reservations\TicketCorrection;
use App\Reservations\TicketCreation;
use App\Reservations\TicketPendingUploads;
use App\Reservations\TicketRequests;
use App\Reservations\TicketSuppliers;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * Real MariaDB Owner exceptional correction of a saved air ticket (S-06-O1) through the real Owner session and the same
 * TicketCorrection pipeline: the ticket keeps its identity, creator and original department; the actor is the Owner and the
 * notice goes to the original department's recipients. No outer test transaction; test-owned rows are removed in tearDown.
 */
class OwnerTicketCorrectionTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_revisions',
        'reservation_attachments', 'ticket_fare_lines', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private const REASON = 'تصحيح استثنائي من الأونر';

    private TicketCorrection $correction;

    private int $supplier;

    private string $files;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-owner-ticket-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.reservation_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
        $this->correction = app(TicketCorrection::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->statement('SET timestamp = DEFAULT');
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
            $this->database->table('ticket_sequences')->where('id', 1)->update(['next_value' => 1]);
        }
        Storage::forgetDisk(TicketPendingUploads::DISK);
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    /** An active RESERVATIONS employee creator with that department's recipients; the Owner session is $this->session. */
    private function employee(): void
    {
        $this->activeStaff('employee');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        foreach (['request', 'approved_change'] as $event) {
            $this->database->table('finance_routes')->insert([
                'department_id' => $this->staff['department'], 'event_type' => $event, 'email_address' => 'finance@example.test',
                'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
            ]);
        }
        $this->supplier = (int) $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد الطيران', 'name_en' => null, 'normalized_name' => 'مورد الطيران',
            'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    private function input(array $overrides = []): array
    {
        return array_replace([
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'customer_type' => 'cash_customer',
            'customer_name' => 'Ali Hassan', 'passenger_name' => 'Ali Hassan', 'pnr' => 'AB12CD', 'supplier_id' => (string) $this->supplier, 'currency' => 'USD',
            'flight_datetime' => '2026-11-01T14:30', 'fare_mode' => 'per_category', 'adult_count' => '2', 'child_count' => '0', 'infant_count' => '0',
            'adult_unit_sale_amount' => '100', 'adult_unit_cost_amount' => '90',
        ], $overrides);
    }

    private function upload(string $type = 'png'): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, TicketPendingUploadsTest::bytes($type));

        return new UploadedFile($path, 'new.'.$type, null, UPLOAD_ERR_OK, true);
    }

    private function created(): string
    {
        return app(TicketCreation::class)->create($this->staffSession, 'ticket-create-'.bin2hex(random_bytes(6)), $this->input(), [$this->upload()])['public_id'];
    }

    private function asOwner(string $publicId, array $input, int $version = 1, string $key = 'owner-correct-0001', mixed $reason = self::REASON, ?array $files = null): array
    {
        return $this->correction->correct($this->session, $publicId, $version, $key, $input, $reason, $files, true);
    }

    private function ownerId(): int
    {
        return (int) $this->database->table('owner_bootstrap')->where('id', 1)->value('owner_user_id');
    }

    private function state(): array
    {
        return [
            'tickets' => $this->database->table('air_tickets')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'lines' => $this->database->table('ticket_fare_lines')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'files' => $this->database->table('reservation_attachments')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'revisions' => $this->database->table('reservation_revisions')->count(), 'commands' => $this->database->table('command_attempts')->count(),
            'audit' => $this->database->table('audit_events')->where('event_type', TicketCorrection::EVENT)->count(),
            'outbox' => $this->database->table('outbox_events')->where('event_type', TicketCorrection::EVENT)->count(),
            'notices' => $this->database->table('finance_notifications')->count(), 'recipients' => $this->database->table('finance_recipients')->count(),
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

    public function test_owner_correction_keeps_identity_and_original_department_with_owner_actor_and_original_recipients(): void
    {
        $this->employee();
        $publicId = $this->created();
        $before = $this->database->table('air_tickets')->where('public_id', $publicId)->sole();
        $owner = $this->database->table('users')->where('id', $this->ownerId())->sole();
        $this->assertNotSame((int) $before->department_id, (int) $owner->current_department_id);
        $old = $this->database->table('reservation_attachments')->sole();

        $result = $this->asOwner($publicId, $this->input(['pnr' => 'ZZ99YY']), files: ['remove' => [(string) $old->id], 'attachments' => [$this->upload('pdf')]]);
        $this->assertSame(['public_id' => $publicId, 'version' => 2, 'replayed' => false], $result);

        $after = $this->database->table('air_tickets')->where('id', $before->id)->sole();
        foreach (['public_id', 'creator_user_id', 'department_id', 'created_at', 'creation_command_id'] as $field) {
            $this->assertSame($before->$field, $after->$field, $field);
        }
        $this->assertSame(['ZZ99YY', 2], [$after->pnr, (int) $after->version]);
        $revision = $this->database->table('reservation_revisions')->sole();
        $this->assertSame([$owner->id, self::REASON], [(int) $revision->actor_user_id, $revision->reason]);
        $this->assertSame((int) $owner->id, (int) $this->database->table('command_attempts')->where('id', $revision->command_id)->value('actor_user_id'));
        // Logical file change exactly as for the head: old bytes kept and marked removed by the Owner, the new file pending.
        $removed = $this->database->table('reservation_attachments')->where('id', $old->id)->sole();
        $this->assertSame(['removed', (int) $owner->id], [$removed->scan_status, (int) $removed->removed_by_user_id]);
        $this->assertTrue(Storage::disk(TicketPendingUploads::DISK)->exists($old->storage_key));
        $added = $this->database->table('reservation_attachments')->where('id', '<>', $old->id)->sole();
        $this->assertSame(['pending_scan', (int) $owner->id], [$added->scan_status, (int) $added->uploaded_by_user_id]);

        $audit = $this->database->table('audit_events')->where('event_type', TicketCorrection::EVENT)->sole();
        $this->assertSame([(int) $owner->id, (int) $owner->current_role_id, $owner->current_department_id === null ? null : (int) $owner->current_department_id, (int) $before->department_id],
            [(int) $audit->actor_user_id, (int) $audit->actor_role_id, $audit->actor_department_id === null ? null : (int) $audit->actor_department_id, (int) $audit->department_id]);
        $this->assertStringNotContainsString(self::REASON, $audit->after_json);
        $this->assertSame(1, $this->database->table('outbox_events')->where('event_type', TicketCorrection::EVENT)->count());

        $notice = $this->database->table('finance_notifications')->where('event_type', 'approved_change')->sole();
        $this->assertSame((int) $before->department_id, (int) $notice->department_id);
        $payload = json_decode($notice->payload_snapshot, true);
        $this->assertSame([(int) $owner->id, (int) $before->creator_user_id, (int) $before->department_id, self::REASON],
            [$payload['corrected_by_user_id'], $payload['creator_user_id'], $payload['department_id'], $payload['reason']]);
        $this->assertSame(['finance@example.test'], $this->database->table('finance_recipients')->where('finance_notification_id', $notice->id)->pluck('email_snapshot')->all());

        // The Owner reads it across departments; history shows the Owner revision. The head's own reads stay department-scoped.
        $this->assertSame($publicId, app(TicketRequests::class)->detail($this->session, $publicId, true)->public_id);
        $this->assertSame(1, app(TicketRequests::class)->history($this->session, $publicId, 1, true)->total());
        $this->assertSame(1, app(TicketRequests::class)->list($this->session, ['q' => null, 'operation' => null, 'page' => 1], true)->total());
        $this->assertSame(1, app(TicketSuppliers::class)->options($this->session, null, 1, true)->total());
    }

    public function test_owner_replay_conflict_stale_noop_reason_and_tampered_identity_rules(): void
    {
        $this->employee();
        $publicId = $this->created();
        $first = $this->input(['pnr' => 'ZZ99YY']);
        $this->asOwner($publicId, $first);
        $state = $this->state();
        $this->assertSame(['public_id' => $publicId, 'version' => 2, 'replayed' => true], $this->asOwner($publicId, $first));
        $this->assertSame($state, $this->state());
        $this->refused(fn () => $this->asOwner($publicId, $this->input(['pnr' => 'OTHER1'])), ValidationException::class, 'idempotency_key');
        $this->refused(fn () => $this->asOwner($publicId, $this->input(['pnr' => 'QQ11WW']), 1, 'owner-correct-0002'), ValidationException::class, 'expected_version');
        $this->refused(fn () => $this->asOwner($publicId, $first, 2, 'owner-correct-0003'), ValidationException::class, 'correction');
        foreach (['', "  \n ", null, str_repeat('س', TicketCorrection::REASON_MAX + 1)] as $reason) {
            $this->refused(fn () => $this->asOwner($publicId, $this->input(['pnr' => 'NEW123']), 2, 'owner-correct-0004', $reason), ValidationException::class, 'reason');
        }
        // Identity, creator, department and version are server-owned: posting them is refused, never applied.
        foreach (['public_id' => 'TKT-2026-999999', 'creator_user_id' => '1', 'department_id' => '1', 'version' => '9'] as $field => $value) {
            $this->refused(fn () => $this->asOwner($publicId, $this->input([$field => $value]), 2, 'owner-correct-0005'), ValidationException::class, $field);
        }
        $this->refused(fn () => $this->asOwner('TKT-2026-999999', $first, 1, 'owner-correct-0006'), AuthorizationException::class);
    }

    public function test_failed_owner_write_rolls_back_everything_and_the_same_key_then_succeeds(): void
    {
        $this->employee();
        $publicId = $this->created();
        $state = $this->state();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `finance_notifications`')) {
                $armed = false;
                throw new QueryException('mariadb', $query, [], new RuntimeException('injected failure'));
            }
        });
        try {
            $this->asOwner($publicId, $this->input(['pnr' => 'ZZ99YY']));
            $this->fail('The injected failure must surface.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('injected failure', $error->getMessage());
        }
        $this->assertSame($state, $this->state());
        $this->assertSame(2, $this->asOwner($publicId, $this->input(['pnr' => 'ZZ99YY']))['version']);
    }

    public function test_staff_sessions_cannot_take_the_owner_path_and_the_owner_cannot_create_or_add_suppliers(): void
    {
        $this->employee();
        $publicId = $this->created();
        // The default head path refuses the Owner session; the Owner path refuses a staff session.
        $this->refused(fn () => $this->correction->correct($this->session, $publicId, 1, 'owner-correct-0001', $this->input(['pnr' => 'ZZ99YY']), self::REASON), ValidationException::class, 'login');
        $this->refused(fn () => $this->correction->correct($this->staffSession, $publicId, 1, 'owner-correct-0001', $this->input(['pnr' => 'ZZ99YY']), self::REASON, null, true),
            OwnerReauthenticationRequired::class, 'login');
        $this->refused(fn () => app(TicketCreation::class)->create($this->session, 'owner-create-0001', $this->input(), [$this->upload()]), ValidationException::class, 'login');
        $this->refused(fn () => app(TicketSuppliers::class)->add($this->session, ['name_ar' => 'مورد الأونر']), ValidationException::class, 'login');
    }

    public function test_suspended_or_expired_owner_session_is_refused_without_writing(): void
    {
        $this->employee();
        $publicId = $this->created();
        $expiredAt = CarbonImmutable::parse($this->database->table('user_sessions')->where('user_id', $this->ownerId())->max('idle_expires_at'), 'UTC')->getTimestamp() + 1;
        $this->clock($expiredAt);
        $this->refused(fn () => $this->asOwner($publicId, $this->input(['pnr' => 'ZZ99YY'])), OwnerReauthenticationRequired::class, 'login');

        $this->login($this->session, $expiredAt + 1);
        $this->database->table('users')->where('id', $this->ownerId())->update(['status' => 'suspended']);
        $this->refused(fn () => $this->asOwner($publicId, $this->input(['pnr' => 'ZZ99YY'])), OwnerReauthenticationRequired::class, 'login');
        $this->database->table('users')->where('id', $this->ownerId())->update(['status' => 'active']);
    }
}
