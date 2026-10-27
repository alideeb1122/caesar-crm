<?php

namespace App\Reservations;

use App\Finance\FinanceNotifications;
use App\Identity\UserSessionRows;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Idempotent head correction of a saved air ticket's fields and fare lines (S-06-C1). Only the active RESERVATIONS head of
 * the ticket's own department corrects; the files stay as they are. One locked transaction compares the expected version,
 * rewrites the row and its lines, and stores the immutable revision, the command, audit, outbox and the frozen finance
 * correction notice together. No number is reserved and nothing is sent here; any refusal or failure writes nothing.
 */
final class TicketCorrection
{
    public const COMMAND = 'air_ticket.correct';

    public const EVENT = 'air_ticket.corrected';

    public const REASON_MAX = 1000;

    /** Server-derived TicketInput results that are never stored on the ticket row. */
    private const DERIVED = ['profit_amount' => true, 'is_loss' => true, 'lines' => true, 'loss_confirmed' => true];

    /** The ticket's business fields kept in a revision snapshot; identity, ownership, version and times never change here. */
    private const SNAPSHOT_COLUMNS = ['operation_type', 'payment_status', 'cash_location', 'customer_type', 'agent_rep_name', 'customer_name',
        'passenger_name', 'supplier_id', 'supplier_name_snapshot', 'pnr', 'flight_at_utc', 'currency', 'adult_count', 'child_count', 'infant_count',
        'fare_mode', 'total_sale_amount', 'total_cost_amount', 'refund_to_customer', 'refund_from_supplier', 'notes'];

    /** Joiners are valid in Arabic text; other control and format characters are refused like TicketInput does. */
    private const UNSAFE = '/(?![\x{200C}\x{200D}\n])[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}]/u';

    public function __construct(
        private readonly TicketCreatorAccess $access,
        private readonly TicketInput $input,
        private readonly UserSessionRows $digests,
        private readonly FinanceNotifications $finance,
    ) {}

    /**
     * $input is the full corrected form (TicketInput fields); $reason is required. The same actor, key and payload return the
     * committed result even after later versions; a changed payload under the same key is refused.
     *
     * @return array{public_id: string, version: int, replayed: bool}
     */
    public function correct(Session $session, string $publicId, int $expectedVersion, string $idempotencyKey, array $input, mixed $reason): array
    {
        $this->access->asHead($session, fn (): null => null);
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $idempotencyKey) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('reservation_ticket.idempotency_key')]]);
        }
        $reason = $this->reason($reason);
        $values = $this->input->normalize($input);
        $hash = $this->payloadHash($publicId, $expectedVersion, $values, $reason);

        return $this->access->asHead($session, function (object $user) use ($publicId, $expectedVersion, $idempotencyKey, $values, $reason, $hash): array {
            $database = DB::connection('mariadb');
            $ticket = $database->table('air_tickets')->where('public_id', $publicId)->lockForUpdate()
                ->first(['id', 'public_id', 'department_id', 'supplier_id', 'version']);
            if ($ticket === null || (int) $ticket->department_id !== (int) $user->current_department_id) {
                throw new AuthorizationException(__('reservation_ticket.correction_forbidden'));
            }
            $prior = $this->priorResult($user, $ticket, $idempotencyKey, $hash);
            if ($prior !== null) {
                return $prior;
            }
            if ((int) $ticket->version !== $expectedVersion) {
                throw ValidationException::withMessages(['expected_version' => [__('reservation_ticket.correction_stale')]]);
            }

            return $this->save($user, $ticket, ['key' => $idempotencyKey, 'hash' => $hash, 'values' => $values, 'reason' => $reason]);
        });
    }

    /** Required one bounded reason: safe UTF-8, line endings as \n, trimmed; nothing is truncated. */
    private function reason(mixed $reason): string
    {
        $clean = is_string($reason) && mb_check_encoding($reason, 'UTF-8') ? trim(preg_replace('/\r\n|\r/', "\n", $reason)) : null;
        $error = match (true) {
            $clean === null || preg_match(self::UNSAFE, $clean) === 1 => __('reservation_ticket.invalid'),
            $clean === '' => __('reservation_ticket.required'),
            mb_strlen($clean, 'UTF-8') > self::REASON_MAX => __('reservation_ticket.too_long', ['max' => self::REASON_MAX]),
            default => null,
        };
        if ($error !== null) {
            throw ValidationException::withMessages(['reason' => [$error]]);
        }

        return $clean;
    }

    /** Keyed digest of the target, expected version, normalized values and reason; the body itself is never stored. */
    private function payloadHash(string $publicId, int $expectedVersion, array $values, string $reason): string
    {
        $values['loss_confirmed'] = $values['is_loss'] && $values['loss_confirmed'];
        $canonical = json_encode(['ticket' => $publicId, 'expected_version' => $expectedVersion, 'values' => $values, 'reason' => $reason],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->digests->digest('caesar:command:'.self::COMMAND.':v1', $canonical);
    }

    /** Same actor/ticket/key: an identical payload returns its committed revision through the real command_id FK. */
    private function priorResult(object $user, object $ticket, string $key, string $hash): ?array
    {
        $database = DB::connection('mariadb');
        $attempt = $database->table('command_attempts')->where('actor_user_id', $user->id)->where('command_type', self::COMMAND)
            ->where('scope_key', 'air_ticket:'.$ticket->id)->where('idempotency_key', $key)->lockForUpdate()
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
        $revision = $database->table('reservation_revisions')->where('command_id', $attempt->id)->first(['id', 'air_ticket_id', 'to_version', 'actor_user_id']);
        if ($revision === null || $attempt->result_kind !== 'reservation_revision' || (int) $attempt->result_id !== (int) $revision->id
            || (int) $revision->air_ticket_id !== (int) $ticket->id || (int) $revision->actor_user_id !== (int) $user->id) {
            throw new RuntimeException('Air ticket correction command result is inconsistent.');
        }

        return ['public_id' => $ticket->public_id, 'version' => (int) $revision->to_version, 'replayed' => true];
    }

    /**
     * One atomic correction inside the caller's locked transaction. Lines are removed before the row changes so the
     * (id, fare_mode) key never blocks a mode switch, then the new lines follow. A normalized no-op rolls everything back.
     *
     * @param  array{key: string, hash: string, values: array, reason: string}  $command
     */
    private function save(object $user, object $ticket, array $command): array
    {
        $database = DB::connection('mariadb');
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $values = $command['values'];
        $version = (int) $ticket->version;
        $before = $this->snapshot((int) $ticket->id);
        // An unchanged supplier keeps its saved name even if it was deactivated since; a newly chosen one must be active.
        $row = array_diff_key($values, self::DERIVED);
        if ($values['supplier_id'] !== (int) $ticket->supplier_id) {
            $supplier = $database->table('reservation_suppliers')->where('id', $values['supplier_id'])->sharedLock()->first(['name_ar', 'status']);
            if ($supplier === null || $supplier->status !== 'active') {
                throw ValidationException::withMessages(['supplier_id' => [__('reservation_ticket.supplier_unavailable')]]);
            }
            $row['supplier_name_snapshot'] = $supplier->name_ar;
        }

        $commandId = (int) $database->table('command_attempts')->insertGetId([
            'actor_user_id' => $user->id, 'command_type' => self::COMMAND, 'scope_key' => 'air_ticket:'.$ticket->id, 'idempotency_key' => $command['key'],
            'payload_hash' => $command['hash'], 'state' => 'processing', 'result_kind' => null, 'result_id' => null,
            'created_at' => $now, 'completed_at' => null,
        ]);
        $database->table('ticket_fare_lines')->where('air_ticket_id', $ticket->id)->delete();
        if ($database->table('air_tickets')->where('id', $ticket->id)->where('version', $version)
            ->update($row + ['version' => $version + 1, 'updated_at' => $now]) !== 1) {
            throw new RuntimeException('The locked air ticket version changed during correction.');
        }
        foreach ($values['lines'] as $line) {
            $database->table('ticket_fare_lines')->insert($line + ['air_ticket_id' => $ticket->id, 'fare_mode' => $values['fare_mode']]);
        }
        $after = $this->snapshot((int) $ticket->id);
        $changed = array_keys(array_filter($after, fn (mixed $value, string $field): bool => $before[$field] !== $value, ARRAY_FILTER_USE_BOTH));
        if ($changed === []) {
            throw ValidationException::withMessages(['correction' => [__('reservation_ticket.correction_unchanged')]]);
        }

        $revisionId = (int) $database->table('reservation_revisions')->insertGetId([
            'air_ticket_id' => $ticket->id, 'command_id' => $commandId, 'from_version' => $version, 'to_version' => $version + 1,
            'before_snapshot' => $this->json($before), 'after_snapshot' => $this->json($after), 'changed_fields' => $this->json($changed),
            'reason' => $command['reason'], 'actor_user_id' => $user->id, 'created_at' => $now,
        ]);
        $database->table('command_attempts')->where('id', $commandId)->where('state', 'processing')
            ->update(['state' => 'completed', 'result_kind' => 'reservation_revision', 'result_id' => $revisionId, 'completed_at' => $now]);
        $this->audit($user, $ticket, $revisionId, $changed, $values, $now);
        $database->table('outbox_events')->insert([
            'event_key' => self::EVENT.':'.$revisionId, 'event_type' => self::EVENT, 'aggregate_kind' => 'air_ticket',
            'aggregate_id' => $ticket->id, 'payload_ref' => 'air_tickets:'.$ticket->id.':v'.($version + 1),
            'state' => 'queued', 'available_at' => $now, 'created_at' => $now,
        ]);
        $this->finance->airTicketCorrection($revisionId, $user, $now);

        return ['public_id' => $ticket->public_id, 'version' => $version + 1, 'replayed' => false];
    }

    /** Business fields, fare lines and active file IDs/names as stored now; never storage keys, hashes or paths. */
    private function snapshot(int $ticketId): array
    {
        $database = DB::connection('mariadb');
        $snapshot = (array) $database->table('air_tickets')->where('id', $ticketId)->first(self::SNAPSHOT_COLUMNS);
        foreach (['supplier_id', 'adult_count', 'child_count', 'infant_count'] as $field) {
            $snapshot[$field] = (int) $snapshot[$field];
        }
        $snapshot['fare_lines'] = $database->table('ticket_fare_lines')->where('air_ticket_id', $ticketId)->orderBy('passenger_category')
            ->get(['passenger_category', 'passenger_count_snapshot', 'unit_sale_amount', 'unit_cost_amount', 'line_sale_amount', 'line_cost_amount'])
            ->map(fn (object $line): array => ['passenger_count_snapshot' => (int) $line->passenger_count_snapshot] + (array) $line)->all();
        $snapshot['files'] = $database->table('reservation_attachments')->where('air_ticket_id', $ticketId)->whereNull('removed_at')->orderBy('id')
            ->get(['id', 'safe_name'])->map(fn (object $file): array => ['id' => (int) $file->id, 'name' => $file->safe_name])->all();

        return $snapshot;
    }

    /** Bounded allowlist like creation: identifiers, versions, changed field names and the auditable ordinary loss; no reason text. */
    private function audit(object $user, object $ticket, int $revisionId, array $changed, array $values, string $now): void
    {
        $ordinaryLoss = $values['is_loss'] && in_array($values['operation_type'], TicketInput::ORDINARY_OPERATIONS, true);
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => self::EVENT, 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
            'actor_department_id' => $user->current_department_id, 'subject_type' => 'air_ticket', 'subject_id' => $ticket->id,
            'department_id' => $ticket->department_id,
            'after_json' => $this->json([
                'public_id' => $ticket->public_id, 'revision_id' => $revisionId, 'from_version' => (int) $ticket->version, 'version' => (int) $ticket->version + 1,
                'changed_fields' => $changed, 'operation_type' => $values['operation_type'], 'currency' => $values['currency'],
                'loss_amount' => $ordinaryLoss ? $values['profit_amount'] : null, 'loss_confirmed' => $ordinaryLoss && $values['loss_confirmed'],
            ]),
            'result' => 'success', 'occurred_at' => $now,
        ]);
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
