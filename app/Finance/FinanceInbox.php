<?php

namespace App\Finance;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * FIN-WORKSPACE shared Finance inbox, read only. An entry is an existing finance handoff: a finance_notifications row of a visa
 * request (created only by the head's approval or correction) or of an air ticket (created on the ticket's own creation or
 * correction trigger). Ground transport is not part of phase one. Every Finance account reads the same entries; only the read
 * mark is personal. Nothing here sends, retries, changes a request or reveals recipient addresses, storage keys or files.
 */
final class FinanceInbox
{
    public const MODULES = ['visa', 'tickets'];

    public const PER_PAGE = 25;

    public const SEARCH_MAX = 100;

    /** Reader-facing delivery groups over the stored notification states. */
    public const STATES = [
        'pending' => ['queued', 'processing', 'retry_wait'],
        'delivered' => ['delivered'],
        'attention' => ['partial', 'failed_attention', 'unknown'],
        'superseded' => ['superseded_by_correction'],
    ];

    public function __construct(private readonly FinanceWorkspaceAccess $access, private readonly FinanceMessage $message) {}

    /** Validated filters; an unusable value falls back to its default and sets 'invalid'. */
    public static function filters(array $query): array
    {
        $filters = ['q' => '', 'state' => '', 'unread' => false, 'page' => 1, 'invalid' => false];
        $q = $query['q'] ?? '';
        if (is_string($q) && preg_match('/\A[^\p{C}]*\z/u', $q = trim($q)) === 1 && mb_strlen($q, 'UTF-8') <= self::SEARCH_MAX) {
            $filters['q'] = $q;
        } else {
            $filters['invalid'] = true;
        }
        $state = $query['state'] ?? '';
        if ($state === '' || (is_string($state) && isset(self::STATES[$state]))) {
            $filters['state'] = $state;
        } else {
            $filters['invalid'] = true;
        }
        $unread = $query['unread'] ?? '';
        if (in_array($unread, ['', '1'], true)) {
            $filters['unread'] = $unread === '1';
        } else {
            $filters['invalid'] = true;
        }
        $page = $query['page'] ?? '1';
        $filters['page'] = is_string($page) && preg_match('/\A[1-9][0-9]{0,8}\z/', $page) === 1 ? (int) $page : 1;

        return $filters;
    }

    /** The validated list context that belongs in a URL, defaults omitted. */
    public static function context(array $filters): array
    {
        return array_filter(['q' => $filters['q'], 'state' => $filters['state'], 'unread' => $filters['unread'] ? '1' : ''], fn (string $value): bool => $value !== '');
    }

    /** What one entry's delivery state means to a reader; a ticket notice still waiting for its files is said so. */
    public static function state(object $row): string
    {
        return $row->air_ticket_id !== null && $row->status === 'queued' && $row->next_attempt_at === null ? 'waiting_files' : $row->status;
    }

    public function list(Session $session, ?string $module, array $filters): LengthAwarePaginator
    {
        return $this->access->asMember($session, function (object $viewer) use ($module, $filters): LengthAwarePaginator {
            $query = $this->entries($viewer, $module);
            if ($filters['q'] !== '') {
                $like = '%'.addcslashes($filters['q'], '\\%_').'%';
                // Visa public IDs use ascii_bin. Arabic terms still search all Unicode columns.
                $ascii = preg_match('/[^\x00-\x7F]/', $filters['q']) === 0;
                $query->where(fn (Builder $search) => $search->where('vr.customer_name', 'like', $like)
                    ->orWhere('t.public_id', 'like', $like)->orWhere('t.customer_name', 'like', $like)
                    ->orWhere('t.pnr', 'like', $like)->orWhere('t.booking_reference', 'like', $like)
                    ->when($ascii, fn (Builder $match) => $match->orWhere('vr.public_id', 'like', $like)));
            }
            if ($filters['state'] !== '') {
                $query->whereIn('n.status', self::STATES[$filters['state']]);
            }
            if ($filters['unread']) {
                $query->whereNull('r.read_at');
            }

            return $query->orderByDesc('n.created_at')->orderByDesc('n.id')->paginate(self::PER_PAGE, ['*'], 'page', $filters['page']);
        });
    }

    /** Unread entries per module for the current Finance account. */
    public function unread(Session $session): array
    {
        return $this->access->asMember($session, fn (object $viewer): array => $this->unreadFor($viewer));
    }

    /**
     * One entry with its frozen details, shown through the finance mail's own wording in the reader's language, or null when
     * it is not a phase-one handoff. Opening it marks it read for this account only.
     */
    public function detail(Session $session, int $id, string $locale): ?array
    {
        return $this->access->asMember($session, function (object $viewer) use ($id, $locale): ?array {
            $entry = $this->entries($viewer, null)->where('n.id', $id)->addSelect(['n.payload_snapshot', 'n.previous_notification_id', 'n.superseded_by_id'])->first();
            if ($entry === null) {
                return null;
            }
            $database = DB::connection('mariadb');
            $database->table('finance_inbox_reads')->insertOrIgnore([
                'user_id' => $viewer->id, 'finance_notification_id' => $id, 'read_at' => $database->raw('UTC_TIMESTAMP(6)'),
            ]);
            $payload = json_decode($entry->payload_snapshot, true);
            unset($entry->payload_snapshot);
            try {
                $sections = is_array($payload) ? ($this->message->render(['locale' => $locale] + $payload, 1)['sections'] ?? null) : null;
            } catch (Throwable) {
                // An event the mail cannot render (none is produced today) still shows its reference and delivery state.
                $sections = null;
            }
            $counts = $database->table('finance_recipients')->where('finance_notification_id', $id)
                ->selectRaw("COUNT(*) AS total, SUM(delivery_status = 'delivered') AS delivered")->first();
            $related = $this->entries($viewer, null)->whereIn('n.id', array_filter([$entry->previous_notification_id, $entry->superseded_by_id]))
                ->get()->keyBy('id');

            return [
                'entry' => $entry, 'sections' => $sections,
                'recipients' => ['total' => (int) $counts->total, 'delivered' => (int) $counts->delivered],
                'previous' => $related->get($entry->previous_notification_id), 'supersededBy' => $related->get($entry->superseded_by_id),
                'unread' => $this->unreadFor($viewer),
            ];
        });
    }

    /** Marks every current entry of the module (or of both) read for this account only. */
    public function readAll(Session $session, ?string $module): void
    {
        $this->access->asMember($session, function (object $viewer) use ($module): void {
            $database = DB::connection('mariadb');
            $database->table('finance_inbox_reads')->insertOrIgnoreUsing(['user_id', 'finance_notification_id', 'read_at'],
                $this->entries($viewer, $module)->whereNull('r.read_at')->select([])
                    ->selectRaw('? AS user_id, n.id AS finance_notification_id, UTC_TIMESTAMP(6) AS read_at', [$viewer->id]));
        });
    }

    private function unreadFor(object $viewer): array
    {
        $rows = $this->entries($viewer, null)->whereNull('r.read_at')->select([])
            ->selectRaw('SUM(n.visa_request_id IS NOT NULL) AS visa, SUM(n.air_ticket_id IS NOT NULL) AS tickets')->first();

        return ['visa' => (int) $rows->visa, 'tickets' => (int) $rows->tickets];
    }

    /** Phase-one handoffs only: a visa request or an air ticket notice, never ground transport. */
    private function entries(object $viewer, ?string $module): Builder
    {
        $record = fn (string $path): mixed => DB::raw("JSON_VALUE(n.payload_snapshot, '$.record.$path') AS $path");

        return DB::connection('mariadb')->table('finance_notifications as n')
            ->leftJoin('visa_requests as vr', 'vr.id', '=', 'n.visa_request_id')
            ->leftJoin('air_tickets as t', 't.id', '=', 'n.air_ticket_id')
            ->leftJoin('finance_inbox_reads as r', fn ($join) => $join->on('r.finance_notification_id', '=', 'n.id')->where('r.user_id', '=', $viewer->id))
            ->whereNull('n.ground_transport_order_id')
            ->when($module === 'visa', fn (Builder $query) => $query->whereNotNull('n.visa_request_id'))
            ->when($module === 'tickets', fn (Builder $query) => $query->whereNotNull('n.air_ticket_id'))
            ->when($module === null, fn (Builder $query) => $query->where(fn (Builder $owner) => $owner->whereNotNull('n.visa_request_id')->orWhereNotNull('n.air_ticket_id')))
            ->select([
                'n.id', 'n.visa_request_id', 'n.air_ticket_id', 'n.record_version', 'n.event_type', 'n.status', 'n.created_at', 'n.next_attempt_at', 'n.delivered_at',
                DB::raw('COALESCE(vr.public_id, t.public_id) AS public_id'), 'r.read_at',
                $record('customer_name'), $record('currency_code'), $record('sale_amount'), $record('cost_amount'), $record('pnr'), $record('booking_reference'),
            ]);
    }
}
