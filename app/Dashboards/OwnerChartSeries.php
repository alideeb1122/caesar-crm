<?php

namespace App\Dashboards;

use App\Reservations\TicketInput;
use App\Visa\VisaRequestSearch;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Daily record counts behind the Owner's charts (OWN-VUEXY-LIVE P1), read inside ExecutiveSummary::forOwner's transaction on
 * its validated period and departments. Each record counts once on the Damascus civil day of its created_at, with the same
 * filters as the summary cohorts: visa requests in VisaRequestSearch::STATUSES, ordinary ticket operations only (refunds are
 * never mixed in), ground orders as read. No money or names leave this read.
 *
 * The comparison run ends where the current one starts, so each service is one grouped query over both. The local day is
 * created_at shifted by the zone offset in force at that instant, taken from PHP's IANA data per offset segment: no
 * CONVERT_TZ, which depends on server timezone tables. A period spans at most 2 × DashboardPeriod::MAX_DAYS days, so a
 * read groups at most that many rows per service and the offset CASE holds a handful of changes.
 * One additional grouped read returns exact ordinary-ticket results per currency and day for the financial sparkline.
 */
final class OwnerChartSeries
{
    /**
     * @param  array{current: array{from: string, to: string, from_utc: string, until_utc: string}, comparison: array{from: string, to: string, from_utc: string, until_utc: string}}  $period  ExecutiveSummary's period
     * @param  list<int>  $departments
     * @return array{basis: 'created_at', timezone: string, series: array, financial: array{module: 'tickets', basis: 'created_at', by_currency: array}}
     */
    public function read(array $period, array $departments): array
    {
        $database = DB::connection('mariadb');
        $start = $period['comparison']['from_utc'];
        $end = $period['current']['until_utc'];
        [$day, $bindings] = $this->localDay($start, $end);
        $counts = fn (Builder $rows): array => $rows->whereIn('department_id', $departments)->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->selectRaw($day.' AS local_day, COUNT(*) AS total', $bindings)->groupBy('local_day')->pluck('total', 'local_day')->all();
        $series = function (array $counts) use ($period): array {
            $current = $this->days($period['current'], $counts);
            $comparison = $this->days($period['comparison'], $counts);
            if (array_diff_key($counts, array_column([...$comparison, ...$current], 'count', 'date')) !== []) {
                throw new LogicException('A counted record fell outside the period days.');
            }

            return ['current' => $current, 'comparison' => $comparison];
        };

        return ['basis' => 'created_at', 'timezone' => DashboardPeriod::TIMEZONE, 'series' => [
            'visa' => $series($counts($database->table('visa_requests')->whereIn('status', VisaRequestSearch::STATUSES))),
            'tickets' => $series($counts($database->table('air_tickets')->whereIn('operation_type', TicketInput::ORDINARY_OPERATIONS))),
            'ground' => $series($counts($database->table('ground_transport_orders'))),
        ], 'financial' => ['module' => 'tickets', 'basis' => 'created_at', 'by_currency' => $this->ticketResults($period, $departments, [$day, $bindings])]];
    }

    /** Exact ordinary-ticket results; no refunds or mixed currencies enter the sparkline. */
    private function ticketResults(array $period, array $departments, array $daySql): array
    {
        [$day, $bindings] = $daySql;
        $rows = DB::connection('mariadb')->table('air_tickets')->whereIn('department_id', $departments)
            ->whereIn('operation_type', TicketInput::ORDINARY_OPERATIONS)
            ->where('created_at', '>=', $period['comparison']['from_utc'])->where('created_at', '<', $period['current']['until_utc'])
            ->selectRaw($day.' AS local_day, currency, SUM(total_sale_amount - total_cost_amount) AS net_result', $bindings)
            ->groupBy('local_day', 'currency')->orderBy('currency')->get();
        $currencies = [];
        foreach ($rows->groupBy('currency') as $currency => $daily) {
            $amounts = $daily->pluck('net_result', 'local_day')->all();
            $currencies[$currency] = ['current' => $this->resultDays($period['current'], $amounts),
                'comparison' => $this->resultDays($period['comparison'], $amounts)];
        }

        return $currencies;
    }

    private function resultDays(array $run, array $amounts): array
    {
        $points = [];
        for ($day = CarbonImmutable::createFromFormat('!Y-m-d', $run['from'], 'UTC'); $day->toDateString() <= $run['to']; $day = $day->addDay()) {
            $points[] = ['date' => $day->toDateString(), 'result' => (string) ($amounts[$day->toDateString()] ?? '0.000')];
        }

        return $points;
    }

    /** @return array{0: string, 1: list<string>} the SQL Damascus date of created_at in [$start, $end), and its bindings */
    private function localDay(string $start, string $end): array
    {
        $changes = (new DateTimeZone(DashboardPeriod::TIMEZONE))->getTransitions(
            CarbonImmutable::parse($start, 'UTC')->getTimestamp(), CarbonImmutable::parse($end, 'UTC')->getTimestamp());
        $offset = (int) $changes[0]['offset'];
        $cases = '';
        $bindings = [];
        foreach (array_slice($changes, 1) as $change) {
            $cases .= ' WHEN created_at < ? THEN '.$offset;
            $bindings[] = gmdate('Y-m-d H:i:s', $change['ts']);
            $offset = (int) $change['offset'];
        }
        $shift = $cases === '' ? (string) $offset : 'CASE'.$cases.' ELSE '.$offset.' END';

        return ['DATE(created_at + INTERVAL ('.$shift.') SECOND)', $bindings];
    }

    /** @return list<array{date: string, count: int}> every day of the inclusive run in order, zero when nothing was created */
    private function days(array $run, array $counts): array
    {
        $points = [];
        for ($day = CarbonImmutable::createFromFormat('!Y-m-d', $run['from'], 'UTC'); $day->toDateString() <= $run['to']; $day = $day->addDay()) {
            $points[] = ['date' => $day->toDateString(), 'count' => (int) ($counts[$day->toDateString()] ?? 0)];
        }

        return $points;
    }
}
