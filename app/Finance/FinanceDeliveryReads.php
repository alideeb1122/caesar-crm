<?php

namespace App\Finance;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Read-only finance delivery tracking (D-087, D-145, D-156). The active VISA head reads the notifications recorded for the
 * department snapshot on each notification; the Owner reads every department. Employees and HR never reach these reads.
 * Nothing here writes: payload snapshots, attachment keys and raw transport details are never returned; the file hint reads
 * attachment metadata through the sender's own rule and returns only its one-word state.
 */
final class FinanceDeliveryReads
{
    public const PER_PAGE = [10, 25, 50, 100];

    public const STATUSES = ['queued', 'processing', 'retry_wait', 'partial', 'delivered', 'failed_attention', 'unknown', 'superseded_by_correction'];

    public const EVENTS = FinanceRoutes::EVENTS;

    /** Request references are VIS- plus digits; a longer search cannot match anything. */
    public const SEARCH_MAX = 24;

    public const DETAIL_PER_PAGE = 25;

    /** Recipient states that only mean "will be tried again later". */
    private const WAITING = ['queued', 'retry_wait'];

    public function __construct(private readonly FinanceRouteAccess $access, private readonly FinanceMessage $message) {}

    /**
     * Validated list filters from a query string. An unknown value falls back to its default and sets 'invalid', so every
     * screen reports a bad link the same way instead of failing or silently guessing.
     */
    public static function filters(array $query): array
    {
        $filters = ['q' => '', 'status' => '', 'event' => '', 'per_page' => 25, 'invalid' => false];
        $q = $query['q'] ?? '';
        $q = is_string($q) ? trim($q) : null;
        if ($q !== null && strlen($q) <= self::SEARCH_MAX && preg_match('/^[\x20-\x7E]*$/', $q) === 1) {
            $filters['q'] = strtoupper($q);
        } else {
            $filters['invalid'] = true;
        }
        foreach (['status' => self::STATUSES, 'event' => self::EVENTS] as $key => $allowed) {
            $value = $query[$key] ?? '';
            if ($value === '' || (is_string($value) && in_array($value, $allowed, true))) {
                $filters[$key] = $value;
            } else {
                $filters['invalid'] = true;
            }
        }
        $perPage = $query['per_page'] ?? '25';
        if (is_string($perPage) && in_array((int) $perPage, self::PER_PAGE, true) && (string) (int) $perPage === $perPage) {
            $filters['per_page'] = (int) $perPage;
        } else {
            $filters['invalid'] = true;
        }
        // The list page only travels with the other context; the paginator itself reads and bounds it.
        $page = $query['page'] ?? '1';
        $filters['page'] = is_string($page) && preg_match('/^[1-9][0-9]{0,8}$/', $page) === 1 ? (int) $page : 1;

        return $filters;
    }

    /** The validated list context that belongs in a URL (defaults omitted except the page size). */
    public static function context(array $filters): array
    {
        return array_filter(['q' => $filters['q'], 'status' => $filters['status'], 'event' => $filters['event']], fn (string $value): bool => $value !== '')
            + ['per_page' => $filters['per_page']] + ($filters['page'] > 1 ? ['page' => $filters['page']] : []);
    }

    /**
     * What one recipient row means to a reader. A recipient still waiting under a notification replaced by a correction
     * will never be sent automatically again, so its stale queued/retry state is not shown as pending.
     */
    public static function recipientState(string $notificationStatus, string $recipientStatus): string
    {
        return $notificationStatus === 'superseded_by_correction' && in_array($recipientStatus, self::WAITING, true) ? 'superseded' : $recipientStatus;
    }

    public function forHead(Session $session, array $filters): LengthAwarePaginator
    {
        return $this->access->asHead($session, false, fn (object $user, object $department): LengthAwarePaginator => $this->list($filters)
            ->where('n.department_id', $department->id)->paginate($filters['per_page']));
    }

    public function forOwner(Session $session, array $filters): LengthAwarePaginator
    {
        return $this->access->asOwner($session, fn (): LengthAwarePaginator => $this->list($filters)->paginate($filters['per_page']));
    }

    /** null when the notification does not exist or belongs to another department; both look the same to the reader. */
    public function headDetail(Session $session, int $id): ?array
    {
        return $this->access->asHead($session, false, fn (object $user, object $department): ?array => $this->detail($id, (int) $department->id));
    }

    public function ownerDetail(Session $session, int $id): ?array
    {
        return $this->access->asOwner($session, fn (): ?array => $this->detail($id, null));
    }

    private function list(array $filters): Builder
    {
        $query = $this->notifications()->addSelect([
            DB::raw('(SELECT COUNT(*) FROM finance_recipients r WHERE r.finance_notification_id = n.id) AS recipients_total'),
            DB::raw("(SELECT COUNT(*) FROM finance_recipients r WHERE r.finance_notification_id = n.id AND r.delivery_status = 'delivered') AS recipients_delivered"),
        ]);
        if ($filters['q'] !== '') {
            $like = '%'.addcslashes($filters['q'], '\\%_').'%';
            $query->where(fn (Builder $reference) => $reference->where('vr.public_id', 'like', $like)->orWhere('t.public_id', 'like', $like)->orWhere('g.public_id', 'like', $like));
        }
        foreach (['status' => 'n.status', 'event' => 'n.event_type'] as $key => $column) {
            if ($filters[$key] !== '') {
                $query->where($column, $filters[$key]);
            }
        }

        return $query->orderByDesc('n.created_at')->orderByDesc('n.id');
    }

    private function notifications(): Builder
    {
        return DB::connection('mariadb')->table('finance_notifications as n')
            // Exactly one typed owner per notification (D-145): the business reference is the visa request, air ticket or ground order.
            ->leftJoin('visa_requests as vr', 'vr.id', '=', 'n.visa_request_id')
            ->leftJoin('air_tickets as t', 't.id', '=', 'n.air_ticket_id')
            ->leftJoin('ground_transport_orders as g', 'g.id', '=', 'n.ground_transport_order_id')
            ->join('departments as d', 'd.id', '=', 'n.department_id')
            ->select([
                'n.id', 'n.visa_request_id', 'n.air_ticket_id', 'n.ground_transport_order_id', 'n.record_version', 'n.event_type', 'n.status', 'n.created_at', 'n.next_attempt_at', 'n.delivered_at',
                'n.previous_notification_id', 'n.superseded_by_id', DB::raw('COALESCE(vr.public_id, t.public_id, g.public_id) AS public_id'), 'd.name_ar as department_name_ar', 'd.name_en as department_name_en',
            ]);
    }

    /** Scoped parent lookup first; children are read only for a notification the reader may see. */
    private function detail(int $id, ?int $departmentId): ?array
    {
        $database = DB::connection('mariadb');
        $notification = $this->notifications()->where('n.id', $id)
            ->when($departmentId !== null, fn (Builder $query) => $query->where('n.department_id', $departmentId))->first();
        if ($notification === null) {
            return null;
        }
        $owner = match (true) {
            $notification->air_ticket_id !== null => 'air_ticket_id',
            $notification->ground_transport_order_id !== null => 'ground_transport_order_id',
            default => 'visa_request_id',
        };
        $related = $database->table('finance_notifications')->where($owner, $notification->{$owner})
            ->whereIn('id', array_filter([$notification->previous_notification_id, $notification->superseded_by_id]))
            ->get(['id', 'record_version', 'event_type'])->keyBy('id');
        $recipients = $database->table('finance_recipients')->where('finance_notification_id', $id)
            ->select(['id', 'email_snapshot', 'delivery_status', 'delivered_at'])
            ->selectSub(fn (Builder $query) => $query->from('finance_delivery_attempts')->whereColumn('finance_recipient_id', 'finance_recipients.id')->selectRaw('COUNT(*)'), 'attempts_total')
            ->orderBy('id')->paginate(self::DETAIL_PER_PAGE, ['*'], 'recipient_page');
        $attempts = $database->table('finance_delivery_attempts as a')
            ->join('finance_recipients as r', 'r.id', '=', 'a.finance_recipient_id')
            ->leftJoin('users as u', 'u.id', '=', 'a.actor_user_id')
            ->where('r.finance_notification_id', $id)
            ->select(['a.id', 'a.attempt_number', 'a.trigger_kind', 'a.scheduled_at', 'a.started_at', 'a.finished_at', 'a.result', 'a.safe_error_code',
                'r.email_snapshot', 'u.display_name_ar as actor_name_ar', 'u.display_name_en as actor_name_en'])
            ->orderByDesc('a.started_at')->orderByDesc('a.id')->paginate(self::DETAIL_PER_PAGE, ['*'], 'attempt_page');

        return [
            'notification' => $notification,
            'previous' => $related->get($notification->previous_notification_id),
            'supersededBy' => $related->get($notification->superseded_by_id),
            'recipients' => $recipients,
            'attempts' => $attempts,
            'retry' => $this->retry($notification),
            'attention' => $this->attention($notification),
        ];
    }

    /**
     * Read-only attention hints (D-263). files, only for an air ticket notice still waiting for its files: held (a frozen file
     * can never be sent), usable (the file records allow sending; the stored copies are verified before release, so a longer
     * wait means they could not be read) or waiting (normal scan wait), from FinanceMessage's metadata rule without reading
     * bytes. alert: the state of the shared internal alert, if one was recorded.
     */
    private function attention(object $notification): array
    {
        $waiting = $notification->air_ticket_id !== null && $notification->status === 'queued' && $notification->next_attempt_at === null;

        return [
            'files' => $waiting ? $this->message->ticketFileState($notification) : null,
            'alert' => DB::connection('mariadb')->table('notification_events')->where('finance_notification_id', $notification->id)->value('state'),
        ];
    }

    /**
     * Read-only hint for the manual resend card (D-186/D-187), from every recipient, attempt and durable request of this
     * notification rather than the current page. It only decides what to show: the command rechecks everything when posted.
     * A superseded notification never shows its unconsumed historical requests as pending.
     */
    private function retry(object $notification): array
    {
        $database = DB::connection('mariadb');
        $recipients = $database->table('finance_recipients')->where('finance_notification_id', $notification->id);
        $counts = (clone $recipients)->groupBy('delivery_status')->selectRaw('delivery_status, COUNT(*) AS total')->pluck('total', 'delivery_status')
            ->map(fn (mixed $total): int => (int) $total)->all();
        $requests = $database->table('finance_manual_retries')->whereIn('finance_recipient_id', (clone $recipients)->select('id'))
            ->whereNull('delivery_attempt_id')->whereNull('cancelled_at')->selectRaw('COUNT(*) AS total, MAX(requested_at) AS latest')->first();
        $open = $database->table('finance_delivery_attempts')->whereIn('finance_recipient_id', (clone $recipients)->select('id'))->whereNull('finished_at')
            ->groupBy('trigger_kind')->selectRaw('trigger_kind, COUNT(*) AS total')->pluck('total', 'trigger_kind')->all();
        $supported = match (true) {
            $notification->air_ticket_id !== null => FinanceNotifications::ticketNoticeBacked($notification),
            $notification->ground_transport_order_id !== null => FinanceNotifications::groundNoticeBacked($notification),
            default => in_array($notification->event_type, FinanceNotifications::SENDABLE, true) && (int) $notification->record_version >= 1
                && $database->table('visa_request_versions')->where('visa_request_id', $notification->visa_request_id)
                    ->where('version_number', $notification->record_version)->whereNotNull('locked_at')->exists(),
        };
        $count = fn (string ...$states): int => array_sum(array_map(fn (string $state): int => $counts[$state] ?? 0, $states));
        $phase = match (true) {
            $notification->status === 'superseded_by_correction' => 'superseded',
            (int) ($open['manual'] ?? 0) > 0 => 'processing',
            (int) $requests->total > 0 => 'waiting',
            $open !== [] || $count('queued', 'retry_wait', 'processing') > 0 => 'busy',
            $notification->status === 'delivered' => 'delivered',
            ! $supported => 'unsupported',
            ! in_array($notification->status, ['failed_attention', 'partial'], true) || $count('failed_attention') === 0 => 'none',
            default => 'eligible',
        };

        return [
            'phase' => $phase,
            'requested_at' => in_array($phase, ['waiting', 'processing'], true) ? $requests->latest : null,
            'counts' => [
                'total' => array_sum($counts), 'delivered' => $count('delivered'), 'failed' => $count('failed_attention'),
                'unknown' => $count('unknown'), 'waiting' => $count('queued', 'retry_wait'), 'processing' => $count('processing'),
            ],
        ];
    }
}
