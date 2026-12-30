<?php

namespace App\Reservations;

use Illuminate\Contracts\Session\Session;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Internal ground transport reads for the current creator (S-07-U1, D-091 scope): an employee sees only their own orders
 * of the current department, the reservations head every order of that department. $asOwner is set only by the Owner's
 * own routes and reads every department through the Owner session. Each read re-checks the session, role and department.
 * Rows are addressed by public ID only; storage keys, hashes, command links and recipients are never selected. The
 * derived result is MariaDB DECIMAL subtraction of the two stored amounts, so it is exact and never stored.
 */
final class GroundRequests
{
    public const PER_PAGE = 25;

    public const SEARCH_MAX = 100;

    private const LIST_COLUMNS = ['g.id', 'g.public_id', 'g.payment_status', 'g.customer_type', 'g.customer_name', 'g.agent_rep_name', 'g.passenger_name',
        'g.origin_location', 'g.destination_location', 'g.trip_at_utc', 'g.currency', 'g.total_sale_amount', 'g.total_cost_amount',
        'g.supplier_name_snapshot', 'g.created_at', 'g.creator_user_id'];

    private const DETAIL_COLUMNS = ['g.id', 'g.public_id', 'g.payment_status', 'g.cash_location', 'g.cash_method', 'g.cash_channel', 'g.customer_type', 'g.customer_name', 'g.agent_rep_name',
        'g.passenger_name', 'g.supplier_name_snapshot', 'g.origin_location', 'g.destination_location', 'g.trip_at_utc', 'g.reminder_offset_hours',
        'g.currency', 'g.total_sale_amount', 'g.total_cost_amount', 'g.notes', 'g.version', 'g.created_at'];

    public function __construct(private readonly TicketCreatorAccess $access) {}

    /**
     * Newest first with a stable id tie-break. Trip bounds are UTC instants already converted from whole Damascus days.
     *
     * @param  array{q: ?string, currency: ?string, payment: ?string, customer: ?string, trip_from_utc: ?string, trip_before_utc: ?string, page: int}  $filters
     */
    public function list(Session $session, array $filters, bool $asOwner = false): LengthAwarePaginator
    {
        return $this->reader($session, $asOwner, function (object $user) use ($filters, $asOwner): LengthAwarePaginator {
            $query = $this->scoped($user, $asOwner);
            foreach (['currency' => 'g.currency', 'payment' => 'g.payment_status', 'customer' => 'g.customer_type'] as $filter => $column) {
                if ($filters[$filter] !== null) {
                    $query->where($column, $filters[$filter]);
                }
            }
            if ($filters['trip_from_utc'] !== null) {
                $query->where('g.trip_at_utc', '>=', $filters['trip_from_utc']);
            }
            if ($filters['trip_before_utc'] !== null) {
                $query->where('g.trip_at_utc', '<', $filters['trip_before_utc']);
            }
            if ($filters['q'] !== null) {
                $like = '%'.addcslashes($filters['q'], '\\%_').'%';
                $query->where(fn ($where) => $where->where('g.public_id', 'like', $like)->orWhere('g.customer_name', 'like', $like)
                    ->orWhere('g.agent_rep_name', 'like', $like)->orWhere('g.passenger_name', 'like', $like)
                    ->orWhere('g.origin_location', 'like', $like)->orWhere('g.destination_location', 'like', $like));
            }

            return $query->leftJoin('users as u', 'u.id', '=', 'g.creator_user_id')
                ->orderByDesc('g.created_at')->orderByDesc('g.id')
                ->paginate(self::PER_PAGE, [...self::LIST_COLUMNS, DB::raw('g.total_sale_amount - g.total_cost_amount AS result_amount'),
                    'u.display_name_ar as creator_name_ar', 'u.display_name_en as creator_name_en'], 'page', $filters['page']);
        });
    }

    /** The order with its active file metadata and latest finance notice state, or null outside the reader's scope. */
    public function detail(Session $session, string $publicId, bool $asOwner = false): ?object
    {
        return $this->reader($session, $asOwner, function (object $user) use ($publicId, $asOwner): ?object {
            $order = $this->scoped($user, $asOwner)->where('g.public_id', $publicId)->leftJoin('users as u', 'u.id', '=', 'g.creator_user_id')
                ->first([...self::DETAIL_COLUMNS, DB::raw('g.total_sale_amount - g.total_cost_amount AS result_amount'),
                    'u.display_name_ar as creator_name_ar', 'u.display_name_en as creator_name_en']);
            if ($order === null) {
                return null;
            }
            $database = DB::connection('mariadb');
            $order->attachments = $database->table('reservation_attachments')->where('ground_transport_order_id', $order->id)->whereNull('removed_at')->orderBy('id')
                ->get(['original_name', 'size_bytes', 'scan_status', 'purged_at'])->all();
            // Only managers get the notice ID for the existing scoped tracking page; employees get safe delivery state only.
            $order->finance = $database->table('finance_notifications')->where('ground_transport_order_id', $order->id)
                ->orderByDesc('record_version')->orderByDesc('id')->first(['id', 'status', 'next_attempt_at']);
            if ($order->finance !== null && ! $asOwner && $database->table('roles')->where('id', $user->current_role_id)->value('key') !== 'department_head') {
                unset($order->finance->id);
            }
            unset($order->id);

            return $order;
        });
    }

    /** The role key the current creator holds; read with the same fresh authorization. */
    public function role(Session $session): string
    {
        return $this->access->asCreator($session, fn (object $user): string => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'));
    }

    private function reader(Session $session, bool $asOwner, callable $action): mixed
    {
        return $asOwner ? $this->access->asOwner($session, $action) : $this->access->asCreator($session, $action);
    }

    private function scoped(object $user, bool $asOwner)
    {
        $query = DB::connection('mariadb')->table('ground_transport_orders as g');
        if ($asOwner) {
            return $query;
        }
        $query->where('g.department_id', $user->current_department_id);
        $role = DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key');

        return $role === 'department_head' ? $query : $query->where('g.creator_user_id', $user->id);
    }
}
