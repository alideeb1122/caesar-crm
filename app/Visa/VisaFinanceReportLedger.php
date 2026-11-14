<?php

namespace App\Visa;

use RuntimeException;

/**
 * Pure S15-VISA-FIN report arithmetic over frozen visa finance notices; no database. A notice without a previous notice is the
 * request's first financial row with its full approved amounts. Every later notice is the difference against the notice it
 * links, recognized at its own approval time. When the currency or payment kind changed, the previous amounts are reversed in
 * their own currency and payment kind and the new amounts recorded in theirs, so no line ever mixes two currencies.
 * Amounts are exact DECIMAL(18,3) text, computed in integer thousandths. A refund amount missing on a refundable rejection is
 * unknown, never zero; on any other status there is no refund.
 */
final class VisaFinanceReportLedger
{
    public const UNKNOWN = 'unknown';

    public const KINDS = ['first', 'change', 'correction'];

    private const MONEY = ['sale', 'cost', 'result', 'refund_to', 'refund_from', 'refund_result'];

    /**
     * @param  iterable<object>  $notices  rows of VisaFinanceReport::notices(), oldest first
     * @return list<array<string, mixed>>
     */
    public static function lines(iterable $notices): array
    {
        $lines = [];
        foreach ($notices as $notice) {
            $current = self::values($notice->currency, $notice->payment_status, $notice->sale, $notice->cost, $notice->status, $notice->refund_to, $notice->refund_from);
            $line = [
                'notice_id' => (int) $notice->id, 'public_id' => $notice->public_id, 'at' => $notice->created_at,
                'kind' => $notice->previous_id === null ? 'first' : ($notice->event_type === 'administrative_correction' ? 'correction' : 'change'),
                'status' => $notice->status, 'record' => $notice,
                'original' => $notice->previous_id === null ? null : ['id' => (int) $notice->first_id, 'at' => $notice->first_at],
                'previous' => $notice->previous_id === null ? null : ['id' => (int) $notice->previous_id, 'at' => $notice->previous_at],
            ];
            if ($notice->previous_id === null) {
                $lines[] = $line + ['part' => 'entry'] + $current;

                continue;
            }
            $previous = self::values($notice->p_currency, $notice->p_payment_status, $notice->p_sale, $notice->p_cost, $notice->p_status, $notice->p_refund_to, $notice->p_refund_from);
            if ($previous['currency'] === $current['currency'] && $previous['payment'] === $current['payment']) {
                $lines[] = $line + ['part' => 'delta', 'currency' => $current['currency'], 'payment' => $current['payment']] + self::difference($current, $previous);

                continue;
            }
            $lines[] = $line + ['part' => 'reversal', 'currency' => $previous['currency'], 'payment' => $previous['payment']] + self::difference(self::zero(), $previous);
            $lines[] = $line + ['part' => 'moved'] + $current;
        }

        return $lines;
    }

    /**
     * Lines ordered by currency section (the request form's currency order first), then recognition time, notice and part.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public static function sort(array $lines): array
    {
        $rank = fn (string $currency): int => ($position = array_search($currency, VisaRequestInput::CURRENCIES, true)) === false ? PHP_INT_MAX : $position;
        usort($lines, fn (array $a, array $b): int => [$rank($a['currency']), $a['currency'], $a['at'], $a['notice_id'], $a['part'] === 'reversal' ? 0 : 1]
            <=> [$rank($b['currency']), $b['currency'], $b['at'], $b['notice_id'], $b['part'] === 'reversal' ? 0 : 1]);

        return $lines;
    }

    /**
     * Per-currency totals, never across currencies. A refund total is the sum of its known lines; unknown lines are counted
     * beside it, and a currency without any refund line has none (NULL).
     *
     * @param  list<array<string, mixed>>  $lines  already sorted
     * @return array<string, array<string, mixed>>
     */
    public static function totals(array $lines): array
    {
        $totals = [];
        foreach ($lines as $line) {
            $total = $totals[$line['currency']] ?? ['lines' => 0, 'sale' => 0, 'cost' => 0, 'result' => 0,
                'refund_to' => null, 'refund_from' => null, 'refund_result' => null, 'unknown' => ['refund_to' => 0, 'refund_from' => 0, 'refund_result' => 0]];
            $total['lines']++;
            foreach (self::MONEY as $field) {
                $value = $line[$field];
                if ($value === self::UNKNOWN) {
                    $total['unknown'][$field]++;
                } elseif ($value !== null) {
                    $total[$field] = self::add($total[$field] ?? 0, self::thousandths($value));
                }
            }
            $totals[$line['currency']] = $total;
        }
        foreach ($totals as $currency => $total) {
            foreach (self::MONEY as $field) {
                $totals[$currency][$field] = $total[$field] === null ? null : self::format($total[$field]);
            }
        }

        return $totals;
    }

    /** The refund state of one frozen record: the recorded amount, UNKNOWN on a refundable rejection without one, otherwise none. */
    public static function refund(?string $status, ?string $amount): ?string
    {
        return $amount ?? ($status === 'rejected' ? self::UNKNOWN : null);
    }

    /** @return array<string, ?string> */
    private static function values(?string $currency, ?string $payment, ?string $sale, ?string $cost, ?string $status, ?string $refundTo, ?string $refundFrom): array
    {
        if ($currency === null || $currency === '' || $payment === null || $sale === null || $cost === null) {
            throw new RuntimeException('A visa finance notice lacks its frozen currency, payment kind or amounts.');
        }
        $to = self::refund($status, $refundTo);
        $from = self::refund($status, $refundFrom);

        return ['currency' => $currency, 'payment' => $payment, 'sale' => self::format(self::thousandths($sale)), 'cost' => self::format(self::thousandths($cost)),
            'result' => self::format(self::add(self::thousandths($sale), -self::thousandths($cost))),
            'refund_to' => $to === null || $to === self::UNKNOWN ? $to : self::format(self::thousandths($to)),
            'refund_from' => $from === null || $from === self::UNKNOWN ? $from : self::format(self::thousandths($from)),
            'refund_result' => self::combine($from, $to)];
    }

    /** @return array<string, ?string> */
    private static function zero(): array
    {
        return ['sale' => '0.000', 'cost' => '0.000', 'result' => '0.000', 'refund_to' => null, 'refund_from' => null, 'refund_result' => null];
    }

    /** $after minus $before field by field; an unknown side keeps the difference unknown, two absent refunds stay absent. */
    private static function difference(array $after, array $before): array
    {
        $difference = [];
        foreach (self::MONEY as $field) {
            [$a, $b] = [$after[$field], $before[$field]];
            $difference[$field] = match (true) {
                $a === self::UNKNOWN || $b === self::UNKNOWN => self::UNKNOWN,
                $a === null && $b === null => null,
                default => self::format(self::add(self::thousandths($a ?? '0.000'), -self::thousandths($b ?? '0.000'))),
            };
        }

        return $difference;
    }

    /** From the supplier minus to the customer, as in reservation refunds. */
    private static function combine(?string $from, ?string $to): ?string
    {
        return match (true) {
            $from === self::UNKNOWN || $to === self::UNKNOWN => self::UNKNOWN,
            $from === null && $to === null => null,
            default => self::format(self::add(self::thousandths($from ?? '0.000'), -self::thousandths($to ?? '0.000'))),
        };
    }

    private static function thousandths(string $amount): int
    {
        if (preg_match('/\A(-?)(0|[1-9][0-9]{0,14})\.([0-9]{3})\z/', $amount, $parts) !== 1) {
            throw new RuntimeException('A frozen visa amount is not DECIMAL(18,3) text.');
        }

        return ($parts[1] === '-' ? -1 : 1) * ((int) $parts[2] * 1000 + (int) $parts[3]);
    }

    /** Integer addition that refuses to fall back to floating point. */
    private static function add(int $a, int $b): int
    {
        $sum = $a + $b;
        if (! is_int($sum)) {
            throw new RuntimeException('A visa report total exceeds the exact integer range.');
        }

        return $sum;
    }

    private static function format(int $thousandths): string
    {
        $absolute = abs($thousandths);

        return ($thousandths < 0 ? '-' : '').intdiv($absolute, 1000).'.'.str_pad((string) ($absolute % 1000), 3, '0', STR_PAD_LEFT);
    }
}
