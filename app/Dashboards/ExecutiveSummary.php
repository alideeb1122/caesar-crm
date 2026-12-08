<?php

namespace App\Dashboards;

use App\Attendance\AttendanceMissingRegistrations;
use App\Attendance\AttendanceTotals;
use App\Attendance\WorkDate;
use App\Finance\FinanceMessage;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use App\Reservations\TicketInput;
use App\Visa\VisaRequestSearch;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Live operational executive summaries for the Owner and the VISA/RESERVATIONS department heads (D-042, D-091..D-095,
 * D-101). Read-only aggregates of the current corrected rows (D-221 "current state"): this is not a closed daily or monthly
 * report, keeps no snapshot and may change when a record is corrected later.
 *
 * Every read authorizes freshly inside the locked session transaction. A head is scoped to the locked current department
 * of their own account, never to a query value; the Owner reads every department or one validated department code.
 * Period cohorts count records by creation time in Damascus civil days (DashboardPeriod); the visa queue and finance
 * delivery counts are the current state, independent of the period. Money is summed in SQL DECIMAL per currency and
 * returned as strings, never mixed across currencies or passed through PHP float (D-034). One row is one record: versions,
 * revisions, delivery attempts and recipients are never counted. Attendance counts recorded sessions by effective work date in their
 * historical department (AttendanceTotals); a day without a record is a missing registration only on whole-day proof,
 * otherwise it stays unknown and is never shown as absence.
 */
final class ExecutiveSummary
{
    /** Department codes whose head has an executive summary now, and the sections each reads. */
    public const HEAD_SECTIONS = ['VISA' => ['visa', 'finance'], 'RESERVATIONS' => ['tickets', 'ground', 'finance']];

    /** Current finance notice states that still need delivery or attention; delivered and superseded notices are done. */
    public const FINANCE_OPEN = ['queued', 'processing', 'retry_wait', 'partial', 'failed_attention', 'unknown'];

    /** Visa stages that wait for someone, in VisaRequestSearch's meaning; "approved" is history, not a queue. */
    public const VISA_QUEUE = ['new', 'awaiting_employee', 'awaiting_head', 'change_request'];

    private const DEPARTMENT = '/\A[A-Z][A-Z0-9_]{0,31}\z/D';

    /** Waiting ticket notices classified per read batch, so the snapshot read stays bounded however many are waiting. */
    private const HELD_BATCH = 100;

    public function __construct(
        private readonly OwnerSessions $owners,
        private readonly StaffSessions $staff,
        private readonly FinanceMessage $message,
        private readonly AttendanceTotals $attendance,
        private readonly AttendanceMissingRegistrations $missing,
        private readonly OwnerChartSeries $charts,
    ) {}

    /**
     * Query keys: period, from, to (DashboardPeriod) and optional department (an existing department code).
     *
     * @throws ValidationException for an invalid session or query
     */
    public function forOwner(Session $session, array $query): array
    {
        return $this->owners->transactionAsCurrent($session, function () use ($query): array {
            $department = null;
            if (array_key_exists('department', $query)) {
                $code = $query['department'];
                $department = is_string($code) && preg_match(self::DEPARTMENT, $code) === 1
                    ? DB::connection('mariadb')->table('departments')->where('code', $code)->sharedLock()->first(['id', 'code'])
                    : null;
                if ($department === null) {
                    throw ValidationException::withMessages(['department' => 'invalid']);
                }
                unset($query['department']);
            }
            $ids = $department === null
                ? DB::connection('mariadb')->table('departments')->orderBy('id')->sharedLock()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()
                : [(int) $department->id];

            $summary = $this->summary(['reader' => 'owner', 'department' => $department?->code, 'ids' => $ids,
                'sections' => ['visa', 'tickets', 'ground', 'finance']], $query);
            $summary['today'] = $this->today(CarbonImmutable::parse($summary['generated_at_utc'], 'UTC'), $ids);

            // Owner-only daily counts on the same validated period and departments; a head's summary never carries them.
            try {
                $chartSeries = $this->charts->read($summary['period'], $ids);
            } catch (QueryException|LogicException $error) {
                // A refused optional chart must not turn already-read financial and attendance figures into an outage.
                Log::warning('owner_chart_series_unavailable', ['exception' => $error::class]);
                $chartSeries = null;
            }

            return $summary + ['charts' => $chartSeries];
        });
    }

    /**
     * Query keys: period, from, to only; a department key is rejected like any other unknown key.
     *
     * @throws AuthorizationException for any account other than the head of an active VISA or RESERVATIONS department
     * @throws ValidationException for an invalid session or query
     */
    public function forHead(Session $session, array $query): array
    {
        return $this->staff->transactionAsCurrent($session, function (object $user) use ($query): array {
            $database = DB::connection('mariadb');
            $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['is_system', 'key']);
            $department = $database->table('departments')->where('id', $user->current_department_id)->sharedLock()->first(['id', 'code', 'status']);
            if ($role === null || $department === null || (int) $role->is_system !== 1 || $role->key !== 'department_head'
                || ! isset(self::HEAD_SECTIONS[$department->code]) || $department->status !== 'active') {
                throw new AuthorizationException('Executive summaries are for the Owner and active department heads only.');
            }

            return $this->summary(['reader' => 'head', 'department' => $department->code, 'ids' => [(int) $department->id],
                'sections' => self::HEAD_SECTIONS[$department->code]], $query);
        });
    }

    /** @param array{reader: string, department: ?string, ids: list<int>, sections: list<string>} $scope */
    private function summary(array $scope, array $query): array
    {
        $database = DB::connection('mariadb');
        $departments = $scope['ids'];
        $sections = $scope['sections'];
        $now = CarbonImmutable::parse($database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now, 'UTC');
        $period = DashboardPeriod::fromQuery($query, $now);
        $comparison = $period->comparison();
        $cohorts = fn (callable $read): array => ['current' => $read($period->utcBounds(), $departments), 'comparison' => $read($comparison->utcBounds(), $departments)];

        return [
            'reader' => $scope['reader'],
            'department' => $scope['department'],
            'semantics' => 'operational_current',
            'generated_at_utc' => $now->format('Y-m-d H:i:s.u'),
            'period' => ['key' => $period->key, 'timezone' => DashboardPeriod::TIMEZONE, 'basis' => 'created_at',
                'current' => $period->toArray(), 'comparison' => $comparison->toArray()],
            'visa' => in_array('visa', $sections, true) ? $cohorts($this->visa(...)) + ['queue' => $this->visaQueue($departments)] : null,
            'tickets' => in_array('tickets', $sections, true) ? $cohorts($this->tickets(...)) : null,
            'ground' => in_array('ground', $sections, true) ? $cohorts($this->ground(...)) : null,
            'finance' => in_array('finance', $sections, true) ? $this->finance($departments) : null,
            'attendance' => $this->attendance($period, $comparison, $departments, $now->format('Y-m-d H:i:s.u')),
        ];
    }

    /**
     * Work dates carry the period's date labels (06:00–06:00 Damascus); a head sees department aggregates only, never a person's
     * day total or deficit. not_recorded_days stays null: the whole number of empty required days is not known. no_registration
     * counts only the closed person days proven required in their historical department (AttendanceMissingRegistrations).
     */
    private function attendance(DashboardPeriod $period, DashboardPeriod $comparison, array $departments, string $now): array
    {
        $read = fn (DashboardPeriod $days): array => $this->attendance->forDepartments($departments, $days->from->toDateString(), $days->to->toDateString());
        $missing = fn (DashboardPeriod $days): array => $this->missing->forDepartments($departments, $days->from->toDateString(), $days->to->toDateString(), $now);

        return ['status' => 'connected', 'basis' => 'effective_work_date', 'current' => $read($period), 'comparison' => $read($comparison),
            'now' => $this->attendance->nowForDepartments($departments), 'not_recorded_days' => null,
            'no_registration' => ['scope' => 'proven_subset', 'basis' => 'closed_whole_day_proof', 'current' => $missing($period), 'comparison' => $missing($comparison)]];
    }

    /**
     * OWNER-INTERFACE-REFRESH: the Owner's department cards read today's entries whatever period the chart shows, on the
     * same departments: visa requests, ordinary tickets and ground orders created on the current Damascus civil day, with
     * the period cohorts' own filters, and the people with a recorded session on the current attendance work date
     * (06:00–06:00 Damascus, D-118). Sessions open now stay in attendance.now; they are never this day count.
     *
     * @return array{date: string, work_date: string, visa: int, tickets: int, ground: int, attendance_people: int}
     */
    private function today(CarbonImmutable $now, array $departments): array
    {
        $day = DashboardPeriod::fromQuery([], $now);
        $bounds = $day->utcBounds();
        $workDate = WorkDate::of($now);

        return ['date' => $day->to->toDateString(), 'work_date' => $workDate,
            'visa' => $this->visa($bounds, $departments)['requests'],
            'tickets' => $this->tickets($bounds, $departments)['ordinary']['tickets'],
            'ground' => $this->ground($bounds, $departments)['orders'],
            'attendance_people' => $this->attendance->peopleOnWorkDate($departments, $workDate)];
    }

    /**
     * Requests created in the period by their current status, with money per status and currency.
     *
     * @return array{requests: int, by_status: array<string, int>, money: array<string, array<string, array{count: int, sale: string, cost: string, result: string}>>}
     */
    private function visa(array $bounds, array $departments): array
    {
        $rows = DB::connection('mariadb')->table('visa_requests')->whereIn('department_id', $departments)
            ->whereIn('status', VisaRequestSearch::STATUSES)->where('created_at', '>=', $bounds[0])->where('created_at', '<', $bounds[1])
            ->groupBy('status', 'currency_code')->orderBy('status')->orderBy('currency_code')
            ->selectRaw('status, currency_code AS currency, COUNT(*) AS total, SUM(sale_amount) AS sale, SUM(cost_amount) AS cost, SUM(sale_amount - cost_amount) AS result')
            ->get();
        $summary = ['requests' => 0, 'by_status' => array_fill_keys(VisaRequestSearch::STATUSES, 0), 'money' => []];
        foreach ($rows as $row) {
            $summary['requests'] += (int) $row->total;
            $summary['by_status'][$row->status] += (int) $row->total;
            $summary['money'][$row->status][$row->currency] = $this->money($row);
        }

        return $summary;
    }

    /** @return array<string, int> requests currently waiting at each queue stage, whatever their creation date */
    private function visaQueue(array $departments): array
    {
        $database = DB::connection('mariadb');
        $counts = array_fill_keys(self::VISA_QUEUE, 0);
        // Review stages exist only while an active review guard row exists, so this reads the guards, not the request history.
        $guarded = $database->table('visa_active_review_guards as g')->join('visa_requests as r', 'r.id', '=', 'g.visa_request_id')
            ->leftJoin('visa_entry_correction_rounds as e', 'e.id', '=', 'g.entry_round_id')->whereIn('r.department_id', $departments)
            ->selectRaw('('.VisaRequestSearch::STAGE.') AS stage, COUNT(*) AS total')->groupBy('stage')->get();
        foreach ($guarded as $row) {
            if (in_array($row->stage, ['awaiting_employee', 'awaiting_head', 'change_request'], true)) {
                $counts[$row->stage] = (int) $row->total;
            }
        }
        $counts['new'] = $database->table('visa_requests as r')
            ->leftJoin('visa_active_review_guards as g', 'g.visa_request_id', '=', 'r.id')
            ->leftJoin('visa_entry_correction_rounds as e', 'e.id', '=', 'g.entry_round_id')
            ->whereIn('r.department_id', $departments)->where('r.status', 'submitted')
            ->whereRaw('('.VisaRequestSearch::STAGE.') = ?', ['new'])->count();

        return $counts;
    }

    /**
     * Tickets created in the period. Ordinary operations (issued, change, split) report sale, cost and result = sale - cost;
     * refunds (full, partial) report to_customer, from_supplier and result = from_supplier - to_customer (TicketInput).
     * The two families are never added together.
     */
    private function tickets(array $bounds, array $departments): array
    {
        $database = DB::connection('mariadb');
        $base = fn (array $operations): Builder => $database->table('air_tickets')->whereIn('department_id', $departments)
            ->whereIn('operation_type', $operations)->where('created_at', '>=', $bounds[0])->where('created_at', '<', $bounds[1]);
        $sums = 'currency, COUNT(*) AS total, SUM(total_sale_amount) AS sale, SUM(total_cost_amount) AS cost, SUM(total_sale_amount - total_cost_amount) AS result, '
            .'SUM(refund_to_customer) AS to_customer, SUM(refund_from_supplier) AS from_supplier, SUM(refund_from_supplier - refund_to_customer) AS refund_result';
        $byOperation = $base([...TicketInput::ORDINARY_OPERATIONS, ...TicketInput::REFUND_OPERATIONS])
            ->groupBy('operation_type', 'currency')->orderBy('operation_type')->orderBy('currency')->selectRaw('operation_type, '.$sums)->get();
        $ordinaryTotal = $base(TicketInput::ORDINARY_OPERATIONS)->groupBy('currency')->orderBy('currency')->selectRaw($sums)->get();

        $summary = ['ordinary' => ['tickets' => 0, 'money' => []], 'operations' => []];
        foreach ([...TicketInput::ORDINARY_OPERATIONS, ...TicketInput::REFUND_OPERATIONS] as $operation) {
            $summary['operations'][$operation] = ['tickets' => 0, 'money' => []];
        }
        foreach ($byOperation as $row) {
            $refund = in_array($row->operation_type, TicketInput::REFUND_OPERATIONS, true);
            $summary['operations'][$row->operation_type]['tickets'] += (int) $row->total;
            $summary['operations'][$row->operation_type]['money'][$row->currency] = $refund ? $this->refundMoney($row) : $this->money($row);
        }
        foreach ($ordinaryTotal as $row) {
            $summary['ordinary']['tickets'] += (int) $row->total;
            $summary['ordinary']['money'][$row->currency] = $this->money($row);
        }

        return $summary;
    }

    /** Ground transport orders created in the period, a category of their own. */
    private function ground(array $bounds, array $departments): array
    {
        $rows = DB::connection('mariadb')->table('ground_transport_orders')->whereIn('department_id', $departments)
            ->where('created_at', '>=', $bounds[0])->where('created_at', '<', $bounds[1])->groupBy('currency')->orderBy('currency')
            ->selectRaw('currency, COUNT(*) AS total, SUM(total_sale_amount) AS sale, SUM(total_cost_amount) AS cost, SUM(total_sale_amount - total_cost_amount) AS result')
            ->get();
        $summary = ['orders' => 0, 'money' => []];
        foreach ($rows as $row) {
            $summary['orders'] += (int) $row->total;
            $summary['money'][$row->currency] = $this->money($row);
        }

        return $summary;
    }

    /**
     * Open finance notices now, per source module and stored status, on the department recorded on each notice (D-188).
     * One notice is one count however many recipients or attempts it has; superseded and delivered notices are not open.
     * attention = failed_attention + unknown (an unconfirmed send is never reported as sent).
     */
    private function finance(array $departments): array
    {
        $rows = DB::connection('mariadb')->table('finance_notifications')->whereIn('department_id', $departments)
            ->whereIn('status', self::FINANCE_OPEN)
            ->selectRaw("CASE WHEN visa_request_id IS NOT NULL THEN 'visa' WHEN air_ticket_id IS NOT NULL THEN 'tickets' ELSE 'ground' END AS module, status, COUNT(*) AS total")
            ->groupBy('module', 'status')->get();
        // A file hold is derived, not a stored delivery status: those notices stay counted once, as queued, and attention
        // stays the stored failed_attention + unknown only.
        $summary = ['semantics' => 'current_state', 'attention_basis' => 'stored_delivery_status_only', 'held' => $this->held($departments)];
        foreach (['visa', 'tickets', 'ground'] as $module) {
            $summary[$module] = array_fill_keys(self::FINANCE_OPEN, 0) + ['attention' => 0];
        }
        foreach ($rows as $row) {
            $summary[$row->module][$row->status] = (int) $row->total;
            if (in_array($row->status, ['failed_attention', 'unknown'], true)) {
                $summary[$row->module]['attention'] += (int) $row->total;
            }
        }

        return $summary;
    }

    /**
     * Air ticket notices still waiting for their files (queued, no due time, no attempt: FinanceAlerts' own condition) by
     * FinanceMessage::ticketRowsState over their frozen file metadata. held can never be sent as frozen; waiting is a normal
     * pending scan; usable passes the metadata rule but the bytes are not proven here, so it is not "ready" or "sent".
     * Each batch reads at most MAX_FILES + 1 snapshot rows per notice, in the canonical order, with the full stored count.
     *
     * @return array{status: 'connected', basis: 'attachment_metadata_only', count: int, waiting: int, usable: int}
     */
    private function held(array $departments): array
    {
        $database = DB::connection('mariadb');
        $states = ['held' => 0, 'waiting' => 0, 'usable' => 0];
        $after = 0;
        do {
            $notices = $database->table('finance_notifications as n')->whereIn('n.department_id', $departments)->whereNotNull('n.air_ticket_id')
                ->where('n.status', 'queued')->whereNull('n.next_attempt_at')->where('n.id', '>', $after)
                ->whereNotExists(fn (Builder $attempts) => $attempts->selectRaw('1')->from('finance_recipients as r')
                    ->join('finance_delivery_attempts as t', 't.finance_recipient_id', '=', 'r.id')->whereColumn('r.finance_notification_id', 'n.id'))
                ->orderBy('n.id')->limit(self::HELD_BATCH)->get(['n.id', 'n.air_ticket_id']);
            if ($notices->isEmpty()) {
                break;
            }
            $snapshots = $database->table('finance_notification_attachments')->whereIn('finance_notification_id', $notices->pluck('id')->all())
                ->select(['id', 'finance_notification_id', 'reservation_attachment_id', 'filename_snapshot', 'sha256_snapshot'])
                ->selectRaw('ROW_NUMBER() OVER (PARTITION BY finance_notification_id ORDER BY id) AS position, COUNT(*) OVER (PARTITION BY finance_notification_id) AS frozen');
            $rows = $database->query()->fromSub($snapshots, 's')->join('reservation_attachments as a', 'a.id', '=', 's.reservation_attachment_id')
                ->join('finance_notifications as n', 'n.id', '=', 's.finance_notification_id')->where('s.position', '<=', FinanceMessage::MAX_FILES + 1)
                ->orderBy('s.finance_notification_id')->orderBy('s.id')
                ->get([...FinanceMessage::ticketRowColumns(), 's.finance_notification_id', 's.frozen'])->groupBy('finance_notification_id');
            foreach ($notices as $notice) {
                $own = $rows->get($notice->id, collect())->values();
                $states[$this->message->ticketRowsState($own, (int) ($own->first()->frozen ?? 0), $notice)]++;
            }
            $after = (int) $notices->last()->id;
        } while ($notices->count() === self::HELD_BATCH);

        return ['status' => 'connected', 'basis' => 'attachment_metadata_only', 'count' => $states['held'], 'waiting' => $states['waiting'], 'usable' => $states['usable']];
    }

    /** @return array{count: int, sale: string, cost: string, result: string} */
    private function money(object $row): array
    {
        return ['count' => (int) $row->total, 'sale' => (string) $row->sale, 'cost' => (string) $row->cost, 'result' => (string) $row->result];
    }

    /** @return array{count: int, to_customer: string, from_supplier: string, result: string} */
    private function refundMoney(object $row): array
    {
        return ['count' => (int) $row->total, 'to_customer' => (string) $row->to_customer, 'from_supplier' => (string) $row->from_supplier, 'result' => (string) $row->refund_result];
    }
}
