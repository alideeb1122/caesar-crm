<?php

namespace App\Finance;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Internal alerts for finance delivery that needs attention (D-185/D-187/D-188/D-189, D-263), derived only from durable state.
 * One shared event per notification opens, under the one stored finance kind, for the first of: a recipient's last automatic
 * attempt closed as a confirmed failure; any attempt, automatic or manual (lease recovery included), closed as unknown; or an
 * air ticket notice still waiting for its files whose frozen metadata is held, or whose eligible private copies failed verification.
 * Its inbox rows say which, honestly: an unknown result is never called a failure. They are written once, to the active
 * heads of the notification's original department and its active creator wherever they work now, deduplicated and never to
 * the Owner. The event resolves once, by the delivered attempt that completed the last recipient. Reads, manual queueing and
 * superseded notifications never open or resolve an event; no attempt, recipient, notice or file is written here, so an
 * alert never enables a resend or releases a file, and nothing is ever deleted or rewritten.
 * Every call is its own transaction, outside any other transaction and never during SMTP. Recording locks the candidate
 * users, then the department, then the notification, recipients, attempts, frozen files and the event: identity rows come
 * before the notification as in the staff commands, so the inbox foreign key checks never wait on identity while the
 * notification is held. Resolution locks notification, recipients, attempts, then the event, as the worker does, and no
 * identity row.
 */
final class FinanceAlerts
{
    private const KIND = 'finance_delivery_failed';

    /** Inbox title per reason; each has a matching _summary line. */
    private const TITLES = ['failed' => 'finance_alerts.delivery_failed', 'unknown' => 'finance_alerts.delivery_unknown',
        'held' => 'finance_alerts.attachment_held', 'unavailable' => 'finance_alerts.attachment_unavailable'];

    public function __construct(private readonly FinanceMessage $message) {}

    /**
     * Records missing failure and unknown events and resolves delivered ones, at most $limit of each, from durable delivery
     * state only: an outcome committed by a worker that stopped before this ran is picked up by the next run. Held files are
     * recorded by TicketFinancePreparation, which already visits waiting ticket notices in a fair order.
     */
    public function reconcile(int $limit): void
    {
        $database = $this->database();
        $budget = $this->budget();
        $attention = $database->table('finance_notifications as n')->whereIn('n.event_type', FinanceNotifications::SENDABLE)->where('n.status', '<>', 'superseded_by_correction')
            ->whereNotExists(fn (Builder $query) => $query->from('notification_events as e')->whereColumn('e.finance_notification_id', 'n.id'))
            ->whereExists(fn (Builder $query) => $query->from('finance_recipients as r')->join('finance_delivery_attempts as a', 'a.finance_recipient_id', '=', 'r.id')
                ->whereColumn('r.finance_notification_id', 'n.id')->where(fn (Builder $closed) => $closed
                ->where(fn (Builder $failed) => $failed->where('a.trigger_kind', 'automatic')->where('a.attempt_number', $budget)->where('a.result', 'failed'))
                ->orWhere(fn (Builder $unknown) => $unknown->where('a.result', 'unknown')->whereNotNull('a.finished_at'))))
            ->orderBy('n.id')->limit($limit)->pluck('n.id');
        foreach ($attention as $id) {
            $this->record((int) $id);
        }
        $delivered = $database->table('notification_events as e')->join('finance_notifications as n', 'n.id', '=', 'e.finance_notification_id')
            ->where('e.kind', self::KIND)->where('e.state', 'open')->where('n.status', 'delivered')->orderBy('e.id')->limit($limit)->pluck('n.id');
        foreach ($delivered as $id) {
            $attempt = $this->closing($database->table('finance_delivery_attempts as a')->join('finance_recipients as r', 'r.id', '=', 'a.finance_recipient_id')
                ->where('r.finance_notification_id', $id)->get(['a.id', 'a.result', 'a.finished_at']));
            if ($attempt !== null) {
                $this->resolve((int) $id, (int) $attempt->id);
            }
        }
    }

    /**
     * Opens the notification's event and its inbox rows once. The candidate users are locked first; if the eligible set
     * changed before the locks were held, the round starts again with the new set.
     *
     * @return string recorded, exists, or why nothing was recorded: not_found, superseded, unsupported, not_failed (no
     *                confirmed failure, unknown result or held file)
     */
    public function record(int $notificationId): string
    {
        $database = $this->database();
        $budget = $this->budget();
        $notification = $database->table('finance_notifications')->where('id', $notificationId)
            ->first(['id', 'department_id', 'creator_user_id', 'air_ticket_id', 'status', 'next_attempt_at']);
        if ($notification === null) {
            return 'not_found';
        }
        // Probe private copies outside locks. This records an observed verification problem, not permanent damage or a scan result.
        $unavailable = $notification->air_ticket_id !== null && $notification->status === 'queued' && $notification->next_attempt_at === null
            && ! $database->table('notification_events')->where('finance_notification_id', $notificationId)->exists()
            && $this->message->ticketFileState($notification) === 'usable' && ! $this->message->ticketFilesReady($notification);
        for ($round = 0; $round < 3; $round++) {
            $candidates = $this->candidates($notification);
            $result = $database->transaction(function () use ($database, $notification, $candidates, $budget, $unavailable): ?string {
                $database->table('users')->whereIn('id', $candidates)->orderBy('id')->sharedLock()->get(['id']);
                $database->table('departments')->where('id', $notification->department_id)->sharedLock()->first(['id']);
                $locked = $database->table('finance_notifications')->where('id', $notification->id)->lockForUpdate()
                    ->first(['id', 'visa_request_id', 'air_ticket_id', 'ground_transport_order_id', 'record_version', 'department_id', 'creator_user_id', 'event_type', 'status', 'next_attempt_at']);
                $attempts = $this->attempts($notification->id);
                // Only a ticket notice still waiting for its files, with no attempt yet, can be held by them.
                $waiting = $locked->air_ticket_id !== null && $locked->status === 'queued' && $locked->next_attempt_at === null && $attempts->isEmpty();
                $fileState = $waiting ? $this->message->ticketFileState($locked, true) : null;
                $held = $fileState === 'held';
                $copyUnavailable = $fileState === 'usable' && $unavailable;
                $event = $database->table('notification_events')->where('finance_notification_id', $notification->id)->lockForUpdate()->first();
                if ($event !== null) {
                    $this->matches($event, $locked);

                    return 'exists';
                }
                if ($locked->status === 'superseded_by_correction') {
                    return 'superseded';
                }
                if (! $this->supported($locked)) {
                    return 'unsupported';
                }
                // The earliest closing time of a recipient's last automatic attempt, when that budget was spent on a confirmed failure.
                $failed = $attempts->map(function (Collection $history) use ($budget): ?string {
                    $automatic = $history->where('trigger_kind', 'automatic');
                    $last = $automatic->last();

                    return $automatic->count() === $budget && $last->finished_at !== null && $last->result === 'failed' ? $last->finished_at : null;
                })->filter()->min();
                // D-263: the earliest closed unknown attempt of any kind. It stays unknown: nothing here makes it retryable.
                $unknown = $attempts->flatten(1)->filter(fn (object $attempt): bool => $attempt->result === 'unknown' && $attempt->finished_at !== null)->min('finished_at');
                if ($failed === null && $unknown === null && ! $held && ! $copyUnavailable) {
                    return 'not_failed';
                }
                if ($this->candidates($locked) !== $candidates) {
                    return null;
                }
                // Called a failure only while some recipient's latest attempt, after its spent budget, is still a confirmed failure;
                // an exhausted recipient whose later manual attempt is unknown is not.
                $confirmed = $attempts->contains(fn (Collection $history): bool => $history->where('trigger_kind', 'automatic')->count() === $budget
                    && $history->last()->result === 'failed');
                [$reason, $occurred] = match (true) {
                    $failed !== null && ($confirmed || $unknown === null) => ['failed', min(array_filter([$failed, $unknown]))],
                    $failed !== null || $unknown !== null => ['unknown', min(array_filter([$failed, $unknown]))],
                    $copyUnavailable => ['unavailable', $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now],
                    default => ['held', $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now],
                };
                $this->insert($locked, $candidates, $occurred, $reason);

                return 'recorded';
            }, 3);
            if ($result !== null) {
                return $result;
            }
        }
        throw new RuntimeException('finance_alert_recipients_unstable');
    }

    /**
     * Resolves the open event once, by $attemptId, only when every recipient was delivered and that attempt is the delivered
     * attempt of this notification that closed last, after the event opened.
     *
     * @return string resolved, or why not: not_found, no_event, already_resolved, superseded, not_delivered, attempt_mismatch
     */
    public function resolve(int $notificationId, int $attemptId): string
    {
        $database = $this->database();

        return $database->transaction(function () use ($database, $notificationId, $attemptId): string {
            $notification = $database->table('finance_notifications')->where('id', $notificationId)->lockForUpdate()->first(['id', 'air_ticket_id', 'ground_transport_order_id', 'department_id', 'status']);
            if ($notification === null) {
                return 'not_found';
            }
            $recipients = $database->table('finance_recipients')->where('finance_notification_id', $notificationId)->orderBy('id')->sharedLock()->get(['id', 'delivery_status']);
            $attempts = $this->attempts($notificationId);
            $event = $database->table('notification_events')->where('finance_notification_id', $notificationId)->lockForUpdate()->first();
            if ($event === null) {
                return 'no_event';
            }
            $this->matches($event, $notification);
            if ($event->state !== 'open') {
                return 'already_resolved';
            }
            if ($notification->status === 'superseded_by_correction') {
                return 'superseded';
            }
            if ($notification->status !== 'delivered' || $recipients->isEmpty() || $recipients->contains(fn (object $recipient): bool => $recipient->delivery_status !== 'delivered')) {
                return 'not_delivered';
            }
            $closing = $this->closing($attempts->flatten(1));
            if ($closing === null || (int) $closing->id !== $attemptId || $closing->finished_at < $event->occurred_at) {
                return 'attempt_mismatch';
            }
            if ($database->table('notification_events')->where('id', $event->id)->where('state', 'open')
                ->update(['state' => 'resolved', 'resolved_at' => $closing->finished_at, 'resolved_by_attempt_id' => $attemptId]) !== 1) {
                throw new RuntimeException('finance_alert_inconsistent');
            }

            return 'resolved';
        }, 3);
    }

    /** Recipients and their attempts in number order, locked after the notification as the worker does. */
    private function attempts(int $notificationId): Collection
    {
        $database = DB::connection('mariadb');
        $recipients = $database->table('finance_recipients')->where('finance_notification_id', $notificationId)->orderBy('id')->sharedLock()->pluck('id');

        return $database->table('finance_delivery_attempts')->whereIn('finance_recipient_id', $recipients)->orderBy('finance_recipient_id')
            ->orderBy('attempt_number')->sharedLock()->get()->groupBy('finance_recipient_id');
    }

    /** The delivered attempt that closed last; delivered recipients are never sent again, so it completed the notification. */
    private function closing(Collection $attempts): ?object
    {
        return $attempts->filter(fn (object $attempt): bool => $attempt->result === 'delivered' && $attempt->finished_at !== null)
            ->sortBy([['finished_at', 'desc'], ['id', 'desc']])->first();
    }

    /**
     * Active heads of the original department and the active creator wherever they work now, never the Owner (D-185/D-188).
     *
     * @return list<int>
     */
    private function candidates(object $notification): array
    {
        return DB::connection('mariadb')->table('users as u')->join('roles as r', 'r.id', '=', 'u.current_role_id')
            ->where('u.status', 'active')->where('r.key', '<>', 'owner')
            ->where(fn (Builder $query) => $query->where('u.id', $notification->creator_user_id)->orWhere(fn (Builder $head) => $head
                ->where('u.current_department_id', $notification->department_id)->where('r.key', 'department_head')->where('r.is_system', 1)))
            ->orderBy('u.id')->pluck('u.id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * The event and one inbox row per recipient. A head of the original department is pointed at the finance detail, the
     * creator otherwise at their request; the path is a hint that grants nothing. The title says the reason; the summary
     * carries only the public request reference, in the recipient's own language, never an address, path or error.
     */
    private function insert(object $notification, array $recipients, string $occurred, string $reason): void
    {
        $database = DB::connection('mariadb');
        [$table, $id, $creatorRoute] = match (true) {
            $notification->air_ticket_id !== null => ['air_tickets', $notification->air_ticket_id, 'staff.reservation-tickets.show'],
            $notification->ground_transport_order_id !== null => ['ground_transport_orders', $notification->ground_transport_order_id, 'staff.reservation-ground.show'],
            default => ['visa_requests', $notification->visa_request_id, 'staff.visa-requests.show'],
        };
        $publicId = $database->table($table)->where('id', $id)->value('public_id');
        $event = (int) $database->table('notification_events')->insertGetId([
            'event_key' => self::KIND.':'.$notification->id, 'kind' => self::KIND, 'source_module' => self::source($notification), 'department_id' => $notification->department_id,
            'finance_notification_id' => $notification->id, 'state' => 'open', 'occurred_at' => $occurred,
        ]);
        $users = $database->table('users as u')->join('roles as r', 'r.id', '=', 'u.current_role_id')->whereIn('u.id', $recipients)->orderBy('u.id')
            ->get(['u.id', 'u.current_department_id', 'u.preferred_locale', 'r.key', 'r.is_system']);
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        foreach ($users as $user) {
            $head = (int) $user->current_department_id === (int) $notification->department_id && $user->key === 'department_head' && (int) $user->is_system === 1;
            $database->table('user_notifications')->insert([
                'notification_event_id' => $event, 'recipient_user_id' => $user->id, 'title_key' => self::TITLES[$reason],
                'safe_summary' => mb_substr(__(self::TITLES[$reason].'_summary', ['request' => $publicId], $user->preferred_locale), 0, 255),
                'target_path' => $head ? route('staff.finance-delivery.show', ['id' => $notification->id], false) : route($creatorRoute, ['publicId' => $publicId], false),
                'priority' => 'critical', 'read_at' => null, 'created_at' => $now,
            ]);
        }
    }

    /** Only the request and approved_change producers and sender exist; each event is tied to a locked approved version. */
    private function supported(object $notification): bool
    {
        if ($notification->air_ticket_id !== null) {
            // D-091: a ticket notice is tied to the saved ticket version itself (creation or a persisted revision); there is no approval lock.
            return FinanceNotifications::ticketNoticeBacked($notification);
        }
        if ($notification->ground_transport_order_id !== null) {
            return FinanceNotifications::groundNoticeBacked($notification);
        }

        return in_array($notification->event_type, FinanceNotifications::SENDABLE, true) && (int) $notification->record_version >= 1
            && DB::connection('mariadb')->table('visa_request_versions')->where('visa_request_id', $notification->visa_request_id)
                ->where('version_number', $notification->record_version)->whereNotNull('locked_at')->exists();
    }

    /** The stored event must be this notification's own; the foreign key alone does not prove its kind or department. */
    private function matches(object $event, object $notification): void
    {
        if ($event->kind !== self::KIND || $event->source_module !== self::source($notification) || (int) $event->department_id !== (int) $notification->department_id) {
            throw new RuntimeException('finance_alert_inconsistent');
        }
    }

    /** Ticket and ground notices are reservations alerts; the kind stays the finance failure. */
    private static function source(object $notification): string
    {
        return $notification->air_ticket_id !== null || $notification->ground_transport_order_id !== null ? 'reservations' : 'visa';
    }

    private function database(): Connection
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0) {
            throw new RuntimeException('finance_alert_invalid_context');
        }

        return $database;
    }

    /** The worker validates the full delay policy; only its length, the automatic budget, matters here. */
    private function budget(): int
    {
        $delays = config('finance.delivery_delays');
        if (! is_array($delays) || $delays === []) {
            throw new RuntimeException('finance_delivery_policy_invalid');
        }

        return count($delays);
    }
}
