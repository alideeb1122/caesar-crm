<?php

namespace App\Reservations;

use App\Identity\UserSessionRows;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Idempotent internal ground transport creation (S-07-C1; D-075, D-076, D-130). Order:
 * authorize -> normalize -> locked replay/supplier precheck -> reserve GRD outside any transaction -> locked save
 * (re-authorize, re-check replay and supplier, insert order, command, audit and outbox together).
 * Deliberately partial: no files, HTTP route, finance notice or trip reminder exists yet, so nothing here sends or
 * schedules anything; the queued outbox event has no delivery worker.
 */
final class GroundCreation
{
    public const COMMAND = 'ground_transport.create';

    /** Shared command model: a fixed server scope for creation, since no record exists yet. */
    public const SCOPE = 'new';

    public const EVENT = 'ground_transport.created';

    /** Server-derived GroundInput results that are never stored on the order row. */
    private const DERIVED = ['profit_amount' => true, 'is_loss' => true, 'loss_confirmed' => true];

    public function __construct(
        private readonly TicketCreatorAccess $access,
        private readonly GroundInput $input,
        private readonly GroundNumbers $numbers,
        private readonly UserSessionRows $digests,
    ) {}

    /** @return array{public_id: string, replayed: bool} */
    public function create(Session $session, string $idempotencyKey, array $input): array
    {
        $this->access->asCreator($session, fn (): null => null);
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $idempotencyKey) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('reservation_ground.idempotency_key')]]);
        }
        $values = $this->input->normalize($input);
        $hash = $this->payloadHash($values);

        $replay = $this->access->asCreator($session, function (object $user) use ($idempotencyKey, $hash, $values): ?array {
            $prior = $this->priorResult($user, $idempotencyKey, $hash);
            if ($prior === null) {
                $this->lockSupplier($values['supplier_id']);
            }

            return $prior;
        });
        if ($replay !== null) {
            return $replay;
        }

        $command = ['key' => $idempotencyKey, 'hash' => $hash, 'public_id' => $this->numbers->reserve(), 'values' => $values];

        return $this->access->asCreator($session, fn (object $user): array => $this->priorResult($user, $command['key'], $command['hash']) ?? $this->save($user, $command));
    }

    /**
     * The normalized values: discarded hidden fields never reach the digest, and the confirmation counts only where it
     * is required, so a retained checkbox on a non-loss order does not turn a retry into a conflict.
     */
    private function payloadHash(array $values): string
    {
        $values['loss_confirmed'] = $values['is_loss'] && $values['loss_confirmed'];
        $canonical = json_encode(['ground_transport' => $values], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->digests->digest('caesar:command:'.self::COMMAND.':v1', $canonical);
    }

    /** The active supplier, share-locked so it cannot be deactivated or renamed before commit; returns the name to snapshot. */
    private function lockSupplier(int $supplierId): string
    {
        $supplier = DB::connection('mariadb')->table('reservation_suppliers')->where('id', $supplierId)->sharedLock()->first(['name_ar', 'status']);
        if ($supplier === null || $supplier->status !== 'active') {
            throw ValidationException::withMessages(['supplier_id' => [__('reservation_ground.supplier_unavailable')]]);
        }

        return $supplier->name_ar;
    }

    /** Same actor/key: identical payload returns the committed order through the real creation_command_id FK; a different payload is refused. */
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
            throw ValidationException::withMessages(['idempotency_key' => [__('reservation_ground.idempotency_conflict')]]);
        }
        if ($attempt->state !== 'completed') {
            throw ValidationException::withMessages(['idempotency_key' => [__('reservation_ground.idempotency_pending')]]);
        }
        $order = $database->table('ground_transport_orders')->where('creation_command_id', $attempt->id)
            ->first(['id', 'public_id', 'creator_user_id', 'department_id']);
        if ($order === null || $attempt->result_kind !== 'ground_transport' || (int) $attempt->result_id !== (int) $order->id
            || (int) $order->creator_user_id !== (int) $user->id || (int) $order->department_id !== (int) $user->current_department_id) {
            throw new RuntimeException('Ground transport create command result is inconsistent.');
        }

        return ['public_id' => $order->public_id, 'replayed' => true];
    }

    /**
     * One atomic save inside the caller's locked transaction. The command starts as processing so the order is inserted
     * already linked to it, then completes with the order as its result.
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
        $orderId = (int) $database->table('ground_transport_orders')->insertGetId(array_diff_key($values, self::DERIVED) + [
            'public_id' => $command['public_id'], 'creator_user_id' => $user->id, 'department_id' => $user->current_department_id,
            'supplier_name_snapshot' => $supplierName, 'version' => 1, 'creation_command_id' => $commandId,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $database->table('command_attempts')->where('id', $commandId)->where('state', 'processing')
            ->update(['state' => 'completed', 'result_kind' => 'ground_transport', 'result_id' => $orderId, 'completed_at' => $now]);
        $this->audit($user, $orderId, $command, $now);
        $database->table('outbox_events')->insert([
            'event_key' => self::EVENT.':'.$orderId, 'event_type' => self::EVENT, 'aggregate_kind' => 'ground_transport',
            'aggregate_id' => $orderId, 'payload_ref' => 'ground_transport_orders:'.$orderId.':v1',
            'state' => 'queued', 'available_at' => $now, 'created_at' => $now,
        ]);

        return ['public_id' => $command['public_id'], 'replayed' => false];
    }

    /** Bounded allowlist: identifiers, currency, reminder and the confirmed loss; no names, route, notes or other amounts. */
    private function audit(object $user, int $orderId, array $command, string $now): void
    {
        $values = $command['values'];
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => self::EVENT, 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
            'actor_department_id' => $user->current_department_id, 'subject_type' => 'ground_transport', 'subject_id' => $orderId,
            'department_id' => $user->current_department_id,
            'after_json' => json_encode([
                'public_id' => $command['public_id'], 'currency' => $values['currency'], 'reminder_offset_hours' => $values['reminder_offset_hours'],
                'version' => 1, 'loss_amount' => $values['is_loss'] ? $values['profit_amount'] : null, 'loss_confirmed' => $values['is_loss'] && $values['loss_confirmed'],
            ], JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => $now,
        ]);
    }
}
