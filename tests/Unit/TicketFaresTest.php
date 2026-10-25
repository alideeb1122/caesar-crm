<?php

namespace Tests\Unit;

use App\Reservations\TicketFares;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TicketFaresTest extends TestCase
{
    private const MAX = '999999999999999.999';

    public function test_total_only_keeps_counts_and_entered_totals_without_inventing_lines(): void
    {
        $result = TicketFares::calculate([
            'fare_mode' => 'total_only', 'adult_count' => 2, 'child_count' => '1', 'infant_count' => 1,
            'total_sale_amount' => '1250', 'total_cost_amount' => '1000.5',
            'adult_unit_sale_amount' => '400', 'profit_amount' => '9999', 'customer_name' => 'ignored',
        ]);

        $this->assertSame([
            'fare_mode' => 'total_only', 'adult_count' => 2, 'child_count' => 1, 'infant_count' => 1,
            'total_sale_amount' => '1250.000', 'total_cost_amount' => '1000.500', 'profit_amount' => '249.500',
            'is_loss' => false, 'lines' => [],
        ], $result);
    }

    public function test_per_category_recomputes_lines_and_totals_from_unit_fares_exactly(): void
    {
        $result = TicketFares::calculate([
            'fare_mode' => 'per_category', 'adult_count' => 3, 'child_count' => 1, 'infant_count' => '2',
            'adult_unit_sale_amount' => '0.1', 'adult_unit_cost_amount' => '0.07',
            'child_unit_sale_amount' => '0.2', 'child_unit_cost_amount' => '0.150',
            'infant_unit_sale_amount' => '015.005', 'infant_unit_cost_amount' => '0',
            'total_sale_amount' => '1', 'total_cost_amount' => '1', 'profit_amount' => '1',
        ]);

        $this->assertSame([
            'fare_mode' => 'per_category', 'adult_count' => 3, 'child_count' => 1, 'infant_count' => 2,
            'total_sale_amount' => '30.510', 'total_cost_amount' => '0.360', 'profit_amount' => '30.150',
            'is_loss' => false,
            'lines' => [
                ['passenger_category' => 'adult', 'passenger_count_snapshot' => 3, 'unit_sale_amount' => '0.100',
                    'unit_cost_amount' => '0.070', 'line_sale_amount' => '0.300', 'line_cost_amount' => '0.210'],
                ['passenger_category' => 'child', 'passenger_count_snapshot' => 1, 'unit_sale_amount' => '0.200',
                    'unit_cost_amount' => '0.150', 'line_sale_amount' => '0.200', 'line_cost_amount' => '0.150'],
                ['passenger_category' => 'infant', 'passenger_count_snapshot' => 2, 'unit_sale_amount' => '15.005',
                    'unit_cost_amount' => '0.000', 'line_sale_amount' => '30.010', 'line_cost_amount' => '0.000'],
            ],
        ], $result);
    }

    public function test_per_category_sums_decimal_fractions_without_float_drift(): void
    {
        $result = TicketFares::calculate($this->perCategory(['child_count' => 1, 'adult_unit_sale_amount' => '0.1', 'adult_unit_cost_amount' => '0.3',
            'child_unit_sale_amount' => '0.2', 'child_unit_cost_amount' => '0']));

        $this->assertSame(['0.300', '0.300', '0.000', false], [
            $result['total_sale_amount'], $result['total_cost_amount'], $result['profit_amount'], $result['is_loss'],
        ]);
    }

    public function test_zero_count_categories_ignore_stale_or_malformed_hidden_rates_and_get_no_rows(): void
    {
        $result = TicketFares::calculate($this->perCategory([
            'adult_count' => 0, 'child_count' => 2, 'adult_unit_sale_amount' => 'stale', 'infant_unit_cost_amount' => '-5',
            'child_unit_sale_amount' => '10', 'child_unit_cost_amount' => '12.25',
        ]));

        $this->assertSame(['child'], array_column($result['lines'], 'passenger_category'));
        $this->assertSame(['20.000', '24.500', '-4.500', true], [
            $result['total_sale_amount'], $result['total_cost_amount'], $result['profit_amount'], $result['is_loss'],
        ]);
    }

    public function test_loss_is_returned_not_refused_and_repeated_calls_share_no_state(): void
    {
        $loss = ['fare_mode' => 'total_only', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0,
            'total_sale_amount' => '0', 'total_cost_amount' => self::MAX];

        $first = TicketFares::calculate($loss);
        TicketFares::calculate($this->perCategory(['child_count' => 1, 'child_unit_sale_amount' => '7', 'child_unit_cost_amount' => '1']));

        $this->assertSame(['-'.self::MAX, true, []], [$first['profit_amount'], $first['is_loss'], $first['lines']]);
        $this->assertSame($first, TicketFares::calculate($loss));
        $this->assertSame(['1.000', '0.000', '1.000', false], array_values(array_intersect_key(
            TicketFares::calculate($this->perCategory()),
            array_flip(['total_sale_amount', 'total_cost_amount', 'profit_amount', 'is_loss']),
        )));
    }

    public function test_upper_bounds_are_accepted_exactly(): void
    {
        $maxAmount = TicketFares::calculate($this->perCategory(['adult_unit_sale_amount' => self::MAX]));
        $maxCount = TicketFares::calculate($this->perCategory([
            'adult_count' => '999999999999999999', 'adult_unit_sale_amount' => '0.001', 'adult_unit_cost_amount' => '0',
        ]));

        $this->assertSame(self::MAX, $maxAmount['total_sale_amount']);
        $this->assertSame([999999999999999999, self::MAX], [$maxCount['adult_count'], $maxCount['lines'][0]['line_sale_amount']]);
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_input_is_refused(array $overrides): void
    {
        $this->expectException(InvalidArgumentException::class);

        TicketFares::calculate(array_merge($this->perCategory(), $overrides));
    }

    public static function invalidInputs(): array
    {
        $amounts = ['float' => 1.5, 'int' => 5, 'null' => null, 'array' => ['1'], 'empty' => '', 'negative' => '-1', 'plus' => '+1',
            'exponent' => '1e3', 'grouped' => '1,000', 'leading dot' => '.5', 'trailing dot' => '5.', 'scale 4' => '1.0001',
            'integer digits 16' => '1000000000000000', 'space' => ' 1', 'trailing newline' => "1\n", 'arabic digits' => '١'];
        $counts = ['negative' => -1, 'negative string' => '-1', 'float' => 1.0, 'decimal string' => '1.0', 'bool' => true,
            'null' => null, 'array' => [1], 'above bound' => 1000000000000000000, 'above bound string' => '1000000000000000000',
            'php int max' => PHP_INT_MAX, 'trailing newline' => "1\n"];

        $cases = [
            'unknown mode' => [['fare_mode' => 'per_person']],
            'mode case' => [['fare_mode' => 'Total_Only']],
            'mode array' => [['fare_mode' => ['total_only']]],
            'missing mode' => [['fare_mode' => null]],
            'all zero counts' => [['adult_count' => 0]],
            'missing active rate' => [['adult_unit_cost_amount' => null]],
            'missing total in total_only' => [['fare_mode' => 'total_only', 'total_sale_amount' => '1']],
            'line product overflow' => [['adult_count' => 2, 'adult_unit_sale_amount' => '500000000000000']],
            'ticket sum overflow' => [['child_count' => 1, 'adult_unit_cost_amount' => self::MAX,
                'child_unit_sale_amount' => '0', 'child_unit_cost_amount' => '0.001']],
        ];
        foreach ($amounts as $name => $amount) {
            $cases["amount {$name}"] = [['adult_unit_sale_amount' => $amount]];
        }
        foreach ($counts as $name => $count) {
            $cases["count {$name}"] = [['infant_count' => $count]];
        }

        return $cases;
    }

    /** One adult at 1/0 by default. */
    private function perCategory(array $overrides = []): array
    {
        return array_merge([
            'fare_mode' => 'per_category', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0,
            'adult_unit_sale_amount' => '1', 'adult_unit_cost_amount' => '0',
        ], $overrides);
    }
}
