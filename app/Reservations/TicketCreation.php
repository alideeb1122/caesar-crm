<?php

namespace App\Reservations;

use App\Finance\FinanceNotifications;
use App\Identity\UserSessionRows;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Idempotent ordinary/refund air ticket creation (D-072..D-076, D-091, D-130). Order:
 * authorize -> normalize and inspect 1-10 files -> locked replay/supplier precheck -> reserve TKT outside any transaction ->
 * stage files once -> locked save (re-authorize, re-check replay and supplier, insert ticket, lines, pending_scan file rows,
 * command, audit and outbox together) -> keep or discard the staged files.
 * The same save freezes the single finance notice (D-091: no head approval); no email is sent here or in this request.
 */
final class TicketCreation
{
    public const COMMAND = 'air_ticket.create';

    /** Shared command model: a fixed server scope for creation, since no record exists yet. */
    public const SCOPE = 'new';

    public const EVENT = 'air_ticket.created';

    /** Server-derived TicketInput results that are never stored on the ticket row. */
    private const DERIVED = ['profit_amount' => true, 'is_loss' => true, 'lines' => true, 'loss_confirmed' => true];

    public function __construct(
        private readonly TicketCreatorAccess $access,
        private readonly TicketInput $input,
        private readonly TicketNumbers $numbers,
        private readonly UserSessionRows $digests,
        private readonly TicketPendingUploads $uploads,
        private readonly FinanceNotifications $finance,
    ) {}

    /**
     * $files is the ordered list of uploaded files and is always required: a ticket is never saved without 1-10 files.
     *
     * @return array{public_id: string, replayed: bool}
     */
    public function create(Session $session, string $idempotencyKey, array $input, mixed $files): array
    {
        $this->access->asCreator($session, fn (): null => null);
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $idempotencyKey) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('reservation_ticket.idempotency_key')]]);
        }
        $values = $this->input->normalize($input, allowLegacy: true);
        $inspected = $this->uploads->inspect($files);
        $hash = $this->payloadHash($values, $inspected);

        $replay = $this->access->asCreator($session, function (object $user) use ($idempotencyKey, $hash, $values): ?array {
            $prior = $this->priorResult($user, $idempotencyKey, $hash);
            if ($prior === null) {
                TicketInput::requireReceipt($values);
                // Missing recipients are a configuration problem shown on the form, never a later SMTP failure.
                $this->finance->requireRecipients((int) $user->current_department_id, 'finance_recipients.ticket_missing');
                $this->lockSupplier($values['supplier_id']);
            }

            return $prior;
        });
        if ($replay !== null) {
            return $replay;
        }

        $command = ['key' => $idempotencyKey, 'hash' => $hash, 'public_id' => $this->numbers->reserve(), 'values' => $values, 'files' => $inspected];
        $command += $this->uploads->stage($inspected);

        // 'running' while the callback may still be rolled back; 'completed' once it returned and commit was attempted.
        $phase = 'running';
        try {
            $result = $this->access->asCreator($session, function (object $user) use ($command, &$phase): array {
                $result = $this->priorResult($user, $command['key'], $command['hash']) ?? $this->save($user, $command);
                $phase = 'completed';

                return $result;
            });
        } catch (Throwable $error) {
            if ($phase === 'completed') {
                // Commit or an after-commit step failed: the rows may be committed, so the private bytes are kept.
                throw $error;
            }
            $this->uploads->discardAfterFailure($command['storage_keys'], $command['storage_backend'], $error);
        }
        if ($result['replayed']) {
            // Another identical command committed first; only this invocation's unused copies are removed.
            $this->uploads->discard($command['storage_keys'], $command['storage_backend']);
        }

        return $result;
    }

    /**
     * The normalized values and the ordered file metadata (name, type, size, content hash; never paths or storage keys):
     * discarded hidden fields never reach the digest, and the confirmation counts only where it is required, so a
     * retained checkbox on a non-loss ticket does not turn a retry into a conflict.
     */
    private function payloadHash(array $values, array $inspected): string
    {
        // Retain the digest of requests submitted before receipt details existed.
        if ($values['cash_method'] === null && $values['cash_channel'] === null) {
            unset($values['cash_method'], $values['cash_channel']);
        }
        $values['loss_confirmed'] = $values['is_loss'] && $values['loss_confirmed'];
        // A ticket without a booking reference keeps the digest it had before the field existed (TKT-PDF-INTAKE).
        if ($values['booking_reference'] === null) {
            unset($values['booking_reference']);
        }
        $files = array_map(fn (array $file): array => [$file['original_name'], $file['mime_type'], $file['size_bytes'], $file['sha256']], $inspected);
        $canonical = json_encode(['ticket' => $values, 'files' => $files], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->digests->digest('caesar:command:'.self::COMMAND.':v1', $canonical);
    }

    /** The active supplier, share-locked so it cannot be deactivated or renamed before commit; returns the name to snapshot. */
    private function lockSupplier(int $supplierId): string
    {
        $supplier = DB::connection('mariadb')->table('reservation_suppliers')->where('id', $supplierId)->sharedLock()->first(['name_ar', 'status']);
        if ($supplier === null || $supplier->status !== 'active') {
            throw ValidationException::withMessages(['supplier_id' => [__('reservation_ticket.supplier_unavailable')]]);
        }

        return $supplier->name_ar;
    }

    /** Same actor/key: identical payload returns the committed ticket through the real creation_command_id FK; a different payload is refused. */
    private function priorResult(object $user, string $key, string $hash): ?array
    {
        $database = DB::connection('mariadb');
        $attempt = $database->table('command_attempts')->where('actor_user_id', $user->id)->where('command_type', self::COMMAND)
            ->where('scope_key', self::SCOPE)->where('idempotency_key', $key)->lockForUpdate()
            ->first(['id', 'payload_hash', 'state', 'result_kind', 'result_id']);
        if ($attempt === null) {
            return null;
        }
        if (! hash_equals($attempt->payload_hash, $hash)) {
            throw ValidationException::withMessages(['idempotency_key' => [__('reservation_ticket.idempotency_conflict')]]);
        }
        if ($attempt->state !== 'completed') {
            throw ValidationException::withMessages(['idempotency_key' => [__('reservation_ticket.idempotency_pending')]]);
        }
        $ticket = $database->table('air_tickets')->where('creation_command_id', $attempt->id)
            ->first(['id', 'public_id', 'creator_user_id', 'department_id']);
        if ($ticket === null || $attempt->result_kind !== 'air_ticket' || (int) $attempt->result_id !== (int) $ticket->id
            || (int) $ticket->creator_user_id !== (int) $user->id || (int) $ticket->department_id !== (int) $user->current_department_id) {
            throw new RuntimeException('Air ticket create command result is inconsistent.');
        }

        return ['public_id' => $ticket->public_id, 'replayed' => true];
    }

    /**
     * One atomic save inside the caller's locked transaction. The command starts as processing so the ticket is inserted
     * already linked to it, then completes with the ticket as its result.
     *
     * @param  array{key: string, hash: string, public_id: string, values: array}  $command
     */
    private function save(object $user, array $command): array
    {
        $database = DB::connection('mariadb');
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $values = $command['values'];
        $supplierName = $this->lockSupplier($values['supplier_id']);

        $commandId = (int) $database->table('command_attempts')->insertGetId([
            'actor_user_id' => $user->id, 'command_type' => self::COMMAND, 'scope_key' => self::SCOPE, 'idempotency_key' => $command['key'],
            'payload_hash' => $command['hash'], 'state' => 'processing', 'result_kind' => null, 'result_id' => null,
            'created_at' => $now, 'completed_at' => null,
        ]);
        $ticketId = (int) $database->table('air_tickets')->insertGetId(array_diff_key($values, self::DERIVED) + [
            'public_id' => $command['public_id'], 'creator_user_id' => $user->id, 'department_id' => $user->current_department_id,
            'supplier_name_snapshot' => $supplierName, 'version' => 1, 'creation_command_id' => $commandId,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ($values['lines'] as $line) {
            $database->table('ticket_fare_lines')->insert($line + ['air_ticket_id' => $ticketId, 'fare_mode' => $values['fare_mode']]);
        }
        foreach ($command['files'] as $index => $file) {
            // Every file waits for a future real scanner; nothing here can mark it clean or available.
            $database->table('reservation_attachments')->insert([
                'air_ticket_id' => $ticketId, 'storage_key' => $command['storage_keys'][$index], 'storage_backend' => $command['storage_backend'],
                'offload_pending_at' => $command['storage_offload'] ? $now : null, 'original_name' => $file['original_name'],
                'safe_name' => $file['safe_name'], 'mime_type' => $file['mime_type'], 'size_bytes' => $file['size_bytes'], 'sha256' => $file['sha256'],
                'scan_status' => 'pending_scan', 'uploaded_by_user_id' => $user->id, 'created_at' => $now,
            ]);
        }
        $database->table('command_attempts')->where('id', $commandId)->where('state', 'processing')
            ->update(['state' => 'completed', 'result_kind' => 'air_ticket', 'result_id' => $ticketId, 'completed_at' => $now]);
        $this->audit($user, $ticketId, $command, $now);
        $database->table('outbox_events')->insert([
            'event_key' => self::EVENT.':'.$ticketId, 'event_type' => self::EVENT, 'aggregate_kind' => 'air_ticket',
            'aggregate_id' => $ticketId, 'payload_ref' => 'air_tickets:'.$ticketId.':v1',
            'state' => 'queued', 'available_at' => $now, 'created_at' => $now,
        ]);
        $this->finance->airTicket($ticketId, $user, $now);

        return ['public_id' => $command['public_id'], 'replayed' => false];
    }

    /**
     * Bounded allowlist: identifiers, operation, currency and the auditable ordinary loss; no names, PNR, notes or amounts
     * beyond the confirmed loss.
     */
    private function audit(object $user, int $ticketId, array $command, string $now): void
    {
        $values = $command['values'];
        $ordinaryLoss = $values['is_loss'] && in_array($values['operation_type'], TicketInput::ORDINARY_OPERATIONS, true);
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => self::EVENT, 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
            'actor_department_id' => $user->current_department_id, 'subject_type' => 'air_ticket', 'subject_id' => $ticketId,
            'department_id' => $user->current_department_id,
            'after_json' => json_encode([
                'public_id' => $command['public_id'], 'operation_type' => $values['operation_type'], 'currency' => $values['currency'],
                'version' => 1, 'loss_amount' => $ordinaryLoss ? $values['profit_amount'] : null, 'loss_confirmed' => $ordinaryLoss && $values['loss_confirmed'],
            ], JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => $now,
        ]);
    }
}
