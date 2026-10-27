<?php

namespace App\Finance;

use App\Identity\OwnerSessions;
use App\Identity\UserSessionRows;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Explicit manual resend of a finance notification's confirmed failures (D-145/D-146/D-152/D-156/D-186/D-187). The active
 * VISA head of the notification's original department may ask; the Owner only as an exception with a reason. Employees and
 * HR never can. An accepted command only queues durable per-recipient requests for the delivery worker: nothing is sent,
 * no attempt is opened and nothing here claims delivery.
 * Every command: fresh session/role check -> notification of the actor's scope locked -> command ledger (same key and payload
 * replays even after sending, a different payload is refused) -> delivery state checks -> requests -> ledger -> audit, all
 * in one transaction.
 */
final class FinanceManualRetry
{
    private const TYPE = 'finance_notification.manual_retry';

    public function __construct(
        private readonly FinanceRouteAccess $access,
        private readonly OwnerSessions $owners,
        private readonly FinanceDelivery $delivery,
        private readonly UserSessionRows $digests,
    ) {}

    /** Head of the notification's original department. Returns [id, replayed]. */
    public function head(Session $session, string $key, int $notificationId): array
    {
        return $this->access->asHead($session, true, function (object $user, object $department) use ($key, $notificationId): array {
            // Scope before anything private: another department's notification is simply not found.
            $notification = $this->found($this->notification($notificationId)->where('department_id', $department->id)->lockForUpdate()->first());

            return $this->command($user, $notification, $key, ['notification' => (int) $notification->id]);
        });
    }

    /**
     * Owner exception for any notification, whatever its creator's current department; the reason is kept in the audit.
     * Uses the Owner session directly: the Owner reads finance recipients but never manages them. Returns [id, replayed].
     */
    public function owner(Session $session, string $key, int $notificationId, mixed $reason): array
    {
        return $this->owners->transactionAsCurrent($session, function (object $owner) use ($key, $notificationId, $reason): array {
            $notification = $this->found($this->notification($notificationId)->lockForUpdate()->first());
            $reason = $this->reason($reason);

            return $this->command($owner, $notification, $key, ['notification' => (int) $notification->id, 'reason' => $reason]);
        });
    }

    private function notification(int $id): Builder
    {
        return DB::connection('mariadb')->table('finance_notifications')->where('id', $id)
            ->select(['id', 'visa_request_id', 'air_ticket_id', 'ground_transport_order_id', 'record_version', 'department_id', 'event_type', 'status']);
    }

    private function found(?object $notification): object
    {
        if ($notification === null) {
            throw new AuthorizationException(__('finance_retry.not_found'), 404);
        }

        return $notification;
    }

    /** Required, at most the audit column's 1000 characters, trimmed like the department activation reason. */
    private function reason(mixed $reason): string
    {
        $reason = Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:1000']], [], [
            'reason' => __('finance_retry.reason'),
        ])->validate()['reason'];
        $reason = preg_replace('/\A\s+|\s+\z/u', '', $reason);
        if (! is_string($reason) || $reason === '') {
            throw ValidationException::withMessages(['reason' => [__('finance_retry.reason_required')]]);
        }

        return $reason;
    }

    /** Shared command ledger with only a keyed digest of the canonical payload, as for finance recipient commands. */
    private function command(object $actor, object $notification, string $key, array $payload): array
    {
        if (preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('finance_retry.idempotency_key')]]);
        }
        $database = DB::connection('mariadb');
        $scope = 'finance_notification:'.$notification->id;
        $hash = $this->digests->digest('caesar:command:'.self::TYPE.':v1', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $attempt = $database->table('command_attempts')->where('actor_user_id', $actor->id)->where('command_type', self::TYPE)
            ->where('scope_key', $scope)->where('idempotency_key', $key)->lockForUpdate()->first();
        if ($attempt !== null) {
            if (! hash_equals($attempt->payload_hash, $hash)) {
                throw ValidationException::withMessages(['idempotency_key' => [__('finance_retry.idempotency_conflict')]]);
            }
            if ($attempt->state !== 'completed' || $attempt->result_kind !== 'finance_notification' || (int) $attempt->result_id !== (int) $notification->id) {
                throw new RuntimeException('Finance manual retry command result is inconsistent.');
            }

            return ['id' => (int) $notification->id, 'replayed' => true];
        }
        // Only the request and approved_change producers and sender exist; each event is tied to a locked approved version.
        // An air ticket notice (D-091) is tied to the saved ticket version itself (creation or a persisted revision), never to a visa version.
        // A ground notice (creation only so far) is tied to the saved order version 1.
        $locked = match (true) {
            $notification->air_ticket_id !== null => FinanceNotifications::ticketNoticeBacked($notification),
            $notification->ground_transport_order_id !== null => FinanceNotifications::groundNoticeBacked($notification),
            default => in_array($notification->event_type, FinanceNotifications::SENDABLE, true) && (int) $notification->record_version >= 1
                && $database->table('visa_request_versions')->where('visa_request_id', $notification->visa_request_id)
                    ->where('version_number', $notification->record_version)->whereNotNull('locked_at')->exists(),
        };
        $queued = $locked ? $this->delivery->queueManual($notification, (int) $actor->id) : 'unsupported';
        if (is_string($queued)) {
            throw ValidationException::withMessages(['notification' => [__('finance_retry.'.$queued)]]);
        }
        $now = $queued['now'];
        $database->table('command_attempts')->insert([
            'actor_user_id' => $actor->id, 'command_type' => self::TYPE, 'scope_key' => $scope, 'idempotency_key' => $key, 'payload_hash' => $hash,
            'state' => 'completed', 'result_kind' => 'finance_notification', 'result_id' => $notification->id, 'created_at' => $now, 'completed_at' => $now,
        ]);
        // Identifiers and states only: no address, payload or transport detail.
        $database->table('audit_events')->insert([
            'event_type' => 'finance_notification.manual_retry_requested', 'actor_user_id' => $actor->id, 'actor_role_id' => $actor->current_role_id,
            'actor_department_id' => $actor->current_department_id, 'subject_type' => 'finance_notification', 'subject_id' => $notification->id,
            'department_id' => $notification->department_id, 'reason' => $payload['reason'] ?? null,
            'before_json' => json_encode(['status' => $notification->status], JSON_THROW_ON_ERROR),
            'after_json' => json_encode(['recipient_ids' => $queued['recipients'], 'manual_retry_ids' => $queued['retries']], JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => $now,
        ]);

        return ['id' => (int) $notification->id, 'replayed' => false];
    }
}
