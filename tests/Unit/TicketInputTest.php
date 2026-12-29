<?php

namespace Tests\Unit;

use App\Reservations\TicketInput;
use App\Visa\VisaRequestInput;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TicketInputTest extends TestCase
{
    public function test_cash_details_follow_the_receiving_location(): void
    {
        $input = new TicketInput;
        foreach (VisaRequestInput::CASH_DETAILS as $place => $methods) {
            foreach ($methods as $method => $channels) {
                foreach ($channels ?: [null] as $channel) {
                    $result = $input->normalize($this->valid(['cash_location' => $place, 'cash_method' => $method, 'cash_channel' => $channel]));
                    $this->assertSame([$place, $method, $channel], [$result['cash_location'], $result['cash_method'], $result['cash_channel']]);
                }
            }
        }
        foreach ([[null, null], ['transfer', null], ['transfer', 'sham_cash'], ['cash', 'fib'], ['bank', null]] as [$method, $channel]) {
            $errors = $this->errors($this->valid(['cash_location' => 'erbil', 'cash_method' => $method, 'cash_channel' => $channel]));
            $this->assertArrayHasKey(in_array($method, ['transfer', 'cash'], true) ? 'cash_channel' : 'cash_method', $errors);
        }
    }

    private function valid(array $overrides = []): array
    {
        return array_merge([
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'cash_channel' => null,
            'customer_type' => 'cash_customer', 'customer_name' => '  Ali   Hassan ', 'passenger_name' => 'Ali Hassan, Sara Hassan',
            'pnr' => 'ab12Cd', 'supplier_id' => '7', 'currency' => 'USD', 'flight_datetime' => '2026-11-01T14:30',
            'fare_mode' => 'total_only', 'adult_count' => '1', 'child_count' => 0, 'infant_count' => '0',
            'total_sale_amount' => '500', 'total_cost_amount' => '420.5',
        ], $overrides);
    }

    private function errors(array $input): array
    {
        try {
            (new TicketInput)->normalize($input);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }
        $this->fail('Expected a validation error.');
    }

    public function test_cash_customer_is_normalized_with_server_computed_fares(): void
    {
        $this->assertSame([
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'cash_channel' => null,
            'customer_type' => 'cash_customer', 'customer_name' => 'Ali Hassan', 'agent_rep_name' => null,
            'passenger_name' => 'Ali Hassan, Sara Hassan', 'pnr' => 'ab12Cd', 'booking_reference' => null, 'supplier_id' => 7, 'currency' => 'USD',
            'flight_at_utc' => '2026-11-01 11:30:00', 'notes' => null,
            'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000',
            'fare_mode' => 'total_only', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0,
            'total_sale_amount' => '500.000', 'total_cost_amount' => '420.500', 'profit_amount' => '79.500',
            'is_loss' => false, 'lines' => [], 'loss_confirmed' => false,
        ], (new TicketInput)->normalize($this->valid()));
    }

    public function test_agency_on_account_keeps_independent_names_and_drops_stale_cash_location(): void
    {
        $result = (new TicketInput)->normalize($this->valid([
            'payment_status' => 'installment', 'cash_location' => 'uae', 'customer_type' => 'agent_representative',
            'agent_rep_name' => ' Sky  Travel ', 'customer_name' => 'Ali Hassan',
        ]));

        $this->assertNull($result['cash_location']);
        $this->assertSame(['Sky Travel', 'Ali Hassan'], [$result['agent_rep_name'], $result['customer_name']]);
        $this->assertNull((new TicketInput)->normalize($this->valid([
            'customer_type' => 'agent_representative', 'agent_rep_name' => 'Sky', 'customer_name' => null,
        ]))['customer_name']);
    }

    #[DataProvider('combinations')]
    public function test_payment_and_customer_axes_are_independent(string $payment, string $type, ?string $location, array $required): void
    {
        $input = $this->valid([
            'payment_status' => $payment, 'customer_type' => $type, 'cash_location' => 'syria',
            'customer_name' => 'Ali', 'agent_rep_name' => 'Sky',
        ]);
        $result = (new TicketInput)->normalize($input);
        $this->assertSame([$payment, $type, $location], [$result['payment_status'], $result['customer_type'], $result['cash_location']]);
        $this->assertSame($type === 'cash_customer' ? null : 'Sky', $result['agent_rep_name']);
        $this->assertSame('Ali', $result['customer_name']);

        foreach ($required as $field) {
            $this->assertSame([__('reservation_ticket.required')], $this->errors(array_merge($input, [$field => '']))[$field]);
        }
    }

    public static function combinations(): array
    {
        return [
            'cash customer' => ['cash_payment', 'cash_customer', 'syria', ['cash_location', 'customer_name']],
            'cash agent' => ['cash_payment', 'agent_representative', 'syria', ['cash_location', 'agent_rep_name']],
            'installment customer' => ['installment', 'cash_customer', null, ['customer_name']],
            'installment agent' => ['installment', 'agent_representative', null, ['agent_rep_name']],
        ];
    }

    public function test_stale_hidden_fields_are_discarded_even_when_malformed(): void
    {
        $result = (new TicketInput)->normalize($this->valid([
            'payment_status' => 'installment', 'cash_location' => ['x'], 'agent_rep_name' => ['x'],
            'fare_mode' => 'per_category', 'adult_count' => 2, 'child_count' => 0,
            'adult_unit_sale_amount' => '100', 'adult_unit_cost_amount' => '90',
            'child_unit_sale_amount' => ['x'], 'total_sale_amount' => '1',
        ]));

        $this->assertSame([null, null], [$result['cash_location'], $result['agent_rep_name']]);
        $this->assertSame(['200.000', '180.000', '20.000'], [$result['total_sale_amount'], $result['total_cost_amount'], $result['profit_amount']]);
        $this->assertSame([[
            'passenger_category' => 'adult', 'passenger_count_snapshot' => 2, 'unit_sale_amount' => '100.000',
            'unit_cost_amount' => '90.000', 'line_sale_amount' => '200.000', 'line_cost_amount' => '180.000',
        ]], $result['lines']);
    }

    #[DataProvider('flightTimes')]
    public function test_flight_time_is_strict_damascus_local_time(mixed $value, ?string $utc): void
    {
        if ($utc !== null) {
            $this->assertSame($utc, (new TicketInput)->normalize($this->valid(['flight_datetime' => $value]))['flight_at_utc']);

            return;
        }
        $this->assertSame([__('reservation_ticket.datetime')], $this->errors($this->valid(['flight_datetime' => $value]))['flight_datetime']);
    }

    public static function flightTimes(): array
    {
        return [
            'explicit midnight' => ['2026-11-01T00:00', '2026-10-31 21:00:00'],
            'pre-2022 winter offset' => ['2021-01-10T12:00', '2021-01-10 10:00:00'],
            'date only' => ['2026-11-01', null],
            'invalid day' => ['2026-02-30T10:00', null],
            'invalid hour' => ['2026-11-01T24:00', null],
            'invalid minute' => ['2026-11-01T10:60', null],
            'seconds' => ['2026-11-01T10:00:00', null],
            'zulu suffix' => ['2026-11-01T10:00Z', null],
            'offset suffix' => ['2026-11-01T10:00+03:00', null],
            'space separator' => ['2026-11-01 10:00', null],
            'nonexistent DST gap' => ['2021-03-26T00:30', null],
            'array' => [['2026-11-01T10:00'], null],
            'integer' => [1767225600, null],
        ];
    }

    #[DataProvider('ordinaryChoices')]
    public function test_ordinary_operations_and_currencies_are_accepted(string $operation, string $currency): void
    {
        $result = (new TicketInput)->normalize($this->valid(['operation_type' => $operation, 'currency' => $currency]));

        $this->assertSame([$operation, $currency], [$result['operation_type'], $result['currency']]);
    }

    public static function ordinaryChoices(): array
    {
        return [['issued', 'USD'], ['change', 'AED'], ['split', 'JOD'], ['issued', 'SYP'], ['change', 'IQD']];
    }

    public function test_booking_reference_is_optional_bounded_and_independent_of_the_pnr(): void
    {
        $normalize = fn (array $overrides): array => (new TicketInput)->normalize($this->valid($overrides));
        // Absent, empty and blank all mean no booking reference; the PNR is never copied into it.
        foreach ([[], ['booking_reference' => ''], ['booking_reference' => '   '], ['booking_reference' => null]] as $overrides) {
            $this->assertSame(['ab12Cd', null], array_values(array_intersect_key($normalize($overrides), ['pnr' => 1, 'booking_reference' => 1])));
        }
        $result = $normalize(['pnr' => 'XY-4ABCDE', 'booking_reference' => '  774 412 ']);
        $this->assertSame(['XY-4ABCDE', '774 412'], [$result['pnr'], $result['booking_reference']]);
        // The same value as the PNR is kept as entered; nothing forces the two apart or together.
        $this->assertSame('AB12CD', $normalize(['pnr' => 'AB12CD', 'booking_reference' => 'AB12CD'])['booking_reference']);

        $this->assertSame('X'.str_repeat('9', 49), $normalize(['booking_reference' => 'X'.str_repeat('9', 49)])['booking_reference']);
        $this->assertSame([__('reservation_ticket.too_long', ['max' => 50])], $this->errors($this->valid(['booking_reference' => str_repeat('9', 51)]))['booking_reference']);
        foreach (["AB\u{202E}12", "AB\n12", ['AB12'], 12] as $bad) {
            $this->assertSame([__('reservation_ticket.invalid')], $this->errors($this->valid(['booking_reference' => $bad]))['booking_reference']);
        }
        // A booking reference never satisfies the required PNR.
        $this->assertSame([__('reservation_ticket.required')], $this->errors($this->valid(['pnr' => '', 'booking_reference' => 'AB12CD']))['pnr']);
    }

    public function test_server_and_unknown_fields_are_rejected_not_copied(): void
    {
        $fields = ['id', 'public_id', 'created_by', 'department_id', 'status', 'profit_amount', 'is_loss', 'supplier_name', 'lines'];
        $errors = $this->errors($this->valid() + array_fill_keys($fields, '1') + [5 => 'x']);

        $this->assertSame(array_merge($fields, [5]), array_keys($errors));
        $this->assertSame([__('reservation_ticket.unknown_field')], $errors['profit_amount']);
    }

    #[DataProvider('malformed')]
    public function test_malformed_values_fail_on_their_field(array $overrides, string $field, string $message): void
    {
        $this->assertSame([__("reservation_ticket.$message")], $this->errors($this->valid($overrides))[$field]);
    }

    public static function malformed(): array
    {
        return [
            'refund operation' => [['operation_type' => 'refund'], 'operation_type', 'invalid'],
            'visa payment value' => [['payment_status' => 'cash_customer'], 'payment_status', 'invalid'],
            'visa customer value' => [['customer_type' => 'agency'], 'customer_type', 'invalid'],
            'currency case' => [['currency' => 'usd'], 'currency', 'invalid'],
            'currency array' => [['currency' => ['USD']], 'currency', 'invalid'],
            'location' => [['cash_location' => 'Syria'], 'cash_location', 'invalid'],
            'free text supplier' => [['supplier_id' => 'Fly Co'], 'supplier_id', 'invalid'],
            'zero supplier' => [['supplier_id' => 0], 'supplier_id', 'invalid'],
            'float supplier' => [['supplier_id' => 7.0], 'supplier_id', 'invalid'],
            'missing supplier' => [['supplier_id' => null], 'supplier_id', 'required'],
            'bidi override' => [['passenger_name' => "Ali \u{202E}nasaH"], 'passenger_name', 'invalid'],
            'newline in pnr' => [['pnr' => "AB\nCD"], 'pnr', 'invalid'],
            'invalid utf8' => [['customer_name' => "\xC3\x28"], 'customer_name', 'invalid'],
            'blank pnr' => [['pnr' => "  \u{00A0} "], 'pnr', 'required'],
            'notes control' => [['notes' => "ok\x07"], 'notes', 'invalid'],
            'notes array' => [['notes' => ['x']], 'notes', 'invalid'],
            'fare mode' => [['fare_mode' => 'manual'], 'fare_mode', 'invalid'],
            'negative count' => [['adult_count' => -1], 'adult_count', 'count'],
            'decimal count' => [['child_count' => '1.0'], 'child_count', 'count'],
            'float count' => [['infant_count' => 1.0], 'infant_count', 'count'],
            'huge int count' => [['adult_count' => PHP_INT_MAX], 'adult_count', 'count'],
            'no passengers' => [['adult_count' => 0], 'adult_count', 'passengers_required'],
            'float amount' => [['total_sale_amount' => 500.5], 'total_sale_amount', 'money'],
            'negative amount' => [['total_cost_amount' => '-1'], 'total_cost_amount', 'money'],
            'four decimals' => [['total_cost_amount' => '1.0001'], 'total_cost_amount', 'money'],
            'sixteen digits' => [['total_sale_amount' => '1000000000000000'], 'total_sale_amount', 'money'],
            'missing total' => [['total_cost_amount' => null], 'total_cost_amount', 'required'],
            'missing unit rate' => [['fare_mode' => 'per_category', 'adult_unit_sale_amount' => '1'], 'adult_unit_cost_amount', 'required'],
            'refund amount' => [['refund_to_customer' => '5'], 'refund_to_customer', 'refund_not_allowed'],
            'refund array' => [['refund_from_supplier' => ['0']], 'refund_from_supplier', 'refund_not_allowed'],
            'refund float' => [['refund_from_supplier' => 0.0], 'refund_from_supplier', 'refund_not_allowed'],
            'confirmation word' => [['loss_confirmed' => 'true'], 'loss_confirmed', 'invalid'],
        ];
    }

    public function test_text_keeps_case_and_notes_keep_lines(): void
    {
        $result = (new TicketInput)->normalize($this->valid([
            'pnr' => ' xY9z ', 'notes' => "\r\n  First   line\r\n\r\nسطر\tثان  \r", 'refund_to_customer' => '0.000', 'refund_from_supplier' => 0,
        ]));

        $this->assertSame(['xY9z', "First line\n\nسطر ثان"], [$result['pnr'], $result['notes']]);
        $this->assertSame(['0.000', '0.000'], [$result['refund_to_customer'], $result['refund_from_supplier']]);
    }

    public function test_server_loss_requires_affirmative_confirmation(): void
    {
        $loss = $this->valid(['total_sale_amount' => '100', 'total_cost_amount' => '100.001']);

        foreach ([null, false, 0, '0'] as $value) {
            $this->assertSame([__('reservation_ticket.loss_confirmation_required')], $this->errors($loss + ['loss_confirmed' => $value])['loss_confirmed']);
        }
        foreach ([true, 1, '1'] as $value) {
            $result = (new TicketInput)->normalize($loss + ['loss_confirmed' => $value]);
            $this->assertSame(['-0.001', true, true], [$result['profit_amount'], $result['is_loss'], $result['loss_confirmed']]);
        }
        $this->assertFalse((new TicketInput)->normalize($this->valid(['loss_confirmed' => '0']))['loss_confirmed']);
    }

    public function test_legitimate_name_joiners_are_preserved_without_allowing_bidi_overrides(): void
    {
        $name = "محمد\u{200C}رضا علی\u{200D}زاده";
        $result = (new TicketInput)->normalize($this->valid(['passenger_name' => $name]));

        $this->assertSame($name, $result['passenger_name']);
        $this->assertArrayHasKey('passenger_name', $this->errors($this->valid([
            'passenger_name' => $name."\u{202E}",
        ])));
    }

    public static function textBounds(): array
    {
        // Agency so that customer_name and agent_rep_name are both accepted; limits count cleaned Unicode characters.
        return [
            'customer name' => ['customer_name', 'ع', 190],
            'agent name' => ['agent_rep_name', 'ع', 190],
            'passenger name' => ['passenger_name', "\u{E9}", 190],
            'pnr' => ['pnr', 'A', 50],
        ];
    }

    #[DataProvider('textBounds')]
    public function test_text_fields_accept_the_column_length_and_refuse_one_more_character(string $field, string $char, int $max): void
    {
        $agency = ['customer_type' => 'agent_representative', 'agent_rep_name' => 'Agent', 'payment_status' => 'installment'];
        $exact = str_repeat($char, $max);
        // Surrounding and collapsed spaces are removed before measuring, so they never push a valid value over the limit.
        $result = (new TicketInput)->normalize($this->valid([$field => '  '.$exact.'  '] + $agency));
        $this->assertSame($exact, $result[$field]);

        $this->assertSame([$field => [__('reservation_ticket.too_long', ['max' => $max])]], $this->errors($this->valid([$field => $exact.$char] + $agency)));
    }

    public function test_notes_are_bounded_by_utf8_bytes_not_characters(): void
    {
        // 32767 two-byte letters plus one ASCII byte is exactly 65535 bytes but far fewer characters.
        $exact = str_repeat('ع', 32767).'a';
        $this->assertSame(65535, strlen($exact));
        $this->assertSame($exact, (new TicketInput)->normalize($this->valid(['notes' => $exact]))['notes']);

        $tooLong = str_repeat('ع', 32768);
        $this->assertSame(65536, strlen($tooLong));
        $this->assertSame(['notes' => [__('reservation_ticket.notes_too_long', ['max' => 65535])]], $this->errors($this->valid(['notes' => $tooLong])));
        // Edge whitespace is cleaned before measuring.
        $this->assertSame($exact, (new TicketInput)->normalize($this->valid(['notes' => "\n  ".$exact."  \r\n"]))['notes']);
    }

    public function test_arithmetic_overflow_maps_to_a_fare_level_key(): void
    {
        $errors = $this->errors($this->valid([
            'fare_mode' => 'per_category', 'adult_count' => '999999999999999999',
            'adult_unit_sale_amount' => '1', 'adult_unit_cost_amount' => '0',
        ]));

        $this->assertSame(['fares' => [__('reservation_ticket.fare_overflow')]], $errors);
    }

    public function test_same_instance_is_reusable_after_failure(): void
    {
        $input = new TicketInput;
        try {
            $input->normalize($this->valid(['pnr' => '', 'currency' => 'EUR']));
            $this->fail('Expected a validation error.');
        } catch (ValidationException) {
        }

        $this->assertSame('ab12Cd', $input->normalize($this->valid())['pnr']);
    }

    private function refund(array $overrides = []): array
    {
        return $this->valid(array_merge([
            'operation_type' => 'partial_refund', 'refund_to_customer' => '100', 'refund_from_supplier' => '120.5',
        ], $overrides));
    }

    #[DataProvider('refundResults')]
    public function test_refund_result_is_supplier_minus_customer_and_ignores_stale_ordinary_fields(
        string $operation, string $toCustomer, string $fromSupplier, string $profit, bool $loss,
    ): void {
        $result = (new TicketInput)->normalize($this->refund([
            'operation_type' => $operation, 'refund_to_customer' => $toCustomer, 'refund_from_supplier' => $fromSupplier,
            'fare_mode' => 'per_category', 'adult_count' => 1, 'child_count' => '2', 'total_sale_amount' => ['x'],
            'total_cost_amount' => null, 'adult_unit_sale_amount' => '-1', 'loss_confirmed' => 'yes',
        ]));

        $this->assertSame([
            'operation_type' => $operation, 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'cash_channel' => null,
            'customer_type' => 'cash_customer', 'customer_name' => 'Ali Hassan', 'agent_rep_name' => null,
            'passenger_name' => 'Ali Hassan, Sara Hassan', 'pnr' => 'ab12Cd', 'booking_reference' => null, 'supplier_id' => 7, 'currency' => 'USD',
            'flight_at_utc' => '2026-11-01 11:30:00', 'notes' => null,
            'refund_to_customer' => $toCustomer, 'refund_from_supplier' => $fromSupplier,
            'fare_mode' => 'total_only', 'adult_count' => 1, 'child_count' => 2, 'infant_count' => 0,
            'total_sale_amount' => '0.000', 'total_cost_amount' => '0.000', 'profit_amount' => $profit,
            'is_loss' => $loss, 'lines' => [], 'loss_confirmed' => false,
        ], $result);
    }

    public static function refundResults(): array
    {
        return [
            'full zero amounts' => ['full_refund', '0.000', '0.000', '0.000', false],
            'full positive' => ['full_refund', '100.000', '120.500', '20.500', false],
            'partial zero' => ['partial_refund', '50.250', '50.250', '0.000', false],
            'full negative' => ['full_refund', '80.001', '80.000', '-0.001', true],
            'partial max loss' => ['partial_refund', '999999999999999.999', '0.000', '-999999999999999.999', true],
            'full max gain' => ['full_refund', '0.000', '999999999999999.999', '999999999999999.999', false],
        ];
    }

    #[DataProvider('malformedRefunds')]
    public function test_malformed_refund_values_fail_on_their_field(array $overrides, string $field, string $message): void
    {
        $this->assertSame([__("reservation_ticket.$message")], $this->errors($this->refund($overrides))[$field]);
    }

    public static function malformedRefunds(): array
    {
        return [
            'missing customer refund' => [['refund_to_customer' => null], 'refund_to_customer', 'required'],
            'blank supplier refund' => [['refund_from_supplier' => ''], 'refund_from_supplier', 'required'],
            'array' => [['refund_to_customer' => ['1']], 'refund_to_customer', 'money'],
            'float' => [['refund_from_supplier' => 1.5], 'refund_from_supplier', 'money'],
            'exponent' => [['refund_from_supplier' => '1e3'], 'refund_from_supplier', 'money'],
            'negative' => [['refund_to_customer' => '-1'], 'refund_to_customer', 'money'],
            'four decimals' => [['refund_to_customer' => '1.0001'], 'refund_to_customer', 'money'],
            'sixteen digits' => [['refund_from_supplier' => '1000000000000000'], 'refund_from_supplier', 'money'],
            'no passengers' => [['adult_count' => 0], 'adult_count', 'passengers_required'],
            'negative count' => [['infant_count' => -1], 'infant_count', 'count'],
            'cash location' => [['cash_location' => null], 'cash_location', 'required'],
            'customer name' => [['customer_name' => ' '], 'customer_name', 'required'],
            'agent name' => [['customer_type' => 'agent_representative'], 'agent_rep_name', 'required'],
        ];
    }

    public function test_refund_needs_no_parent_and_refuses_parent_or_client_profit(): void
    {
        $input = $this->refund();
        unset($input['refund_from_supplier']);
        $this->assertSame([__('reservation_ticket.required')], $this->errors($input)['refund_from_supplier']);

        $errors = $this->errors($this->refund(['original_ticket_id' => '1', 'profit_amount' => '20.5', 'lines' => []]));
        $this->assertSame(['original_ticket_id', 'profit_amount', 'lines'], array_keys($errors));
    }

    public function test_same_instance_switches_between_refund_and_ordinary_rules(): void
    {
        $input = new TicketInput;
        $this->assertSame('-1.000', $input->normalize($this->refund(['refund_from_supplier' => '99']))['profit_amount']);

        try {
            $input->normalize($this->valid(['total_cost_amount' => '501', 'refund_to_customer' => '100']));
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame([
                'refund_to_customer' => [__('reservation_ticket.refund_not_allowed')],
                'loss_confirmed' => [__('reservation_ticket.loss_confirmation_required')],
            ], $exception->errors());
        }

        $result = $input->normalize($this->valid(['refund_to_customer' => '0', 'refund_from_supplier' => '0.0']));
        $this->assertSame(['0.000', '0.000', '500.000', '79.500'], [
            $result['refund_to_customer'], $result['refund_from_supplier'], $result['total_sale_amount'], $result['profit_amount'],
        ]);
        $this->assertSame('20.500', $input->normalize($this->refund(['operation_type' => 'full_refund']))['profit_amount']);
    }

    public function test_messages_resolve_in_arabic_and_english(): void
    {
        foreach (['en' => 'Enter a real Damascus date', 'ar' => 'بتوقيت دمشق'] as $locale => $fragment) {
            app()->setLocale($locale);
            $errors = $this->errors($this->valid(['flight_datetime' => '2026-11-01', 'loss_confirmed' => 'yes']));

            $this->assertStringContainsString($fragment, $errors['flight_datetime'][0]);
            $this->assertStringNotContainsString('reservation_ticket.', $errors['loss_confirmed'][0]);
        }
    }
}
