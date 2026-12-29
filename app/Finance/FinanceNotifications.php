<?php

namespace App\Finance;

use App\Visa\VisaFileReadiness;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Finance notification intent written inside the business transaction that approved the record (D-145/D-152/D-156/D-157/D-163).
 * A queued row is only the intent: nothing here sends mail, schedules an outbox row or claims delivery. Everything the
 * notification shows is fixed now from persisted rows: the two approved versions, the effective recipients and the files.
 */
final class FinanceNotifications
{
    /**
     * Event types produced, rendered and sent today: the request, the approved change and the visa administrative correction
     * (rendered by FinanceMessage from its frozen correction context). void has no producer.
     */
    public const SENDABLE = ['request', 'approved_change', 'administrative_correction'];

    public function __construct(private readonly VisaFileReadiness $readiness) {}

    /**
     * The approved_change notification of the request's new current version, called by the accepting transaction after the
     * version is stored. The caller holds the request row lock and, through the head access check, a shared lock on the
     * department row that settings writers lock for update first, so the recipient set cannot change underneath.
     */
    public function approvedChange(object $request, int $version, object $actor, string $now): int
    {
        $database = DB::connection('mariadb');
        if ($database->transactionLevel() < 1) {
            throw new RuntimeException('An approved change notification is written only inside the approving transaction.');
        }
        $record = $database->table('visa_requests')->where('id', $request->id)
            ->first(['id', 'public_id', 'department_id', 'creator_user_id', 'current_version']);
        $versions = $database->table('visa_request_versions')->where('visa_request_id', $request->id)->whereIn('version_number', [$version - 1, $version])
            ->orderBy('version_number')->get(['version_number', 'approved_snapshot', 'traveler_passports_snapshot', 'attachment_ids_snapshot', 'source_kind', 'source_id', 'approved_by_user_id', 'approved_at', 'locked_at']);
        $after = $versions->last();
        // The approved proposal the version came from, bound to the same request through its change request.
        $proposal = $after?->source_kind === 'change_proposal' && $after->source_id !== null
            ? $database->table('visa_change_proposals as p')->join('visa_change_requests as c', 'c.id', '=', 'p.change_request_id')
                ->where('p.id', $after->source_id)->where('c.visa_request_id', $request->id)
                ->first(['p.id', 'p.employee_note', 'p.state', 'p.decided_by_user_id', 'p.decided_at', 'c.state as change_state'])
            : null;
        if ($record === null || (int) $record->current_version !== $version || $versions->count() !== 2 || $proposal === null
            || $after->locked_at === null || (int) $after->approved_by_user_id !== (int) $actor->id || $after->approved_at !== $now
            || $proposal->state !== 'approved' || $proposal->change_state !== 'approved'
            || (int) $proposal->decided_by_user_id !== (int) $actor->id || $proposal->decided_at !== $now) {
            throw new RuntimeException('An approved change notification needs the locked current version just approved by the actor.');
        }

        $recipients = $this->recipients($record, 'approved_change', $now, 'visa_change.finance_recipients_missing');
        $files = $this->files($record, json_decode($after->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR));

        return $this->store($record, $this->payload($record, $versions->all(), ['type' => 'approved_change', 'actor' => $actor, 'at' => $now, 'frozen' => [
            'source_proposal_id' => (int) $proposal->id, 'employee_note' => $proposal->employee_note,
        ]]), $recipients, $files);
    }

    /**
     * Whether an administrative correction may follow the request's finance history now (D-143/D-152): the latest notice
     * belongs to the current version and is either delivered to every recipient, or failed_attention for every recipient with
     * no open attempt and no pending manual retry (that notice is then superseded by the correction). Every earlier notice is
     * delivered or already superseded. Anything queued, in flight, partial, unknown or mixed blocks; nothing is resent or settled.
     * With $lock the rows are locked in the worker's order: notifications, then the latest one's recipients, attempts and manual
     * requests. Returns the verdict and the latest notice (id, status); only 'delivered' and 'failed_attention' allow a correction.
     *
     * @return array{verdict: string, notice: ?object}
     */
    public function correctionGate(int $requestId, int $currentVersion, bool $lock): array
    {
        $database = DB::connection('mariadb');
        $query = $database->table('finance_notifications')->where('visa_request_id', $requestId)->orderBy('id');
        $notices = ($lock ? $query->lockForUpdate() : $query)->get(['id', 'event_type', 'record_version', 'status']);
        $latest = $notices->sortBy([['record_version', 'desc'], ['id', 'desc']])->first();
        if ($latest === null) {
            return ['verdict' => 'unsupported', 'notice' => null];
        }
        $notice = (object) ['id' => (int) $latest->id, 'status' => $latest->status];
        $lockable = fn ($builder) => $lock ? $builder->lockForUpdate() : $builder;
        $recipients = $lockable($database->table('finance_recipients')->where('finance_notification_id', $latest->id)->orderBy('id'))->get(['id', 'delivery_status']);
        $ids = $recipients->pluck('id')->all();
        $open = $lockable($database->table('finance_delivery_attempts')->whereIn('finance_recipient_id', $ids)->orderBy('finance_recipient_id')->orderBy('attempt_number'))
            ->get(['finished_at'])->contains('finished_at', null);
        $requested = $lockable($database->table('finance_manual_retries')->whereIn('finance_recipient_id', $ids)->whereNull('delivery_attempt_id')
            ->whereNull('cancelled_at')->orderBy('id'))->get(['id'])->isNotEmpty();
        $every = fn (string $status): bool => $recipients->isNotEmpty() && $recipients->every(fn (object $recipient): bool => $recipient->delivery_status === $status);

        $verdict = match (true) {
            (int) $latest->record_version !== $currentVersion || ! in_array($latest->event_type, ['request', 'approved_change', 'administrative_correction'], true) => 'unsupported',
            $notices->contains(fn (object $row): bool => $row->id !== $latest->id && ! in_array($row->status, ['delivered', 'superseded_by_correction'], true)) => 'history',
            $latest->status === 'unknown' || $recipients->contains('delivery_status', 'unknown') => 'unknown',
            $latest->status === 'delivered' => $every('delivered') && ! $open && ! $requested ? 'delivered' : 'mixed',
            $latest->status === 'failed_attention' => $every('failed_attention') && ! $open && ! $requested ? 'failed_attention' : 'mixed',
            in_array($latest->status, ['queued', 'processing', 'retry_wait', 'partial'], true) => 'busy',
            default => 'unsupported',
        };

        return ['verdict' => $verdict, 'notice' => $notice];
    }

    /**
     * The administrative_correction notice of the request's new current version (D-143/D-152/D-157), called by
     * VisaAdministrativeCorrection after it stored the version, under the locks taken by correctionGate. It links the latest
     * earlier notice, which must be $correction['previous']; a failed_attention previous notice is superseded by this one in the
     * same transaction and can never be sent afterwards, a delivered one stays as it is. The file set is the unchanged
     * approved set of the previous version. Nothing is sent here.
     *
     * @param  array{actor: object, at: string, reason: string, actor_role: string, command_id: int, previous: int, supersede: bool}  $correction
     */
    public function administrativeCorrection(object $request, int $version, array $correction): int
    {
        $actor = $correction['actor'];
        $now = $correction['at'];
        $database = DB::connection('mariadb');
        if ($database->transactionLevel() < 1) {
            throw new RuntimeException('An administrative correction notification is written only inside the correcting transaction.');
        }
        $record = $database->table('visa_requests')->where('id', $request->id)
            ->first(['id', 'public_id', 'department_id', 'creator_user_id', 'current_version']);
        $versions = $database->table('visa_request_versions')->where('visa_request_id', $request->id)->whereIn('version_number', [$version - 1, $version])
            ->orderBy('version_number')->get(['version_number', 'approved_snapshot', 'traveler_passports_snapshot', 'attachment_ids_snapshot', 'source_kind', 'source_id', 'approved_by_user_id', 'approved_at', 'locked_at']);
        $after = $versions->last();
        if ($record === null || (int) $record->current_version !== $version || $versions->count() !== 2
            || $after->source_kind !== 'administrative_correction' || (int) $after->source_id !== $correction['command_id']
            || $after->locked_at !== $now || (int) $after->approved_by_user_id !== (int) $actor->id || $after->approved_at !== $now
            || $after->attachment_ids_snapshot !== $versions->first()->attachment_ids_snapshot) {
            throw new RuntimeException('An administrative correction notification needs the locked current version just corrected by the actor.');
        }

        $recipients = $this->recipients($record, 'administrative_correction', $now, 'visa_admin.finance_recipients_missing');
        $files = $this->files($record, json_decode($after->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR));
        $id = $this->store($record, $this->payload($record, $versions->all(), ['type' => 'administrative_correction', 'actor' => $actor, 'at' => $now, 'frozen' => ['correction' => [
            'reason' => $correction['reason'], 'actor_role' => $correction['actor_role'], 'command_id' => $correction['command_id'],
            'previous_notification_id' => $correction['previous'], 'superseded_notification_id' => $correction['supersede'] ? $correction['previous'] : null,
        ]]]), $recipients, $files);
        if ((int) $database->table('finance_notifications')->where('id', $id)->value('previous_notification_id') !== $correction['previous']) {
            throw new RuntimeException('An administrative correction notification must link the notice it was checked against.');
        }
        if ($correction['supersede'] && $database->table('finance_notifications')->where('id', $correction['previous'])->where('status', 'failed_attention')
            ->update(['status' => 'superseded_by_correction', 'superseded_by_id' => $id, 'next_attempt_at' => null]) !== 1) {
            throw new RuntimeException('Only the checked failed_attention notice can be superseded by a correction.');
        }

        return $id;
    }

    /**
     * The first finance notice of a new request (D-255), written by the head's former initial approval after it locked the
     * current version as approved by the actor now; same lock assumptions as approvedChange. It is the request's first notice,
     * so nothing is linked before it; a later approved_change links back to it through its own lookup. S14 retired that
     * approval, so no live command calls this any more: historical request notices keep their rendering, delivery and retry,
     * and this producer stays the single definition of their shape (the legacy test fixtures reproduce them with it).
     */
    public function request(object $request, int $version, object $actor, string $now): int
    {
        $database = DB::connection('mariadb');
        if ($database->transactionLevel() < 1) {
            throw new RuntimeException('A request notification is written only inside the approving transaction.');
        }
        $record = $database->table('visa_requests')->where('id', $request->id)
            ->first(['id', 'public_id', 'department_id', 'creator_user_id', 'current_version']);
        $row = $database->table('visa_request_versions')->where('visa_request_id', $request->id)->where('version_number', $version)
            ->first(['version_number', 'approved_snapshot', 'traveler_passports_snapshot', 'attachment_ids_snapshot', 'approved_by_user_id', 'approved_at', 'locked_at']);
        if ($record === null || (int) $record->current_version !== $version || $row === null || $row->locked_at !== $now
            || (int) $row->approved_by_user_id !== (int) $actor->id || $row->approved_at !== $now
            || $database->table('finance_notifications')->where('visa_request_id', $record->id)->sharedLock()->exists()) {
            throw new RuntimeException('A request notification needs the first locked current version just approved by the actor.');
        }
        $recipients = $this->recipients($record, 'request', $now, 'visa_initial_approval.finance_recipients_missing');
        $files = $this->files($record, json_decode($row->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR));
        $snapshot = json_decode($row->approved_snapshot, true, 512, JSON_THROW_ON_ERROR);

        return $this->store($record, [
            'public_id' => $record->public_id, 'event_type' => 'request', 'record_version' => $version,
            'department_id' => (int) $record->department_id, 'creator_user_id' => (int) $record->creator_user_id,
            'approved_by_user_id' => (int) $actor->id, 'approved_at' => $now,
            'record' => $snapshot + ['passports' => json_decode($row->traveler_passports_snapshot, true, 512, JSON_THROW_ON_ERROR),
                'profit_amount' => $this->profit($snapshot['sale_amount'], $snapshot['cost_amount'])],
            'display' => $this->display($record, (int) $actor->id), 'locale' => $this->locale(),
        ], $recipients, $files);
    }

    /**
     * The air ticket creation notice (D-091: no head approval), called by the creating transaction after the ticket, its fare
     * lines and its pending files were stored. The caller holds a shared lock on the department row (TicketCreatorAccess), so
     * the recipient set cannot change underneath. Files are frozen while still pending_scan: the notice stays queued with no
     * due time until TicketFinancePreparation finds every frozen file genuinely available; nothing here sends or schedules.
     */
    public function airTicket(int $ticketId, object $actor, string $now): int
    {
        $database = DB::connection('mariadb');
        if ($database->transactionLevel() < 1) {
            throw new RuntimeException('An air ticket finance notice is written only inside the creating transaction.');
        }
        $ticket = $database->table('air_tickets')->where('id', $ticketId)->first();
        if ($ticket === null || (int) $ticket->version !== 1 || (int) $ticket->creator_user_id !== (int) $actor->id || $ticket->created_at !== $now
            || $database->table('finance_notifications')->where('air_ticket_id', $ticketId)->sharedLock()->exists()) {
            throw new RuntimeException('An air ticket finance notice needs the ticket just created by the actor.');
        }
        $recipients = $this->recipients($ticket, 'request', $now, 'finance_recipients.ticket_missing');
        $files = $this->ticketFiles($ticketId);
        $lines = $database->table('ticket_fare_lines')->where('air_ticket_id', $ticketId)->orderBy('id')
            ->get(['passenger_category', 'passenger_count_snapshot', 'unit_sale_amount', 'unit_cost_amount', 'line_sale_amount', 'line_cost_amount']);
        $payload = [
            'module' => 'air_ticket', 'public_id' => $ticket->public_id, 'event_type' => 'request', 'record_version' => 1,
            'department_id' => (int) $ticket->department_id, 'creator_user_id' => (int) $ticket->creator_user_id, 'created_at' => $now,
            'record' => $this->ticketRecord($ticket, $lines) + $this->supplierNames($ticket),
            'files' => $files->map(fn (object $file): array => ['id' => (int) $file->id, 'name' => $file->safe_name, 'sha256' => $file->sha256])->all(),
            'display' => $this->display($ticket, (int) $ticket->creator_user_id), 'locale' => $this->locale(),
        ];

        return $this->storeReservation($ticket, $payload, $recipients, $files);
    }

    /**
     * The air ticket financial correction notice (S-06-C1), called by TicketCorrection after it stored the revision now. The
     * existing approved_change event carries it; no approval workflow exists. The full corrected record, before/after of every
     * changed value, the reason, the correcting actor and the UTC time are frozen from the revision snapshots; earlier notices stay as
     * they are and the new one links the latest of them. Same file wait as creation: queued with no due time.
     */
    public function airTicketCorrection(int $revisionId, object $actor, string $now): int
    {
        $database = DB::connection('mariadb');
        if ($database->transactionLevel() < 1) {
            throw new RuntimeException('An air ticket correction notice is written only inside the correcting transaction.');
        }
        $revision = $database->table('reservation_revisions')->where('id', $revisionId)->first();
        $ticket = $revision === null ? null : $database->table('air_tickets')->where('id', $revision->air_ticket_id)->first();
        if ($ticket === null || (int) $ticket->version !== (int) $revision->to_version || (int) $revision->actor_user_id !== (int) $actor->id
            || $revision->created_at !== $now || $ticket->updated_at !== $now) {
            throw new RuntimeException('An air ticket correction notice needs the revision just stored by the actor.');
        }
        $recipients = $this->recipients($ticket, 'approved_change', $now, 'reservation_ticket.correction_recipients_missing');
        $files = $this->ticketFiles((int) $ticket->id);
        $snapshots = [json_decode($revision->before_snapshot, true, 512, JSON_THROW_ON_ERROR), json_decode($revision->after_snapshot, true, 512, JSON_THROW_ON_ERROR)];
        [$old, $new] = array_map(fn (array $snapshot): array => $this->ticketRecord((object) $snapshot, collect($snapshot['fare_lines'])->map(fn (array $line): object => (object) $line)), $snapshots);
        $changes = [];
        foreach ($new as $field => $value) {
            // The local flight time already shows a changed UTC instant.
            if ($field !== 'flight_at_utc' && $old[$field] !== $value) {
                $changes[$field] = ['before' => $old[$field], 'after' => $value];
            }
        }
        if ($snapshots[0]['supplier_id'] !== $snapshots[1]['supplier_id']) {
            $changes['supplier_id'] = ['before' => $snapshots[0]['supplier_id'], 'after' => $snapshots[1]['supplier_id']];
        }
        // Added or removed files: the frozen active names before and after; earlier notices keep their own file sets.
        if (array_column($snapshots[0]['files'] ?? [], 'id') !== array_column($snapshots[1]['files'] ?? [], 'id')) {
            $changes['attachments'] = ['before' => array_column($snapshots[0]['files'] ?? [], 'name'), 'after' => array_column($snapshots[1]['files'] ?? [], 'name')];
        }
        $payload = [
            'module' => 'air_ticket', 'public_id' => $ticket->public_id, 'event_type' => 'approved_change', 'record_version' => (int) $revision->to_version,
            'previous_version' => (int) $revision->from_version, 'revision_id' => (int) $revision->id,
            'department_id' => (int) $ticket->department_id, 'creator_user_id' => (int) $ticket->creator_user_id, 'created_at' => $now,
            'corrected_by_user_id' => (int) $actor->id, 'corrected_at' => $now, 'reason' => $revision->reason,
            // Both currencies are frozen so every before/after amount names its own currency.
            'currency_before' => $old['currency_code'], 'currency_after' => $new['currency_code'],
            'record' => $new + $this->supplierNames($ticket), 'changes' => $changes,
            'files' => $files->map(fn (object $file): array => ['id' => (int) $file->id, 'name' => $file->safe_name, 'sha256' => $file->sha256])->all(),
            'display' => $this->display($ticket, (int) $actor->id), 'locale' => $this->locale(),
        ];

        return $this->storeReservation($ticket, $payload, $recipients, $files);
    }

    /**
     * The ground transport creation notice (no head approval, no arrival confirmation), called by GroundCreation after the order
     * and its optional pending files were stored; same lock assumptions as airTicket. Without files it is due at once; with files
     * it waits with no due time until GroundFinancePreparation finds every frozen file genuinely available. Nothing is sent here.
     */
    public function groundTransport(int $orderId, object $actor, string $now): int
    {
        $database = DB::connection('mariadb');
        if ($database->transactionLevel() < 1) {
            throw new RuntimeException('A ground transport finance notice is written only inside the creating transaction.');
        }
        $order = $database->table('ground_transport_orders')->where('id', $orderId)->first();
        if ($order === null || (int) $order->version !== 1 || (int) $order->creator_user_id !== (int) $actor->id || $order->created_at !== $now
            || (int) $order->department_id !== (int) $actor->current_department_id
            || $database->table('finance_notifications')->where('ground_transport_order_id', $orderId)->sharedLock()->exists()) {
            throw new RuntimeException('A ground transport finance notice needs the order just created by the actor.');
        }
        $recipients = $this->recipients($order, 'request', $now, 'finance_recipients.ground_missing');
        $files = $database->table('reservation_attachments')->where('ground_transport_order_id', $orderId)->whereNull('removed_at')->orderBy('id')
            ->get(['id', 'safe_name', 'mime_type', 'size_bytes', 'sha256', 'scan_status']);
        if ($files->count() > 10) {
            throw new RuntimeException('A ground transport finance notice needs the order\'s 0-10 files.');
        }
        $payload = [
            'module' => 'ground_transport', 'public_id' => $order->public_id, 'event_type' => 'request', 'record_version' => 1,
            'department_id' => (int) $order->department_id, 'creator_user_id' => (int) $order->creator_user_id, 'created_at' => $now,
            'record' => [
                'passenger_name' => $order->passenger_name, 'customer_type' => $order->customer_type, 'customer_name' => $order->customer_name,
                'agent_rep_name' => $order->agent_rep_name, 'supplier_name_snapshot' => $order->supplier_name_snapshot, 'payment_status' => $order->payment_status,
                'cash_location' => $order->cash_location, 'cash_method' => $order->cash_method ?? null, 'cash_channel' => $order->cash_channel ?? null, 'origin_location' => $order->origin_location, 'destination_location' => $order->destination_location,
                'trip_at_utc' => $order->trip_at_utc,
                // The form's own business time zone, frozen as text so a later rule change never rewrites it.
                'trip_at_local' => (new DateTimeImmutable($order->trip_at_utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Damascus'))->format('Y-m-d H:i'),
                'reminder_offset_hours' => (int) $order->reminder_offset_hours, 'currency_code' => $order->currency,
                'sale_amount' => $order->total_sale_amount, 'cost_amount' => $order->total_cost_amount,
                'profit_amount' => $this->profit($order->total_sale_amount, $order->total_cost_amount), 'notes' => $order->notes,
            ] + $this->supplierNames($order),
            'files' => $files->map(fn (object $file): array => ['id' => (int) $file->id, 'name' => $file->safe_name, 'sha256' => $file->sha256])->all(),
            'display' => $this->display($order, (int) $order->creator_user_id), 'locale' => $this->locale(),
        ];

        return $this->storeReservation($order, $payload, $recipients, $files);
    }

    /** A ground notice belongs to the order's saved creation version; no ground correction notice exists yet. */
    public static function groundNoticeBacked(object $notification): bool
    {
        return $notification->event_type === 'request' && (int) $notification->record_version === 1
            && DB::connection('mariadb')->table('ground_transport_orders')->where('id', $notification->ground_transport_order_id)->exists();
    }

    /**
     * Whether a ticket notice belongs to a version the ticket really saved: the creation notice to version 1, a correction
     * notice to the exact persisted revision that produced its version. Used by retry, alerts and delivery reads.
     */
    public static function ticketNoticeBacked(object $notification): bool
    {
        $database = DB::connection('mariadb');

        return match ($notification->event_type) {
            'request' => (int) $notification->record_version === 1 && $database->table('air_tickets')->where('id', $notification->air_ticket_id)->exists(),
            'approved_change' => (int) $notification->record_version >= 2 && $database->table('reservation_revisions')
                ->where('air_ticket_id', $notification->air_ticket_id)->where('to_version', $notification->record_version)->exists(),
            default => false,
        };
    }

    /** The ticket's active 1-10 files, frozen while still pending_scan. */
    private function ticketFiles(int $ticketId): Collection
    {
        $files = DB::connection('mariadb')->table('reservation_attachments')->where('air_ticket_id', $ticketId)->whereNull('removed_at')->orderBy('id')
            ->get(['id', 'safe_name', 'mime_type', 'size_bytes', 'sha256', 'scan_status']);
        if ($files->isEmpty() || $files->count() > 10) {
            throw new RuntimeException('An air ticket finance notice needs the ticket\'s 1-10 files.');
        }

        return $files;
    }

    /** Current bilingual supplier names, frozen beside the saved Arabic snapshot. */
    private function supplierNames(object $ticket): array
    {
        $supplier = DB::connection('mariadb')->table('reservation_suppliers')->where('id', $ticket->supplier_id)->first(['name_ar', 'name_en']);

        return ['supplier_name_ar_snapshot' => $supplier?->name_ar ?? $ticket->supplier_name_snapshot, 'supplier_name_en_snapshot' => $supplier?->name_en];
    }

    /** The full saved ticket for a notice, from the ticket row or a revision snapshot of the same columns. */
    private function ticketRecord(object $ticket, Collection $lines): array
    {
        $refund = in_array($ticket->operation_type, ['full_refund', 'partial_refund'], true);

        return [
            'operation_type' => $ticket->operation_type, 'passenger_name' => $ticket->passenger_name, 'pnr' => $ticket->pnr,
            // Revisions stored before TKT-PDF-INTAKE have no booking reference in their snapshot.
            'booking_reference' => $ticket->booking_reference ?? null,
            'customer_type' => $ticket->customer_type, 'customer_name' => $ticket->customer_name, 'agent_rep_name' => $ticket->agent_rep_name,
            'supplier_name_snapshot' => $ticket->supplier_name_snapshot, 'payment_status' => $ticket->payment_status, 'cash_location' => $ticket->cash_location, 'cash_method' => $ticket->cash_method ?? null, 'cash_channel' => $ticket->cash_channel ?? null,
            'flight_at_utc' => $ticket->flight_at_utc,
            // The form's own business time zone (TicketInput::TIMEZONE), frozen as text so a later rule change never rewrites it.
            'flight_at_local' => (new DateTimeImmutable($ticket->flight_at_utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Damascus'))->format('Y-m-d H:i'),
            'currency_code' => $ticket->currency, 'adult_count' => (int) $ticket->adult_count, 'child_count' => (int) $ticket->child_count,
            'infant_count' => (int) $ticket->infant_count, 'fare_mode' => $ticket->fare_mode,
            'sale_amount' => $ticket->total_sale_amount, 'cost_amount' => $ticket->total_cost_amount,
            'refund_from_supplier' => $ticket->refund_from_supplier, 'refund_to_customer' => $ticket->refund_to_customer,
            // Ordinary: sale - cost. Refund: what the supplier returns minus what the customer receives.
            'result_amount' => $refund ? $this->profit($ticket->refund_from_supplier, $ticket->refund_to_customer) : $this->profit($ticket->total_sale_amount, $ticket->total_cost_amount),
            'fare_lines' => $ticket->fare_mode === 'per_category' ? $lines->map(fn (object $line): array => ['passenger_count_snapshot' => (int) $line->passenger_count_snapshot] + (array) $line)->all() : [],
            'notes' => $ticket->notes,
        ];
    }

    /**
     * Internal producers supply the module and creation time in their frozen payload. Ticket notices wait for files;
     * ground notices may legitimately have none and then become due at creation. No caller chooses a foreign-key column.
     */
    private function storeReservation(object $record, array $payload, array $recipients, Collection $files): int
    {
        $database = DB::connection('mariadb');
        $prefix = $payload['module'];
        $owner = match ($prefix) {
            'air_ticket' => 'air_ticket_id',
            'ground_transport' => 'ground_transport_order_id',
        };
        $now = $payload['created_at'];
        $due = $prefix === 'ground_transport' && $files->isEmpty() ? $now : null;
        [$version, $event] = [$payload['record_version'], $payload['event_type']];
        $previous = $version === 1 ? null : $database->table('finance_notifications')->where($owner, $record->id)->where('record_version', '<', $version)
            ->orderByDesc('record_version')->orderByDesc('id')->sharedLock()->value('id');
        if ($version > 1 && $previous === null) {
            throw new RuntimeException('An air ticket correction notice needs the earlier notice of the same ticket.');
        }
        $id = (int) $database->table('finance_notifications')->insertGetId([
            'visa_request_id' => null, 'air_ticket_id' => null, 'ground_transport_order_id' => null, $owner => $record->id,
            'record_version' => $version, 'department_id' => $record->department_id,
            'creator_user_id' => $record->creator_user_id, 'event_type' => $event, 'event_key' => $prefix.':'.$record->id.':v'.$version.':'.$event,
            'payload_snapshot' => $this->json($payload),
            // Without a due time the delivery worker selects nothing until preparation confirms every frozen file.
            'status' => 'queued', 'created_at' => $now, 'next_attempt_at' => $due, 'delivered_at' => null,
            'previous_notification_id' => $previous, 'superseded_by_id' => null,
        ]);
        foreach ($recipients as $email) {
            $database->table('finance_recipients')->insert([
                'finance_notification_id' => $id, 'email_snapshot' => $email, 'delivery_status' => 'queued', 'delivered_at' => null,
            ]);
        }
        foreach ($files as $file) {
            $database->table('finance_notification_attachments')->insert([
                'finance_notification_id' => $id, 'visa_attachment_id' => null, 'reservation_attachment_id' => $file->id,
                'filename_snapshot' => $file->safe_name, 'sha256_snapshot' => $file->sha256,
            ]);
        }

        return $id;
    }

    /**
     * Pre-save check for ticket creation: the department must already have effective request recipients, otherwise creation
     * is refused as a validation error before any number or file is used. The creating transaction checks again under its lock.
     */
    public function requireRecipients(int $departmentId, string $missing): void
    {
        $now = DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $this->recipients((object) ['department_id' => $departmentId], 'request', $now, $missing);
    }

    /** The department's effective addresses for $event now, read under a shared lock; none refuses the approval. */
    private function recipients(object $record, string $event, string $now, string $missing): array
    {
        $recipients = DB::connection('mariadb')->table('finance_routes')->where('department_id', $record->department_id)->where('event_type', $event)
            ->where('effective_from', '<=', $now)->where(fn ($period) => $period->whereNull('effective_until')->orWhere('effective_until', '>', $now))
            ->orderBy('email_address')->sharedLock()->pluck('email_address')->all();
        if ($recipients === []) {
            throw ValidationException::withMessages(['finance_recipients' => [__($missing)]]);
        }

        return $recipients;
    }

    /**
     * The queued intent with its recipient and file snapshots; event, version and time come from the frozen payload.
     * Returns the notification ID.
     */
    private function store(object $record, array $payload, array $recipients, array $files): int
    {
        $database = DB::connection('mariadb');
        [$event, $version, $now] = [$payload['event_type'], $payload['record_version'], $payload['approved_at']];
        // Freeze the honest warning independently of later environment/flag changes.
        $unscanned = array_values(array_map(fn (object $file): string => $file->safe_name, array_filter($files, fn (object $file): bool => $file->unscanned)));
        if ($unscanned !== []) {
            $payload['unscanned_files'] = $unscanned;
        }
        // Only an earlier version of the same request can be linked, so the link can neither reference itself nor form a cycle.
        // A request notice is refused when any notice exists, so it never links one.
        $previous = $database->table('finance_notifications')->where('visa_request_id', $record->id)->where('record_version', '<', $version)
            ->orderByDesc('record_version')->orderByDesc('id')->sharedLock()->value('id');
        $id = (int) $database->table('finance_notifications')->insertGetId([
            'visa_request_id' => $record->id, 'record_version' => $version, 'department_id' => $record->department_id,
            'creator_user_id' => $record->creator_user_id, 'event_type' => $event,
            'event_key' => 'visa_request:'.$record->id.':v'.$version.':'.$event,
            'payload_snapshot' => $this->json($payload),
            // Queued intent is due at once; the future sender needs no special case for a first attempt.
            'status' => 'queued', 'created_at' => $now, 'next_attempt_at' => $now, 'delivered_at' => null,
            'previous_notification_id' => $previous, 'superseded_by_id' => null,
        ]);
        foreach ($recipients as $email) {
            $database->table('finance_recipients')->insert([
                'finance_notification_id' => $id, 'email_snapshot' => $email, 'delivery_status' => 'queued', 'delivered_at' => null,
            ]);
        }
        foreach ($files as $file) {
            $database->table('finance_notification_attachments')->insert([
                'finance_notification_id' => $id, 'visa_attachment_id' => $file->id, 'filename_snapshot' => $file->safe_name, 'sha256_snapshot' => $file->sha256,
            ]);
        }

        return $id;
    }

    /**
     * D-163/D-254 through the shared VisaFileReadiness rule: the version's own approved files, each usable, in snapshot order.
     * A file usable only through the Staging exception is flagged unscanned for the frozen payload.
     */
    private function files(object $record, array $ids): array
    {
        $rows = $this->readiness->files((int) $record->id, $ids, true);
        if ($ids === [] || count($ids) > VisaFileReadiness::MAX_FILES || $rows->count() !== count($ids) || count($ids) !== count(array_unique($ids))
            || ! $rows->every(fn (object $file): bool => $file->attachment_context === 'approved' && $this->readiness->usable($file))) {
            throw ValidationException::withMessages(['attachments' => [__('visa_change.not_ready')]]);
        }

        return array_map(fn (int $id): object => (object) ['id' => $rows[$id]->id, 'safe_name' => $rows[$id]->safe_name, 'sha256' => $rows[$id]->sha256,
            'unscanned' => $rows[$id]->scan_status !== 'available'], $ids);
    }

    /**
     * The full approved record with travelers and derived profit, before/after of every changed value, and the event's own
     * context (D-157): who approved or corrected when, then for approved_change the source proposal and the creator's optional
     * note, for administrative_correction the correction reason, role, command and the previous/superseded notice.
     *
     * @param  array{0: object, 1: object}  $versions  the previous and the new version rows
     * @param  array{type: string, actor: object, at: string, frozen: array}  $event  the event, its actor and time, and its own keys
     */
    private function payload(object $record, array $versions, array $event): array
    {
        [$before, $after] = $versions;
        [$old, $new] = array_map(function (object $version): array {
            $snapshot = json_decode($version->approved_snapshot, true, 512, JSON_THROW_ON_ERROR);

            // S15-VISA-FIN: the refund result sits beside the original profit, from supplier minus to customer, only when both are recorded.
            $refund = isset($snapshot['refund_to_customer'], $snapshot['refund_from_supplier'])
                ? $this->profit($snapshot['refund_from_supplier'], $snapshot['refund_to_customer']) : null;

            return $snapshot + ['passports' => json_decode($version->traveler_passports_snapshot, true, 512, JSON_THROW_ON_ERROR),
                'profit_amount' => $this->profit($snapshot['sale_amount'], $snapshot['cost_amount']), 'refund_result_amount' => $refund];
        }, $versions);
        $changes = [];
        foreach ($new as $field => $value) {
            // The S14-B cash detail and the S15-VISA-FIN refund pair are absent from every older snapshot; absent there and NULL
            // here is no financial change.
            $unrecorded = $value === null && in_array($field, ['cash_method', 'cash_channel', 'refund_to_customer', 'refund_from_supplier', 'refund_result_amount'], true);
            if (array_key_exists($field, $old) ? $old[$field] !== $value : ! $unrecorded) {
                $changes[$field] = ['before' => $old[$field] ?? null, 'after' => $value];
            }
        }
        $fileIds = array_map(fn (object $version): array => json_decode($version->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR), $versions);
        if ($fileIds[0] !== $fileIds[1]) {
            $changes['attachments'] = ['before' => $this->attachmentNames((int) $record->id, $fileIds[0]),
                'after' => $this->attachmentNames((int) $record->id, $fileIds[1])];
        }

        return [
            'public_id' => $record->public_id, 'event_type' => $event['type'], 'record_version' => (int) $after->version_number,
            'previous_version' => (int) $before->version_number, 'department_id' => (int) $record->department_id,
            'creator_user_id' => (int) $record->creator_user_id, 'approved_by_user_id' => (int) $event['actor']->id, 'approved_at' => $event['at'],
            ...$event['frozen'],
            'record' => $new, 'changes' => $changes,
            'display' => $this->display($record, (int) $event['actor']->id), 'locale' => $this->locale(),
        ];
    }

    /** Historical names, not paths or storage keys, frozen in version order even for a file no longer in the current version. */
    private function attachmentNames(int $requestId, array $ids): array
    {
        $names = DB::connection('mariadb')->table('visa_attachments')->where('visa_request_id', $requestId)->whereIn('id', $ids)
            ->pluck('safe_name', 'id');
        if ($names->count() !== count($ids)) {
            throw new RuntimeException('A financial attachment comparison needs every version file of the same request.');
        }

        return array_map(fn (int $id): string => $names[$id], $ids);
    }

    /**
     * Names shown in the email, frozen now so a later rename never changes a sent notification. Plain reads: the department
     * row is already shared-locked by the caller and user rows take no new lock after the request lock.
     */
    private function display(object $record, int $approverId): array
    {
        $database = DB::connection('mariadb');
        $users = $database->table('users')->whereIn('id', [$record->creator_user_id, $approverId])->get(['id', 'display_name_ar', 'display_name_en'])->keyBy('id');
        $department = $database->table('departments')->where('id', $record->department_id)->first(['name_ar', 'name_en']);
        $user = fn (int $id): array => ['ar' => $users[$id]->display_name_ar, 'en' => $users[$id]->display_name_en];

        return [
            'creator' => $user((int) $record->creator_user_id), 'approver' => $user($approverId),
            'department' => ['ar' => $department->name_ar, 'en' => $department->name_en],
        ];
    }

    /** The company email language at production time; a misconfigured value refuses the approval instead of guessing. */
    private function locale(): string
    {
        $locale = config('finance.mail_locale');
        if (! in_array($locale, ['ar', 'en'], true)) {
            throw new RuntimeException('finance_mail_locale_invalid');
        }

        return $locale;
    }

    /** Sale minus cost in exact thousandths (DECIMAL(18,3) text); never through floating point. */
    private function profit(string $sale, string $cost): string
    {
        $thousandths = function (string $amount): int {
            if (preg_match('/\A(0|[1-9][0-9]{0,14})\.([0-9]{3})\z/', $amount, $parts) !== 1) {
                throw new RuntimeException('A stored amount is not DECIMAL(18,3) text.');
            }

            return (int) $parts[1] * 1000 + (int) $parts[2];
        };
        $profit = $thousandths($sale) - $thousandths($cost);
        $absolute = abs($profit);

        return ($profit < 0 ? '-' : '').intdiv($absolute, 1000).'.'.str_pad((string) ($absolute % 1000), 3, '0', STR_PAD_LEFT);
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
