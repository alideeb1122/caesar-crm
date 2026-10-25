<?php

namespace App\Reservations;

use InvalidArgumentException;

/**
 * Pure fare arithmetic for ordinary ticket operations; issued/change/split share it (RESERVATIONS_WORKFLOW_SPEC, D-073).
 * Refund results and the confirmation/audit of a negative result belong to the ticket command, not here.
 * No database, currency conversion or float: amounts are exact thousandths in native integers, which DECIMAL(18,3) fits.
 * per_category never trusts posted totals or profit, and total_only never fabricates per-person lines.
 * Errors are InvalidArgumentException for this internal boundary; localized field validation stays with HTTP.
 */
final class TicketFares
{
    public const MODES = ['total_only', 'per_category'];

    public const CATEGORIES = ['adult', 'child', 'infant'];

    /** DECIMAL(18,3) maximum 999999999999999.999 expressed in thousandths. */
    private const MAX_THOUSANDTHS = 999_999_999_999_999_999;

    /**
     * Above this count no nonzero unit fare (>= 0.001) yields a representable line total, and three counts still
     * sum inside a native integer. Derived from the amount bound, not a business passenger limit.
     */
    private const MAX_COUNT = self::MAX_THOUSANDTHS;

    /**
     * Entry point for ticket-create input. Keys other than those below are ignored.
     *
     * Counts `adult_count`, `child_count`, `infant_count` are required: int or ASCII digit string, >= 0, sum >= 1.
     * Amounts are strings `^\d{1,15}(\.\d{1,3})?$`. total_only reads `total_sale_amount` and `total_cost_amount`.
     * per_category reads `{category}_unit_sale_amount` and `{category}_unit_cost_amount` only for categories with
     * a nonzero count; zero-count rates and posted totals are ignored.
     *
     * @param  array<string, mixed>  $input
     * @return array{
     *     fare_mode: 'total_only'|'per_category',
     *     adult_count: int,
     *     child_count: int,
     *     infant_count: int,
     *     total_sale_amount: string,
     *     total_cost_amount: string,
     *     profit_amount: string,
     *     is_loss: bool,
     *     lines: list<array{
     *         passenger_category: 'adult'|'child'|'infant',
     *         passenger_count_snapshot: int,
     *         unit_sale_amount: string,
     *         unit_cost_amount: string,
     *         line_sale_amount: string,
     *         line_cost_amount: string
     *     }>
     * }
     *
     * Amount strings are canonical with scale 3; profit is sale - cost and may be negative (is_loss for later confirmation).
     *
     * @throws InvalidArgumentException
     */
    public static function calculate(array $input): array
    {
        $mode = $input['fare_mode'] ?? null;
        if (! is_string($mode) || ! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('fare_mode must be total_only or per_category.');
        }

        $counts = [];
        foreach (self::CATEGORIES as $category) {
            $counts[$category] = self::count($input, $category.'_count');
        }
        if (array_sum($counts) === 0) {
            throw new InvalidArgumentException('At least one passenger is required.');
        }

        $lines = [];
        if ($mode === 'total_only') {
            $sale = self::amount($input, 'total_sale_amount');
            $cost = self::amount($input, 'total_cost_amount');
        } else {
            $sale = 0;
            $cost = 0;
            foreach ($counts as $category => $count) {
                if ($count === 0) {
                    continue;
                }
                $unitSale = self::amount($input, $category.'_unit_sale_amount');
                $unitCost = self::amount($input, $category.'_unit_cost_amount');
                $lineSale = self::multiply($unitSale, $count, $category.'_unit_sale_amount');
                $lineCost = self::multiply($unitCost, $count, $category.'_unit_cost_amount');
                $sale = self::add($sale, $lineSale, 'total_sale_amount');
                $cost = self::add($cost, $lineCost, 'total_cost_amount');
                $lines[] = [
                    'passenger_category' => $category,
                    'passenger_count_snapshot' => $count,
                    'unit_sale_amount' => self::format($unitSale),
                    'unit_cost_amount' => self::format($unitCost),
                    'line_sale_amount' => self::format($lineSale),
                    'line_cost_amount' => self::format($lineCost),
                ];
            }
        }

        $profit = $sale - $cost;

        return [
            'fare_mode' => $mode,
            'adult_count' => $counts['adult'],
            'child_count' => $counts['child'],
            'infant_count' => $counts['infant'],
            'total_sale_amount' => self::format($sale),
            'total_cost_amount' => self::format($cost),
            'profit_amount' => self::format($profit),
            'is_loss' => $profit < 0,
            'lines' => $lines,
        ];
    }

    private static function count(array $input, string $key): int
    {
        $value = $input[$key] ?? null;
        if (is_string($value) && preg_match('/\A\d{1,18}\z/', $value) === 1) {
            $value = (int) $value;
        }
        if (! is_int($value) || $value < 0 || $value > self::MAX_COUNT) {
            throw new InvalidArgumentException("{$key} must be a non-negative integer within range.");
        }

        return $value;
    }

    /** Returns the amount in thousandths. */
    private static function amount(array $input, string $key): int
    {
        $value = $input[$key] ?? null;
        if (! is_string($value) || preg_match('/\A(\d{1,15})(?:\.(\d{1,3}))?\z/', $value, $parts) !== 1) {
            throw new InvalidArgumentException("{$key} must be a non-negative decimal string with up to 15 integer and 3 fraction digits.");
        }

        return (int) $parts[1] * 1000 + (int) str_pad($parts[2] ?? '', 3, '0');
    }

    private static function multiply(int $unit, int $count, string $key): int
    {
        if ($unit !== 0 && $count > intdiv(self::MAX_THOUSANDTHS, $unit)) {
            throw new InvalidArgumentException("{$key} multiplied by the passenger count exceeds the maximum amount.");
        }

        return $unit * $count;
    }

    private static function add(int $total, int $amount, string $key): int
    {
        if ($total > self::MAX_THOUSANDTHS - $amount) {
            throw new InvalidArgumentException("{$key} exceeds the maximum amount.");
        }

        return $total + $amount;
    }

    private static function format(int $thousandths): string
    {
        $absolute = abs($thousandths);

        return ($thousandths < 0 ? '-' : '').intdiv($absolute, 1000).'.'.str_pad((string) ($absolute % 1000), 3, '0', STR_PAD_LEFT);
    }
}
