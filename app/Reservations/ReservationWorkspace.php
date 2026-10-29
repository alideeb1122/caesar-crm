<?php

namespace App\Reservations;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The RESERVATIONS home summary (S-08-A): aggregate counts only, read through TicketCreatorAccess's fresh locked role check.
 * The head counts the department's tickets and ground orders, an employee only their own, the same scope as TicketRequests
 * and GroundRequests. Counts only: amounts are never summed, since rows carry different currencies.
 */
final class ReservationWorkspace
{
    /** Finance notice statuses by group; a notice replaced by a correction is not counted, its successor is. */
    public const FINANCE_GROUPS = [
        'queued' => 'waiting', 'processing' => 'waiting', 'retry_wait' => 'waiting', 'partial' => 'waiting',
        'delivered' => 'sent', 'failed_attention' => 'failed', 'unknown' => 'failed',
    ];

    public function __construct(private readonly TicketCreatorAccess $access) {}

    /**
     * @return array{tickets: array{ordinary: int, refunds: int, upcoming: int}, ground: array{orders: int, upcoming: int}, finance: array{waiting: int, sent: int, failed: int}}
     */
    public function summary(Session $session): array
    {
        return $this->access->asCreator($session, function (object $user): array {
            $database = DB::connection('mariadb');
            $head = $database->table('roles')->where('id', $user->current_role_id)->value('key') === 'department_head';
            $scope = fn (string $alias) => fn (Builder $query) => $query->where($alias.'.department_id', $user->current_department_id)
                ->when(! $head, fn (Builder $own) => $own->where($alias.'.creator_user_id', $user->id));
            $in = fn (array $values): string => implode(', ', array_map(fn (string $value): string => "'".$value."'", $values));
            $tickets = $database->table('air_tickets as t')->tap($scope('t'))->selectRaw(
                'COALESCE(SUM(t.operation_type IN ('.$in(TicketInput::ORDINARY_OPERATIONS).')), 0) AS ordinary, '
                .'COALESCE(SUM(t.operation_type IN ('.$in(TicketInput::REFUND_OPERATIONS).')), 0) AS refunds, '
                // A refund record is no flight to take, so only ordinary tickets count as upcoming flights.
                .'COALESCE(SUM(t.operation_type IN ('.$in(TicketInput::ORDINARY_OPERATIONS).') AND t.flight_at_utc >= UTC_TIMESTAMP()), 0) AS upcoming')->first();
            $ground = $database->table('ground_transport_orders as g')->tap($scope('g'))
                ->selectRaw('COUNT(*) AS orders, COALESCE(SUM(g.trip_at_utc >= UTC_TIMESTAMP()), 0) AS upcoming')->first();
            $finance = ['waiting' => 0, 'sent' => 0, 'failed' => 0];
            $rows = $database->table('finance_notifications as n')
                ->leftJoin('air_tickets as t', 't.id', '=', 'n.air_ticket_id')->leftJoin('ground_transport_orders as g', 'g.id', '=', 'n.ground_transport_order_id')
                ->where(fn (Builder $owned) => $owned->where(fn (Builder $ticket) => $ticket->whereNotNull('n.air_ticket_id')->tap($scope('t')))
                    ->orWhere(fn (Builder $order) => $order->whereNotNull('n.ground_transport_order_id')->tap($scope('g'))))
                ->whereIn('n.status', array_keys(self::FINANCE_GROUPS))->groupBy('n.status')->selectRaw('n.status, COUNT(*) AS total')->get();
            foreach ($rows as $row) {
                $finance[self::FINANCE_GROUPS[$row->status]] += (int) $row->total;
            }

            return [
                'tickets' => ['ordinary' => (int) $tickets->ordinary, 'refunds' => (int) $tickets->refunds, 'upcoming' => (int) $tickets->upcoming],
                'ground' => ['orders' => (int) $ground->orders, 'upcoming' => (int) $ground->upcoming],
                'finance' => $finance,
            ];
        });
    }
}
