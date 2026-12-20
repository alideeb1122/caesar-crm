<?php

namespace App\ArgoWorkspace;

/**
 * ARGO-SPACE-2: the original sales workspace (dashboard) figures from rows the reader may already see. Pure, so the
 * counts are tested without a database.
 *
 * - Six cards in the original order: Completed, Completed Active, clients, joined in the period, issuing clients and
 *   tickets. The last two come from the recorded monthly performance and are null (shown "—") when the month has none.
 * - The joined window (registration from/to) changes only the joined card and never the month's performance.
 * - Growth: the six months ending with the selected month, tickets or revenue; a month without records is null, not zero,
 *   and draws no bar. Revenue exists only for rows the reader may see the profits of (the caller nulls the rest).
 * - Priorities: open follow-ups by due date, with the overdue and due-today counts and the first three.
 * - Pulse: all, active, awaiting first issue (no first issue up to today) and reactivation (dormant over 90 days), with the
 *   first five of the chosen one. Completed and activity follow ClientRules, as the directory filters do.
 */
final class SalesHome
{
    public const PULSE = ['all', 'active', 'never', 'dormant'];

    public const METRICS = ['tickets', 'revenue'];

    /**
     * @param  list<object>  $clients  visible clients, in creation order
     * @param  list<object>  $metrics  monthly rows of visible clients: client_id, month, tickets, revenue (null when hidden)
     * @param  list<object>  $followups  open follow-ups of visible clients: due_on
     * @return array<string, mixed>
     */
    public static function build(array $clients, array $metrics, array $followups, string $month, ?string $from, ?string $to, string $pulse, string $metric, string $today): array
    {
        $current = self::summary($metrics, $month);
        $completed = array_filter($clients, [ClientRules::class, 'completed']);
        $cards = [
            'completed' => count($completed),
            'completedActive' => count(array_filter($completed, fn (object $client): bool => ClientRules::active($client, $today))),
            'all' => count($clients),
            'new' => count(array_filter($clients, fn (object $client): bool => ClientRules::joined($client, $month, $from, $to))),
            'issued' => $current['known'] ? $current['activeClients'] : null,
            'performance' => $current['known'] ? $current['tickets'] : null,
        ];
        $series = array_map(function (string $key) use ($metrics, $metric): array {
            $summary = self::summary($metrics, $key);

            return ['month' => $key, 'value' => $metric === 'revenue' ? $summary['revenue'] : ($summary['known'] ? $summary['tickets'] : null)];
        }, ClientRules::sixMonths($month));
        $max = max(1, ...array_map(fn (array $row): float => (float) ($row['value'] ?? 0), $series));
        foreach ($series as &$row) {
            // A month without records draws no bar, so it never looks like activity; a recorded zero keeps the minimum bar.
            $row['height'] = $row['value'] === null ? 0 : max(3, round(((float) $row['value']) / $max * 100, 2));
        }
        unset($row);
        usort($followups, fn (object $a, object $b): int => strcmp((string) $a->due_on, (string) $b->due_on));
        $segments = [
            'all' => $clients,
            'active' => array_values(array_filter($clients, fn (object $client): bool => ClientRules::active($client, $today))),
            'never' => array_values(array_filter($clients, fn (object $client): bool => ! ClientRules::issued($client->first_issue_on, $today))),
            'dormant' => array_values(array_filter($clients, fn (object $client): bool => ClientRules::segment($client, $today) === 'dormant')),
        ];

        return [
            'cards' => $cards,
            'chart' => ['metric' => $metric, 'current' => $metric === 'revenue' ? $current['revenue'] : ($current['known'] ? $current['tickets'] : null), 'series' => $series],
            'priorities' => [
                'open' => count($followups),
                'late' => count(array_filter($followups, fn (object $row): bool => $row->due_on < $today)),
                'today' => count(array_filter($followups, fn (object $row): bool => $row->due_on === $today)),
                'first' => array_slice($followups, 0, 3),
            ],
            'pulse' => ['selected' => $pulse, 'counts' => array_map('count', $segments), 'clients' => array_slice($segments[$pulse], 0, 5)],
        ];
    }

    /** @return array{tickets: int, activeClients: int, revenue: float|null, known: bool} one month of recorded performance */
    public static function summary(array $metrics, string $month): array
    {
        $rows = array_filter($metrics, fn (object $row): bool => $row->month === $month);
        $revenue = array_filter($rows, fn (object $row): bool => $row->revenue !== null);

        return [
            'tickets' => array_sum(array_map(fn (object $row): int => (int) $row->tickets, $rows)),
            'activeClients' => count(array_unique(array_map(fn (object $row): int => (int) $row->client_id, array_filter($rows, fn (object $row): bool => (int) $row->tickets > 0)))),
            'revenue' => $revenue === [] ? null : round(array_sum(array_map(fn (object $row): float => (float) $row->revenue, $revenue)), 2),
            'known' => $rows !== [],
        ];
    }
}
