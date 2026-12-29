<?php

namespace Tests\Unit;

use App\Reservations\GroundInput;
use App\Visa\VisaRequestInput;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GroundInputTest extends TestCase
{
    public function test_cash_details_follow_the_receiving_location(): void
    {
        $input = new GroundInput;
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
            'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'cash_channel' => null, 'customer_type' => 'cash_customer',
            'customer_name' => '  Ali   Hassan ', 'passenger_name' => 'Ali Hassan, Sara Hassan', 'supplier_id' => '7', 'currency' => 'USD',
            'origin_location' => ' Erbil  Airport ', 'destination_location' => 'Duhok', 'trip_datetime' => '2026-11-01T14:30',
            'reminder_offset_hours' => '24', 'total_sale_amount' => '500', 'total_cost_amount' => '420.5',
        ], $overrides);
    }

    private function errors(array $input): array
    {
        try {
            (new GroundInput)->normalize($input);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }
        $this->fail('Expected a validation error.');
    }

    public function test_cash_customer_is_normalized_with_server_derived_profit(): void
    {
        $this->assertSame([
            'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'cash_channel' => null, 'customer_type' => 'cash_customer',
            'customer_name' => 'Ali Hassan', 'agent_rep_name' => null, 'passenger_name' => 'Ali Hassan, Sara Hassan',
            'supplier_id' => 7, 'currency' => 'USD', 'origin_location' => 'Erbil Airport', 'destination_location' => 'Duhok',
            'trip_at_utc' => '2026-11-01 11:30:00', 'reminder_offset_hours' => 24,
            'total_sale_amount' => '500.000', 'total_cost_amount' => '420.500', 'notes' => null,
            'profit_amount' => '79.500', 'is_loss' => false, 'loss_confirmed' => false,
        ], (new GroundInput)->normalize($this->valid()));
    }

    #[DataProvider('combinations')]
    public function test_payment_and_customer_axes_are_independent(string $payment, string $type, ?string $location, ?string $customer, ?string $agent): void
    {
        $result = (new GroundInput)->normalize($this->valid([
            'payment_status' => $payment, 'customer_type' => $type, 'cash_location' => 'syria', 'customer_name' => 'Ali', 'agent_rep_name' => ' Sky  Travel ',
        ]));

        $this->assertSame([$payment, $type, $location, $customer, $agent],
            [$result['payment_status'], $result['customer_type'], $result['cash_location'], $result['customer_name'], $result['agent_rep_name']]);
    }

    public static function combinations(): array
    {
        return [
            'cash customer paying cash' => ['cash_payment', 'cash_customer', 'syria', 'Ali', null],
            'cash customer on installment drops location' => ['installment', 'cash_customer', null, 'Ali', null],
            'agency paying cash' => ['cash_payment', 'agent_representative', 'syria', 'Ali', 'Sky Travel'],
            'agency on installment' => ['installment', 'agent_representative', null, 'Ali', 'Sky Travel'],
        ];
    }

    public function test_agency_customer_name_is_optional_and_never_replaced_by_the_agent(): void
    {
        $result = (new GroundInput)->normalize($this->valid(['customer_type' => 'agent_representative', 'agent_rep_name' => 'Sky', 'customer_name' => '  ']));

        $this->assertSame([null, 'Sky'], [$result['customer_name'], $result['agent_rep_name']]);
    }

    #[DataProvider('refusals')]
    public function test_invalid_values_are_refused_on_their_field(array $overrides, string $field, string $key): void
    {
        $errors = $this->errors($this->valid($overrides));

        $this->assertSame([__('reservation_ground.'.$key, ['max' => 190])], $errors[$field] ?? null, json_encode($errors, JSON_UNESCAPED_UNICODE));
    }

    public static function refusals(): array
    {
        return [
            'missing payment' => [['payment_status' => null], 'payment_status', 'required'],
            'unknown payment value' => [['payment_status' => 'unknown'], 'payment_status', 'invalid'],
            'cash without location' => [['cash_location' => ''], 'cash_location', 'required'],
            'unknown location' => [['cash_location' => 'damascus'], 'cash_location', 'invalid'],
            'legacy customer type' => [['customer_type' => 'regular_customer'], 'customer_type', 'invalid'],
            'cash customer without name' => [['customer_name' => ' '], 'customer_name', 'required'],
            'agency without agent' => [['customer_type' => 'agent_representative', 'agent_rep_name' => null], 'agent_rep_name', 'required'],
            'missing passenger' => [['passenger_name' => null], 'passenger_name', 'required'],
            'array passenger' => [['passenger_name' => ['Ali']], 'passenger_name', 'invalid'],
            'control character' => [['passenger_name' => "Ali\x07"], 'passenger_name', 'invalid'],
            'bidi override' => [['origin_location' => "Erbil\u{202E}"], 'origin_location', 'invalid'],
            'invalid utf8' => [['destination_location' => "Duhok\xC3"], 'destination_location', 'invalid'],
            'name too long' => [['passenger_name' => str_repeat('ب', 191)], 'passenger_name', 'too_long'],
            'missing origin' => [['origin_location' => '   '], 'origin_location', 'required'],
            'missing destination' => [['destination_location' => null], 'destination_location', 'required'],
            'same route by case and spacing' => [['destination_location' => 'erbil airport'], 'destination_location', 'same_route'],
            'same route by compatibility form' => [['origin_location' => 'Ｅｒｂｉｌ', 'destination_location' => 'erbil'], 'destination_location', 'same_route'],
            'zero supplier' => [['supplier_id' => '0'], 'supplier_id', 'invalid'],
            'float supplier' => [['supplier_id' => 7.0], 'supplier_id', 'invalid'],
            'supplier overflow' => [['supplier_id' => '9223372036854775808'], 'supplier_id', 'invalid'],
            'euro currency' => [['currency' => 'EUR'], 'currency', 'invalid'],
            'lowercase currency' => [['currency' => 'usd'], 'currency', 'invalid'],
            'date only' => [['trip_datetime' => '2026-11-01'], 'trip_datetime', 'datetime'],
            'seconds' => [['trip_datetime' => '2026-11-01T14:30:00'], 'trip_datetime', 'datetime'],
            'impossible date' => [['trip_datetime' => '2026-02-30T10:00'], 'trip_datetime', 'datetime'],
            'impossible hour' => [['trip_datetime' => '2026-11-01T24:00'], 'trip_datetime', 'datetime'],
            'UTC below database range' => [['trip_datetime' => '1000-01-01T00:00'], 'trip_datetime', 'datetime'],
            'missing trip' => [['trip_datetime' => ''], 'trip_datetime', 'required'],
            'missing reminder' => [['reminder_offset_hours' => null], 'reminder_offset_hours', 'required'],
            'reminder 6' => [['reminder_offset_hours' => '6'], 'reminder_offset_hours', 'reminder_offset'],
            'reminder padded' => [['reminder_offset_hours' => '012'], 'reminder_offset_hours', 'reminder_offset'],
            'reminder float' => [['reminder_offset_hours' => 12.0], 'reminder_offset_hours', 'reminder_offset'],
            'negative sale' => [['total_sale_amount' => '-1'], 'total_sale_amount', 'money'],
            'four decimals' => [['total_cost_amount' => '1.0001'], 'total_cost_amount', 'money'],
            'exponent' => [['total_sale_amount' => '1e3'], 'total_sale_amount', 'money'],
            'float amount' => [['total_sale_amount' => 500.5], 'total_sale_amount', 'money'],
            'leading zero' => [['total_sale_amount' => '01'], 'total_sale_amount', 'money'],
            'sixteen digits' => [['total_sale_amount' => '1000000000000000'], 'total_sale_amount', 'money'],
            'missing cost' => [['total_cost_amount' => null], 'total_cost_amount', 'required'],
            'unconfirmed loss' => [['total_sale_amount' => '400'], 'loss_confirmed', 'loss_confirmation_required'],
            'bad confirmation' => [['loss_confirmed' => 'yes'], 'loss_confirmed', 'invalid'],
            'array notes' => [['notes' => ['x']], 'notes', 'invalid'],
            'notes control' => [['notes' => "ok\x00"], 'notes', 'invalid'],
        ];
    }

    #[DataProvider('forgedFields')]
    public function test_server_owned_and_ticket_only_fields_are_refused(string $field): void
    {
        $this->assertSame([__('reservation_ground.unknown_field')], $this->errors($this->valid([$field => '1']))[$field]);
    }

    public static function forgedFields(): array
    {
        return array_map(fn (string $field): array => [$field], [
            'public_id' => 'public_id', 'creator_user_id' => 'creator_user_id', 'department_id' => 'department_id',
            'profit_amount' => 'profit_amount', 'version' => 'version', 'supplier_name_snapshot' => 'supplier_name_snapshot',
            'trip_at_utc' => 'trip_at_utc', 'pnr' => 'pnr', 'fare_mode' => 'fare_mode', 'adult_count' => 'adult_count',
            'operation_type' => 'operation_type', 'refund_to_customer' => 'refund_to_customer', 'arrival_confirmed' => 'arrival_confirmed',
            'result_amount' => 'result_amount', 'sent_to_finance' => 'sent_to_finance',
        ]);
    }

    public function test_distinct_routes_are_not_merged_by_letter_variants(): void
    {
        $result = (new GroundInput)->normalize($this->valid(['origin_location' => 'أربيل', 'destination_location' => 'اربيل']));
        $this->assertSame(['أربيل', 'اربيل'], [$result['origin_location'], $result['destination_location']]);

        $result = (new GroundInput)->normalize($this->valid(['origin_location' => 'Café', 'destination_location' => 'Cafe']));
        $this->assertSame(['Café', 'Cafe'], [$result['origin_location'], $result['destination_location']]);
    }

    public function test_route_text_uses_its_storage_byte_limit_not_the_passenger_name_length(): void
    {
        $route = str_repeat('ب', 32767).'a';
        $this->assertSame($route, (new GroundInput)->normalize($this->valid(['origin_location' => $route]))['origin_location']);
        $this->assertSame([__('reservation_ground.route_too_long', ['max' => 65535])],
            $this->errors($this->valid(['destination_location' => str_repeat('ب', 32768)]))['destination_location']);
    }

    public function test_amount_bounds_are_exact_and_canonical(): void
    {
        $max = (new GroundInput)->normalize($this->valid(['total_sale_amount' => '999999999999999.999', 'total_cost_amount' => '0']));
        $this->assertSame(['999999999999999.999', '0.000', '999999999999999.999', false], [$max['total_sale_amount'], $max['total_cost_amount'], $max['profit_amount'], $max['is_loss']]);

        $even = (new GroundInput)->normalize($this->valid(['total_sale_amount' => 7, 'total_cost_amount' => '7.000']));
        $this->assertSame(['7.000', '7.000', '0.000', false], [$even['total_sale_amount'], $even['total_cost_amount'], $even['profit_amount'], $even['is_loss']]);
    }

    public function test_confirmed_loss_is_derived_without_negative_amounts(): void
    {
        $result = (new GroundInput)->normalize($this->valid(['total_sale_amount' => '0', 'total_cost_amount' => '999999999999999.999', 'loss_confirmed' => true]));

        $this->assertSame(['-999999999999999.999', true, true], [$result['profit_amount'], $result['is_loss'], $result['loss_confirmed']]);
    }

    public function test_reminder_accepts_only_the_two_offsets_as_integer_or_text(): void
    {
        $this->assertSame(12, (new GroundInput)->normalize($this->valid(['reminder_offset_hours' => 12]))['reminder_offset_hours']);
        $this->assertSame(24, (new GroundInput)->normalize($this->valid(['reminder_offset_hours' => '24']))['reminder_offset_hours']);
    }

    public function test_damascus_time_converts_to_utc_and_refuses_the_spring_gap(): void
    {
        // Damascus has used fixed UTC+3 since 2022, so summer and winter convert alike.
        $this->assertSame('2026-07-01 21:00:00', (new GroundInput)->normalize($this->valid(['trip_datetime' => '2026-07-02T00:00']))['trip_at_utc']);
        $this->assertSame('2020-12-31 22:30:00', (new GroundInput)->normalize($this->valid(['trip_datetime' => '2021-01-01T00:30']))['trip_at_utc']);
        // A nonexistent local time in the historical DST gap is refused instead of rolling forward.
        $this->assertSame([__('reservation_ground.datetime')], $this->errors($this->valid(['trip_datetime' => '2021-03-26T00:30']))['trip_datetime']);
    }

    public function test_notes_are_optional_cleaned_and_bounded_in_utf8_bytes(): void
    {
        $this->assertNull((new GroundInput)->normalize($this->valid(['notes' => " \r\n\t "]))['notes']);
        $this->assertSame("first line\nsecond", (new GroundInput)->normalize($this->valid(['notes' => "  first   line \r\n second\t"]))['notes']);
        $this->assertSame(str_repeat('ب', 32767).'a', (new GroundInput)->normalize($this->valid(['notes' => str_repeat('ب', 32767).'a']))['notes']);
        $this->assertSame([__('reservation_ground.notes_too_long', ['max' => 65535])], $this->errors($this->valid(['notes' => str_repeat('ب', 32768)]))['notes']);
    }

    public function test_all_field_errors_are_reported_together_in_arabic_and_english(): void
    {
        foreach (['ar' => 'هذا الحقل مطلوب.', 'en' => 'This field is required.'] as $locale => $required) {
            app()->setLocale($locale);
            $errors = $this->errors([]);
            // Without a customer type neither name can be judged as required yet.
            $this->assertSame(['payment_status', 'customer_type', 'passenger_name', 'supplier_id', 'currency', 'origin_location', 'destination_location', 'trip_datetime', 'reminder_offset_hours', 'total_sale_amount', 'total_cost_amount'], array_keys($errors));
            $this->assertSame([$required], $errors['passenger_name']);
        }
    }
}
