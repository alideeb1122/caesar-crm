<?php

namespace App\Reservations;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * S18-RES-REPORTS read-only reservations report: air tickets and ground transport side by side, never merged. The period is
 * the record's creation time in Damascus; a ticket goes to finance on the employee's submit, so there is no approval time to
 * recognize. Rows are the current values; a ticket corrected later carries its correction count and latest correction time,
 * the before/after stays in reservation_revisions. Totals are per currency and section, over every matching row, not the page.
 * The active RESERVATIONS head reads their department, the Owner the company; employees and other departments are refused
 * by TicketCreatorAccess. tickets() and ground() are the one query source for the page and the PDF/CSV exports. Nothing here writes.
 */
final class ReservationReport
{
    public const TIMEZONE = TicketInput::TIMEZONE;

    public const PER_PAGE = [10, 25, 50, 100];

    public const SEARCH_MAX = 100;

    private const EXPORT_CHUNK = 500;

    public function __construct(private readonly TicketCreatorAccess $access) {}

    /**
     * Validated filters. The simple filter is one Damascus month (default the current one); a complete from/to range replaces it.
     * An unusable value falls back to its default instead of failing or guessing; its name is listed in 'ignored' so the page
     * says which one was not applied, and 'invalid' is set. The range has no length cap: rows are paginated and totals are
     * SQL aggregates, so a long period hides nothing.
     */
    public static function filters(array $query, string $reader, ?DateTimeImmutable $now = null): array
    {
        $zone = new DateTimeZone(self::TIMEZONE);
        $now = ($now ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
        $filters = ['month' => $now->format('Y-m'), 'from' => '', 'to' => '', 'q' => '', 'currency' => '', 'operation' => '', 'department' => '',
            'per_page' => 25, 'tickets_page' => 1, 'ground_page' => 1, 'invalid' => false, 'ignored' => []];
        $text = fn (string $key): ?string => is_string($query[$key] ?? '') ? trim($query[$key] ?? '') : null;
        $ignore = function (string $key) use (&$filters): void {
            $filters['invalid'] = true;
            $filters['ignored'][] = $key;
        };

        $month = $text('month');
        if ($month !== '' && ($month === null || self::date($month.'-01') === null)) {
            $ignore('month');
        } elseif ($month !== '') {
            $filters['month'] = $month;
        }
        [$from, $to] = [$text('from'), $text('to')];
        if ($from !== '' || $to !== '') {
            $start = $from === null ? null : self::date($from);
            $end = $to === null ? null : self::date($to);
            if ($start === null || $end === null || $end < $start) {
                $ignore('range');
            } else {
                [$filters['from'], $filters['to']] = [$from, $to];
            }
        }
        $q = $text('q');
        if ($q !== null && preg_match('//u', $q) === 1 && mb_strlen($q) <= self::SEARCH_MAX && preg_match('/[\p{Cc}\p{Cf}]/u', $q) !== 1) {
            $filters['q'] = $q;
        } else {
            $ignore('q');
        }
        foreach (['currency' => TicketInput::CURRENCIES, 'operation' => TicketInput::OPERATION_TYPES] as $key => $allowed) {
            $value = $text($key);
            if ($value === '' || in_array($value, $allowed, true)) {
                $filters[$key] = (string) $value;
            } else {
                $ignore($key);
            }
        }
        $department = $text('department');
        if ($department !== '' && ($reader !== 'owner' || $department === null || preg_match('/^[1-9][0-9]{0,18}$/', $department) !== 1)) {
            $ignore('department');
        } elseif ($department !== '') {
            $filters['department'] = $department;
        }
        $perPage = $query['per_page'] ?? '25';
        if (is_string($perPage) && in_array((int) $perPage, self::PER_PAGE, true) && (string) (int) $perPage === $perPage) {
            $filters['per_page'] = (int) $perPage;
        } else {
            $ignore('per_page');
        }
        foreach (['tickets_page', 'ground_page'] as $key) {
            $page = $query[$key] ?? '1';
            $filters[$key] = is_string($page) && preg_match('/^[1-9][0-9]{0,8}$/', $page) === 1 ? (int) $page : 1;
        }

        return $filters;
    }

    /** The validated context that belongs in a URL (empty values omitted, the month always kept); pages are not context. */
    public static function context(array $filters): array
    {
        $range = $filters['from'] !== '' ? ['from' => $filters['from'], 'to' => $filters['to']] : ['month' => $filters['month']];

        return $range + array_filter(array_intersect_key($filters, array_flip(['q', 'currency', 'operation', 'department'])), fn (string $value): bool => $value !== '')
            + ['per_page' => $filters['per_page']];
    }

    /**
     * The period as Damascus dates and its UTC bounds [from, until).
     *
     * @return array{from: string, to: string, utc_from: string, utc_until: string}
     */
    public static function period(array $filters): array
    {
        $start = $filters['from'] !== '' ? self::date($filters['from']) : self::date($filters['month'].'-01');
        $end = $filters['from'] !== '' ? self::date($filters['to']) : $start->modify('last day of this month');
        $utc = new DateTimeZone('UTC');

        return ['from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d'),
            'utc_from' => $start->setTimezone($utc)->format('Y-m-d H:i:s'), 'utc_until' => $end->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    /** A stored UTC time as Damascus local time text. */
    public static function local(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d H:i');
    }

    public function forHead(Session $session, array $filters): array
    {
        return $this->access->asHead($session, fn (object $user): array => $this->read($filters, (int) $user->current_department_id) + ['departments' => collect()]);
    }

    public function forOwner(Session $session, array $filters): array
    {
        return $this->access->asOwner($session, fn (): array => $this->read($filters, $filters['department'] === '' ? null : (int) $filters['department'])
            + ['departments' => $this->departments()]);
    }

    /**
     * Phase B: the page's read without pagination, for a PDF/CSV download. $consume runs inside the same authorized read and
     * receives every matching row of each section as a lazy sequence in the page's order, the same totals, the period and the
     * reader's scope (a department row, or null for the Owner's whole company); the rows exist only while $consume runs.
     */
    public function exportForHead(Session $session, array $filters, callable $consume): mixed
    {
        return $this->access->asHead($session, function (object $user) use ($filters, $consume): mixed {
            $scope = DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(['id', 'name_ar', 'name_en']);

            return $consume($this->export($filters, (int) $user->current_department_id) + ['departments' => collect(), 'scope' => $scope]);
        });
    }

    public function exportForOwner(Session $session, array $filters, callable $consume): mixed
    {
        return $this->access->asOwner($session, function () use ($filters, $consume): mixed {
            $departments = $this->departments();
            $scope = $filters['department'] === '' ? null : ($departments->firstWhere('id', (int) $filters['department']) ?? (object) ['id' => (int) $filters['department'], 'name_ar' => null, 'name_en' => null]);

            return $consume($this->export($filters, $filters['department'] === '' ? null : (int) $filters['department']) + ['departments' => $departments, 'scope' => $scope]);
        });
    }

    /** @return array{tickets: LazyCollection, ground: LazyCollection, ticket_totals: array, ground_totals: array, period: array} */
    private function export(array $filters, ?int $departmentId): array
    {
        $period = self::period($filters);
        $tickets = $this->tickets($filters, $period, $departmentId);
        $ground = $this->ground($filters, $period, $departmentId);

        return [
            'tickets' => (clone $tickets)->orderByDesc('t.created_at')->orderByDesc('t.id')->lazy(self::EXPORT_CHUNK),
            'ground' => (clone $ground)->orderByDesc('g.created_at')->orderByDesc('g.id')->lazy(self::EXPORT_CHUNK),
            'ticket_totals' => $this->ticketTotals($tickets),
            'ground_totals' => $this->groundTotals($ground),
            'period' => $period,
        ];
    }

    /** @return array{tickets: LengthAwarePaginator, ground: LengthAwarePaginator, ticket_totals: array, ground_totals: array, period: array} */
    private function read(array $filters, ?int $departmentId): array
    {
        $period = self::period($filters);
        $tickets = $this->tickets($filters, $period, $departmentId);
        $ground = $this->ground($filters, $period, $departmentId);

        return [
            'tickets' => (clone $tickets)->orderByDesc('t.created_at')->orderByDesc('t.id')->paginate($filters['per_page'], ['*'], 'tickets_page', $filters['tickets_page']),
            'ground' => (clone $ground)->orderByDesc('g.created_at')->orderByDesc('g.id')->paginate($filters['per_page'], ['*'], 'ground_page', $filters['ground_page']),
            'ticket_totals' => $this->ticketTotals($tickets),
            'ground_totals' => $this->groundTotals($ground),
            'period' => $period,
        ];
    }

    /** Matching air tickets with their current values, creator, department and correction marker; unordered. */
    private function tickets(array $filters, array $period, ?int $departmentId): Builder
    {
        $database = DB::connection('mariadb');
        $corrections = $database->table('reservation_revisions')->groupBy('air_ticket_id')
            ->select(['air_ticket_id', DB::raw('COUNT(*) AS corrections'), DB::raw('MAX(created_at) AS corrected_at')]);
        $refund = "t.operation_type IN ('".implode("', '", TicketInput::REFUND_OPERATIONS)."')";

        return $database->table('air_tickets as t')
            ->join('departments as d', 'd.id', '=', 't.department_id')
            ->leftJoin('users as u', 'u.id', '=', 't.creator_user_id')
            ->leftJoinSub($corrections, 'r', 'r.air_ticket_id', '=', 't.id')
            ->where('t.created_at', '>=', $period['utc_from'])->where('t.created_at', '<', $period['utc_until'])
            ->when($departmentId !== null, fn (Builder $query) => $query->where('t.department_id', $departmentId))
            ->when($filters['currency'] !== '', fn (Builder $query) => $query->where('t.currency', $filters['currency']))
            ->when($filters['operation'] !== '', fn (Builder $query) => $query->where('t.operation_type', $filters['operation']))
            ->when($filters['q'] !== '', fn (Builder $query) => $this->search($query, $filters['q'], ['t.public_id', 't.pnr', 't.customer_name', 't.agent_rep_name', 't.passenger_name', 't.supplier_name_snapshot']))
            ->select(['t.id', 't.public_id', 't.operation_type', 't.customer_type', 't.customer_name', 't.agent_rep_name', 't.passenger_name', 't.pnr',
                't.supplier_name_snapshot', 't.flight_at_utc', 't.currency', 't.total_sale_amount', 't.total_cost_amount', 't.refund_to_customer', 't.refund_from_supplier',
                't.created_at', 'd.name_ar as department_ar', 'd.name_en as department_en', 'u.display_name_ar as creator_ar', 'u.display_name_en as creator_en',
                // Ordinary: sale - cost. Refund: what the supplier returns minus what the customer receives (FinanceNotifications).
                DB::raw("CASE WHEN {$refund} THEN t.refund_from_supplier - t.refund_to_customer ELSE t.total_sale_amount - t.total_cost_amount END AS result_amount"),
                DB::raw('COALESCE(r.corrections, 0) AS corrections'), 'r.corrected_at']);
    }

    /** Matching ground transport orders with their current values; ground orders have no correction command. */
    private function ground(array $filters, array $period, ?int $departmentId): Builder
    {
        return DB::connection('mariadb')->table('ground_transport_orders as g')
            ->join('departments as d', 'd.id', '=', 'g.department_id')
            ->leftJoin('users as u', 'u.id', '=', 'g.creator_user_id')
            ->where('g.created_at', '>=', $period['utc_from'])->where('g.created_at', '<', $period['utc_until'])
            ->when($departmentId !== null, fn (Builder $query) => $query->where('g.department_id', $departmentId))
            ->when($filters['currency'] !== '', fn (Builder $query) => $query->where('g.currency', $filters['currency']))
            ->when($filters['q'] !== '', fn (Builder $query) => $this->search($query, $filters['q'], ['g.public_id', 'g.customer_name', 'g.agent_rep_name', 'g.passenger_name',
                'g.supplier_name_snapshot', 'g.origin_location', 'g.destination_location']))
            ->select(['g.id', 'g.public_id', 'g.customer_type', 'g.customer_name', 'g.agent_rep_name', 'g.passenger_name', 'g.supplier_name_snapshot',
                'g.origin_location', 'g.destination_location', 'g.trip_at_utc', 'g.currency', 'g.total_sale_amount', 'g.total_cost_amount', 'g.created_at',
                'd.name_ar as department_ar', 'd.name_en as department_en', 'u.display_name_ar as creator_ar', 'u.display_name_en as creator_en',
                DB::raw('g.total_sale_amount - g.total_cost_amount AS result_amount')]);
    }

    /**
     * Per-currency ticket totals over every matching row; ordinary operations and refunds are summed apart (D-092).
     *
     * @return array<string, array<string, string|int>>
     */
    private function ticketTotals(Builder $tickets): array
    {
        $refund = "operation_type IN ('".implode("', '", TicketInput::REFUND_OPERATIONS)."')";
        $rows = DB::connection('mariadb')->query()->fromSub((clone $tickets)->reorder()->select(['t.currency', 't.operation_type', 't.total_sale_amount', 't.total_cost_amount',
            't.refund_to_customer', 't.refund_from_supplier', DB::raw('COALESCE(r.corrections, 0) AS corrections')]), 'x')
            ->groupBy('currency')->orderBy('currency')
            ->get(['currency', DB::raw('COUNT(*) AS records'), DB::raw("SUM(NOT ({$refund})) AS ordinary"), DB::raw("SUM({$refund}) AS refunds"),
                DB::raw("COALESCE(SUM(CASE WHEN NOT ({$refund}) THEN total_sale_amount END), 0) AS sale"),
                DB::raw("COALESCE(SUM(CASE WHEN NOT ({$refund}) THEN total_cost_amount END), 0) AS cost"),
                DB::raw("COALESCE(SUM(CASE WHEN NOT ({$refund}) THEN total_sale_amount - total_cost_amount END), 0) AS profit"),
                DB::raw("COALESCE(SUM(CASE WHEN {$refund} THEN refund_to_customer END), 0) AS refund_to"),
                DB::raw("COALESCE(SUM(CASE WHEN {$refund} THEN refund_from_supplier END), 0) AS refund_from"),
                DB::raw("COALESCE(SUM(CASE WHEN {$refund} THEN refund_from_supplier - refund_to_customer END), 0) AS refund_result"),
                DB::raw('SUM(corrections > 0) AS corrected')]);

        return $this->keyed($rows, ['records', 'ordinary', 'refunds', 'corrected']);
    }

    /** @return array<string, array<string, string|int>> */
    private function groundTotals(Builder $ground): array
    {
        $rows = DB::connection('mariadb')->query()->fromSub((clone $ground)->reorder()->select(['g.currency', 'g.total_sale_amount', 'g.total_cost_amount']), 'x')
            ->groupBy('currency')->orderBy('currency')
            ->get(['currency', DB::raw('COUNT(*) AS records'), DB::raw('SUM(total_sale_amount) AS sale'), DB::raw('SUM(total_cost_amount) AS cost'),
                DB::raw('SUM(total_sale_amount - total_cost_amount) AS result')]);

        return $this->keyed($rows, ['records']);
    }

    /** Totals keyed by currency; counts as integers, amounts as DECIMAL text with scale 3. */
    private function keyed(Collection $rows, array $counts): array
    {
        $totals = [];
        foreach ($rows as $row) {
            $total = [];
            foreach ((array) $row as $field => $value) {
                if ($field !== 'currency') {
                    $total[$field] = in_array($field, $counts, true) ? (int) $value : self::scale((string) $value);
                }
            }
            $totals[$row->currency] = $total;
        }

        return $totals;
    }

    private function search(Builder $query, string $q, array $columns): Builder
    {
        $like = '%'.addcslashes($q, '\\%_').'%';

        return $query->where(function (Builder $where) use ($columns, $like): void {
            foreach ($columns as $column) {
                $where->orWhere($column, 'like', $like);
            }
        });
    }

    /** Departments that have any ticket or ground order, for the Owner's department filter. */
    private function departments(): Collection
    {
        return DB::connection('mariadb')->table('departments as d')
            ->where(fn (Builder $where) => $where->whereExists(fn (Builder $query) => $query->from('air_tickets as t')->whereColumn('t.department_id', 'd.id'))
                ->orWhereExists(fn (Builder $query) => $query->from('ground_transport_orders as g')->whereColumn('g.department_id', 'd.id')))
            ->orderBy('d.display_order')->orderBy('d.id')->get(['d.id', 'd.name_ar', 'd.name_en']);
    }

    /** DECIMAL text kept exact (no float), normalized to scale 3. */
    private static function scale(string $value): string
    {
        $negative = str_starts_with($value, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-'), 2), 2, '');

        return ($negative && trim($whole.$fraction, '0') !== '' ? '-' : '').($whole === '' ? '0' : $whole).'.'.str_pad(substr($fraction, 0, 3), 3, '0');
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone(self::TIMEZONE));

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
