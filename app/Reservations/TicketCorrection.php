<?php

namespace App\Reservations;

use App\Finance\FinanceNotifications;
use App\Identity\UserSessionRows;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Idempotent correction of a saved air ticket's fields, fare lines and files (S-06-C1/U1/O1): the active RESERVATIONS head
 * stays in the ticket's own department; the exceptional Owner path requires its real Owner session. Order like TicketCreation: authorize -> normalize and inspect
 * new files -> locked replay/version/removal precheck -> stage new files once -> locked save (re-check replay, version and
 * removals, rewrite the row and its lines, mark removed files logically, add pending_scan rows, and store the immutable
 * revision, command, audit, outbox and frozen finance notice together) -> keep or discard the staged copies. Removed files
 * keep their bytes and metadata. Nothing is sent here; any refusal or failure writes nothing.
 */
final class TicketCorrection
{
    public const COMMAND = 'air_ticket.correct';

    public const EVENT = 'air_ticket.corrected';

    public const REASON_MAX = 1000;

    /** Server-derived TicketInput results that are never stored on the ticket row. */
    private const DERIVED = ['profit_amount' => true, 'is_loss' => true, 'lines' => true, 'loss_confirmed' => true];

    /** The ticket's business fields kept in a revision snapshot; identity, ownership, version and times never change here. */
    private const SNAPSHOT_COLUMNS = ['operation_type', 'payment_status', 'cash_location', 'cash_method', 'cash_channel', 'customer_type', 'agent_rep_name', 'customer_name',
        'passenger_name', 'supplier_id', 'supplier_name_snapshot', 'pnr', 'booking_reference', 'flight_at_utc', 'currency', 'adult_count', 'child_count', 'infant_count',
        'fare_mode', 'total_sale_amount', 'total_cost_amount', 'refund_to_customer', 'refund_from_supplier', 'notes'];

    /** Joiners are valid in Arabic text; other control and format characters are refused like TicketInput does. */
    private const UNSAFE = '/(?![\x{200C}\x{200D}\n])[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}]/u';

    public function __construct(
        private readonly TicketCreatorAccess $access,
        private readonly TicketInput $input,
        private readonly UserSessionRows $digests,
        private readonly FinanceNotifications $finance,
        private readonly TicketPendingUploads $uploads,
    ) {}

    /**
     * $input is the full corrected form (TicketInput fields); $reason is required. $files optionally changes the files:
     * ['remove' => list of active file IDs of this ticket, 'attachments' => new uploads]; null keeps them as they are. The
     * same actor, key and payload return the committed result even after later versions; a changed payload under the same
     * key is refused. $asOwner is set only by the Owner's own routes (S-06-O1): the same correction through the Owner
     * session for a ticket of any department; the ticket keeps its department, creator and public ID, and the notice
     * goes to that original department's recipients.
     *
     * @return array{public_id: string, version: int, replayed: bool}
     */
    public function correct(Session $session, string $publicId, int $expectedVersion, string $idempotencyKey, array $input, mixed $reason, ?array $files = null, bool $asOwner = false): array
    {
        $gate = fn (callable $action): mixed => $asOwner ? $this->access->asOwner($session, $action) : $this->access->asHead($session, $action);
        $gate(fn (): null => null);
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $idempotencyKey) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('reservation_ticket.idempotency_key')]]);
        }
        $reason = $this->reason($reason);
        $values = $this->input->normalize($input, allowLegacy: true);
        $remove = $this->removeIds($files['remove'] ?? []);
        $uploads = $files['attachments'] ?? [];
        $inspected = $uploads === [] ? [] : $this->uploads->inspect($uploads);
        $hash = $this->payloadHash($publicId, $expectedVersion, $values, $reason, $files === null ? null : ['remove' => $remove, 'files' => $inspected]);
        $command = ['key' => $idempotencyKey, 'hash' => $hash, 'values' => $values, 'reason' => $reason, 'remove' => $remove, 'files' => $inspected];

        // Replay is checked before the version and the file set, so a committed retry still answers after its removals.
        $replay = $gate(function (object $user) use ($publicId, $expectedVersion, $command, $asOwner): ?array {
            $ticket = $this->lockTicket($user, $publicId, $asOwner);

            return $this->priorResult($user, $ticket, $command['key'], $command['hash'])
                ?? $this->checkCurrent($ticket, $expectedVersion, $command);
        });
        if ($replay !== null) {
            return $replay;
        }

        $command += $this->uploads->stage($inspected);
        // 'running' while the callback may still be rolled back; 'completed' once it returned and commit was attempted.
        $phase = 'running';
        try {
            $result = $gate(function (object $user) use ($publicId, $expectedVersion, $command, $asOwner, &$phase): array {
                $ticket = $this->lockTicket($user, $publicId, $asOwner);
                $result = $this->priorResult($user, $ticket, $command['key'], $command['hash'])
                    ?? $this->checkCurrent($ticket, $expectedVersion, $command) ?? $this->save($user, $ticket, $command);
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
     * The locked ticket of the head's own department; any other ticket is refused like a missing one. For the Owner, the
     * ticket's original department row is share-locked like the head's own, so its recipient set cannot change underneath.
     */
    private function lockTicket(object $user, string $publicId, bool $asOwner): object
    {
        $database = DB::connection('mariadb');
        $ticket = $database->table('air_tickets')->where('public_id', $publicId)->lockForUpdate()
            ->first(['id', 'public_id', 'department_id', 'supplier_id', 'version', 'payment_status', 'cash_location', 'cash_method', 'cash_channel']);
        if ($ticket === null || (! $asOwner && (int) $ticket->department_id !== (int) $user->current_department_id)) {
            throw new AuthorizationException(__('reservation_ticket.correction_forbidden'));
        }
        if ($asOwner) {
            $database->table('departments')->where('id', $ticket->department_id)->sharedLock()->value('id');
        }

        return $ticket;
    }

    /**
     * The expected version is current, every file to remove is an active file of this ticket, and 1-10 files remain after
     * the change. Always null: it only refuses.
     */
    private function checkCurrent(object $ticket, int $expectedVersion, array $command): null
    {
        if ((int) $ticket->version !== $expectedVersion) {
            throw ValidationException::withMessages(['expected_version' => [__('reservation_ticket.correction_stale')]]);
        }
        TicketInput::requireReceipt($command['values'], $ticket);
        $active = DB::connection('mariadb')->table('reservation_attachments')->where('air_ticket_id', $ticket->id)->whereNull('removed_at')
            ->lockForUpdate()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        if (array_diff($command['remove'], $active) !== []) {
            throw ValidationException::withMessages(['remove_attachments' => [__('reservation_ticket.remove_unavailable')]]);
        }
        $total = count($active) - count($command['remove']) + count($command['files']);
        if ($total < 1 || $total > TicketPendingUploads::MAX_FILES) {
            throw ValidationException::withMessages(['attachments' => [__('reservation_ticket.files_count', ['max' => TicketPendingUploads::MAX_FILES])]]);
        }

        return null;
    }

    /**
     * File IDs to remove: a plain list of unique positive decimal IDs (as posted or as integers), sorted for the digest.
     * Anything else is refused rather than filtered.
     *
     * @return list<int>
     */
    private function removeIds(mixed $ids): array
    {
        $valid = is_array($ids) && array_is_list($ids) && count($ids) <= TicketPendingUploads::MAX_FILES;
        $clean = [];
        foreach ($valid ? $ids : [] as $id) {
            $text = is_int($id) ? (string) $id : $id;
            if (! is_string($text) || preg_match('/\A[1-9][0-9]{0,18}\z/', $text) !== 1 || (strlen($text) === 19 && strcmp($text, (string) PHP_INT_MAX) > 0)
                || isset($clean[$text])) {
                $valid = false;
                break;
            }
            $clean[$text] = (int) $text;
        }
        if (! $valid) {
            throw ValidationException::withMessages(['remove_attachments' => [__('reservation_ticket.invalid')]]);
        }
        $clean = array_values($clean);
        sort($clean);

        return $clean;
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

    /**
     * Keyed digest of the target, expected version, normalized values, reason and, when files change, the sorted removed IDs
     * and the new files' metadata (name, type, size, content hash; never paths or storage keys). A correction without a file
     * change keeps its original digest. The body itself is never stored.
     */
    private function payloadHash(string $publicId, int $expectedVersion, array $values, string $reason, ?array $files): string
    {
        // Retain the digest of requests submitted before receipt details existed.
        if ($values['cash_method'] === null && $values['cash_channel'] === null) {
            unset($values['cash_method'], $values['cash_channel']);
        }
        $values['loss_confirmed'] = $values['is_loss'] && $values['loss_confirmed'];
        // A correction without a booking reference keeps the digest it had before the field existed (TKT-PDF-INTAKE).
        if ($values['booking_reference'] === null) {
            unset($values['booking_reference']);
        }
        $payload = ['ticket' => $publicId, 'expected_version' => $expectedVersion, 'values' => $values, 'reason' => $reason];
        if ($files !== null && ($files['remove'] !== [] || $files['files'] !== [])) {
            $payload['files'] = ['remove' => $files['remove'], 'add' => array_map(fn (array $file): array => [$file['original_name'], $file['mime_type'], $file['size_bytes'], $file['sha256']], $files['files'])];
        }
        $canonical = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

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
     * @param  array{key: string, hash: string, values: array, reason: string, remove: list<int>, files: array, storage_backend: string, storage_offload: bool, storage_keys: list<string>}  $command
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
        // Logical removal only: the bytes, hash and scan times stay for history and earlier notices (D-194).
        if ($command['remove'] !== [] && $database->table('reservation_attachments')->where('air_ticket_id', $ticket->id)->whereIn('id', $command['remove'])
            ->whereNull('removed_at')->update(['scan_status' => 'removed', 'removed_at' => $now, 'removed_by_user_id' => $user->id]) !== count($command['remove'])) {
            throw new RuntimeException('A locked air ticket file changed during correction.');
        }
        foreach ($command['files'] as $index => $file) {
            // Like creation, every new file waits for a future real scanner.
            $database->table('reservation_attachments')->insert([
                'air_ticket_id' => $ticket->id, 'storage_key' => $command['storage_keys'][$index], 'storage_backend' => $command['storage_backend'],
                'offload_pending_at' => $command['storage_offload'] ? $now : null, 'original_name' => $file['original_name'],
                'safe_name' => $file['safe_name'], 'mime_type' => $file['mime_type'], 'size_bytes' => $file['size_bytes'], 'sha256' => $file['sha256'],
                'scan_status' => 'pending_scan', 'uploaded_by_user_id' => $user->id, 'created_at' => $now,
            ]);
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

    /** Business fields, fare lines and active file IDs, names and scan status as stored now; never storage keys, hashes or paths. */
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
            // The scan status as seen here is the removal's proof (FinanceMessage::ticketRemovalProof): only a file this
            // revision saw available may keep serving earlier notices after it is removed.
            ->get(['id', 'safe_name', 'scan_status'])->map(fn (object $file): array => ['id' => (int) $file->id, 'name' => $file->safe_name, 'scan_status' => $file->scan_status])->all();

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
