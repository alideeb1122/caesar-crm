<?php

namespace Tests\Unit;

use App\Visa\VisaRequestInput;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\TestCase;

#[RequiresPhpExtension('intl')]
class VisaRequestInputTest extends TestCase
{
    public static function valid(array $overrides = []): array
    {
        return array_replace([
            'request_mode' => 'visa', 'country_id' => '3', 'visa_type_id' => 5, 'service_id' => '', 'supplier_id' => null,
            'custom_supplier_name' => '', 'transport_from' => '', 'transport_to' => '', 'payment_status' => 'cash_customer',
            // S14-B: a new cash request names its method; 'cash' is valid at every location.
            'cash_location' => 'syria', 'cash_method' => 'cash', 'cash_channel' => '', 'customer_type' => 'regular_customer', 'customer_name' => '  عميل   تجريبي ', 'phone' => '', 'submission_date' => '2026-10-18',
            'currency_code' => 'USD', 'sale_amount' => '100.5', 'cost_amount' => '0', 'initial_notes' => "سطر أول\r\n\r\n  سطر  ثانٍ\t", 'passports' => [' n12 34567 '],
        ], $overrides);
    }

    private function normalize(array $input): array
    {
        return app(VisaRequestInput::class)->normalize($input);
    }

    private function rejected(array $input, string $field): void
    {
        try {
            $this->normalize($input);
            $this->fail("Input for $field must be rejected.");
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors(), json_encode($error->errors(), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_valid_visa_input_is_canonical_and_contains_no_server_owned_values(): void
    {
        $values = $this->normalize(self::valid());

        $this->assertSame(3, $values['country_id']);
        $this->assertSame(5, $values['visa_type_id']);
        $this->assertNull($values['service_id']);
        $this->assertNull($values['custom_supplier_name']);
        $this->assertNull($values['phone']);
        $this->assertSame('عميل تجريبي', $values['customer_name']);
        $this->assertSame("سطر أول\n\nسطر ثانٍ", $values['initial_notes']);
        $this->assertSame(['100.500', '0.000'], [$values['sale_amount'], $values['cost_amount']]);
        $this->assertSame([['passport_number' => 'n12 34567', 'normalized_passport_number' => 'N1234567']], $values['passports']);
        foreach (['status', 'public_id', 'creator_user_id', 'department_id', 'profit_amount', 'preparation_status'] as $serverOwned) {
            $this->assertArrayNotHasKey($serverOwned, $values);
        }
    }

    public function test_service_other_and_supplier_shapes_are_accepted(): void
    {
        $service = $this->normalize(self::valid(['request_mode' => 'service', 'visa_type_id' => '', 'service_id' => '9', 'transport_from' => 'دمشق', 'transport_to' => 'عمان']));
        $this->assertSame([9, null, 'دمشق', 'عمان'], [$service['service_id'], $service['visa_type_id'], $service['transport_from'], $service['transport_to']]);

        $other = $this->normalize(self::valid(['request_mode' => 'other', 'country_id' => '', 'visa_type_id' => null, 'custom_supplier_name' => ' مورد  آخر ']));
        $this->assertSame([null, 'مورد آخر'], [$other['country_id'], $other['custom_supplier_name']]);

        $managed = $this->normalize(self::valid(['supplier_id' => '4', 'phone' => ' +963 11 000 ']));
        $this->assertSame([4, '+963 11 000'], [$managed['supplier_id'], $managed['phone']]);
    }

    public function test_twenty_passports_are_accepted_and_case_or_space_duplicates_are_not(): void
    {
        $twenty = array_map(fn (int $n): string => sprintf('p%07d', $n), range(1, 20));
        $this->assertCount(20, $this->normalize(self::valid(['passports' => $twenty]))['passports']);
        $this->rejected(self::valid(['passports' => [...$twenty, 'P9999999']]), 'passports');
        $this->rejected(self::valid(['passports' => ['ab 123', 'AB123']]), 'passports.1');
    }

    public function test_largest_exact_amount_and_integer_amounts_are_kept_without_float_rounding(): void
    {
        $values = $this->normalize(self::valid(['sale_amount' => '999999999999999.999', 'cost_amount' => 7]));
        $this->assertSame(['999999999999999.999', '7.000'], [$values['sale_amount'], $values['cost_amount']]);
    }

    public function test_no_future_or_past_date_rule_is_invented(): void
    {
        $this->assertSame('2099-12-31', $this->normalize(self::valid(['submission_date' => '2099-12-31']))['submission_date']);
        $this->assertSame('2000-02-29', $this->normalize(self::valid(['submission_date' => '2000-02-29']))['submission_date']);
    }

    public function test_notes_are_bounded_by_text_bytes_not_characters(): void
    {
        $this->assertSame(65535, strlen($this->normalize(self::valid(['initial_notes' => str_repeat('a', 65535)]))['initial_notes']));
        $this->rejected(self::valid(['initial_notes' => str_repeat('ب', 32768)]), 'initial_notes');
    }

    public static function cashDetails(): array
    {
        return [
            'syria cash' => ['syria', 'cash', ''], 'syria sham cash' => ['syria', 'transfer', 'sham_cash'], 'syria hawala' => ['syria', 'transfer', 'hawala'],
            'erbil cash' => ['erbil', 'cash', ''], 'erbil fib' => ['erbil', 'transfer', 'fib'], 'erbil super qi' => ['erbil', 'transfer', 'super_qi'],
            'erbil hawala' => ['erbil', 'transfer', 'hawala'], 'uae cash' => ['uae', 'cash', null], 'uae bank' => ['uae', 'bank', null],
        ];
    }

    #[DataProvider('cashDetails')]
    public function test_every_allowed_cash_detail_is_kept_exactly(string $location, string $method, ?string $channel): void
    {
        $values = $this->normalize(self::valid(['cash_location' => $location, 'cash_method' => $method, 'cash_channel' => $channel]));
        $this->assertSame([$location, $method, $channel ?: null], [$values['cash_location'], $values['cash_method'], $values['cash_channel']]);
        // The matrix and the constant are the same set: nothing outside it is accepted.
        $this->assertArrayHasKey($method, VisaRequestInput::CASH_DETAILS[$location]);
    }

    public static function invalidCashDetails(): array
    {
        return [
            'cash without method' => [['cash_method' => ''], 'cash_method'],
            'cash with missing method key' => [['cash_method' => null], 'cash_method'],
            'transfer without channel' => [['cash_method' => 'transfer'], 'cash_channel'],
            'channel on plain cash' => [['cash_method' => 'cash', 'cash_channel' => 'hawala'], 'cash_channel'],
            'erbil channel in syria' => [['cash_method' => 'transfer', 'cash_channel' => 'fib'], 'cash_channel'],
            'syria channel in erbil' => [['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'sham_cash'], 'cash_channel'],
            'transfer in uae' => [['cash_location' => 'uae', 'cash_method' => 'transfer', 'cash_channel' => 'hawala'], 'cash_method'],
            'bank outside uae' => [['cash_location' => 'erbil', 'cash_method' => 'bank'], 'cash_method'],
            'channel on uae bank' => [['cash_location' => 'uae', 'cash_method' => 'bank', 'cash_channel' => 'hawala'], 'cash_channel'],
            'unknown method' => [['cash_method' => 'card'], 'cash_method'],
            'method case' => [['cash_method' => 'Cash'], 'cash_method'],
            'padded method' => [['cash_method' => 'cash '], 'cash_method'],
            'array method' => [['cash_method' => ['cash']], 'cash_method'],
            'integer channel' => [['cash_method' => 'transfer', 'cash_channel' => 1], 'cash_channel'],
            'unknown channel' => [['cash_method' => 'transfer', 'cash_channel' => 'paypal'], 'cash_channel'],
            'on account with method' => [['payment_status' => 'on_account', 'cash_location' => '', 'cash_method' => 'cash'], 'cash_method'],
            'on account with channel' => [['payment_status' => 'on_account', 'cash_location' => '', 'cash_method' => '', 'cash_channel' => 'hawala'], 'cash_channel'],
            'invalid payment with forged method' => [['payment_status' => 'paid', 'cash_method' => 'wire'], 'cash_method'],
            'invalid location with forged channel' => [['cash_location' => 'amman', 'cash_channel' => 'wire'], 'cash_channel'],
        ];
    }

    #[DataProvider('invalidCashDetails')]
    public function test_invalid_cash_detail_is_rejected_with_its_own_field_error(array $overrides, string $field): void
    {
        $this->rejected(self::valid($overrides), $field);
    }

    public function test_unrecorded_cash_is_allowed_only_when_the_caller_keeps_the_payment_group_untouched(): void
    {
        $input = app(VisaRequestInput::class);
        $legacy = self::valid(['cash_method' => null, 'cash_channel' => null]);
        $values = $input->normalize($legacy, true);
        $this->assertSame(['cash_customer', 'syria', null, null], [$values['payment_status'], $values['cash_location'], $values['cash_method'], $values['cash_channel']]);
        // Without the allowance (new requests, payment edits) the same input needs a method.
        $this->rejected($legacy, 'cash_method');
        // A submitted method or channel is still judged in full under the allowance.
        foreach ([[['cash_method' => 'transfer'], 'cash_channel'], [['cash_method' => 'bank'], 'cash_method'], [['cash_channel' => 'hawala'], 'cash_method']] as [$given, $field]) {
            try {
                $input->normalize(array_replace($legacy, $given), true);
                $this->fail('A partial cash detail must be rejected.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey($field, $error->errors());
            }
        }
        // The allowance never permits a method on account.
        try {
            $input->normalize(self::valid(['payment_status' => 'on_account', 'cash_location' => '', 'cash_method' => 'cash']), true);
            $this->fail('On account takes no cash detail.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('cash_method', $error->errors());
        }
    }

    public function test_payment_and_customer_type_are_independent_and_cash_location_follows_cash_only(): void
    {
        foreach (VisaRequestInput::CUSTOMER_TYPES as $type) {
            foreach (VisaRequestInput::CASH_LOCATIONS as $location) {
                $cash = $this->normalize(self::valid(['customer_type' => $type, 'cash_location' => $location]));
                $this->assertSame(['cash_customer', $location, $type], [$cash['payment_status'], $cash['cash_location'], $cash['customer_type']]);
            }
            foreach (['', null] as $absent) {
                $account = $this->normalize(self::valid(['payment_status' => 'on_account', 'customer_type' => $type, 'cash_location' => $absent, 'cash_method' => $absent]));
                $this->assertSame(['on_account', null, $type], [$account['payment_status'], $account['cash_location'], $account['customer_type']]);
            }
            $missing = self::valid(['payment_status' => 'on_account', 'customer_type' => $type]);
            unset($missing['cash_location'], $missing['cash_method'], $missing['cash_channel']);
            $this->assertArrayHasKey('cash_location', $this->normalize($missing));
            $this->assertNull($this->normalize($missing)['cash_location']);
        }
    }

    public static function invalidInputs(): array
    {
        return [
            'legacy installment not offered for new requests' => [['payment_status' => 'installment'], 'payment_status'],
            'legacy agent representative not offered for new requests' => [['customer_type' => 'agent_representative'], 'customer_type'],
            'payment case' => [['payment_status' => 'On_account'], 'payment_status'],
            'padded on account' => [['payment_status' => 'on_account '], 'payment_status'],
            'array payment' => [['payment_status' => ['cash_customer']], 'payment_status'],
            'customer type case' => [['customer_type' => 'Agency'], 'customer_type'],
            'padded agency' => [['customer_type' => ' agency'], 'customer_type'],
            'cash without location' => [['cash_location' => ''], 'cash_location'],
            'cash with null location' => [['cash_location' => null], 'cash_location'],
            'unknown cash location' => [['cash_location' => 'amman'], 'cash_location'],
            'cash location case' => [['cash_location' => 'Syria'], 'cash_location'],
            'padded cash location' => [['cash_location' => 'uae '], 'cash_location'],
            'array cash location' => [['cash_location' => ['erbil']], 'cash_location'],
            'integer cash location' => [['cash_location' => 1], 'cash_location'],
            'on account with location' => [['payment_status' => 'on_account', 'cash_location' => 'erbil'], 'cash_location'],
            'on account with forged location' => [['payment_status' => 'on_account', 'cash_location' => 'nowhere'], 'cash_location'],
            'invalid payment with forged location' => [['payment_status' => 'paid', 'cash_location' => 'nowhere'], 'cash_location'],
            'client status' => [['status' => 'issued'], 'status'],
            'client public id' => [['public_id' => 'VIS-000001'], 'public_id'],
            'client profit' => [['profit_amount' => '1'], 'profit_amount'],
            'client snapshot' => [['country_name_ar_snapshot' => 'دولة'], 'country_name_ar_snapshot'],
            'client actor' => [['creator_user_id' => 1], 'creator_user_id'],
            'missing mode' => [['request_mode' => ''], 'request_mode'],
            'unknown mode' => [['request_mode' => 'transport'], 'request_mode'],
            'mode case' => [['request_mode' => 'Visa'], 'request_mode'],
            'visa without type' => [['visa_type_id' => ''], 'visa_type_id'],
            'visa without country' => [['country_id' => null], 'country_id'],
            'visa with service' => [['service_id' => '2'], 'service_id'],
            'service with type' => [['request_mode' => 'service', 'service_id' => '2'], 'visa_type_id'],
            'service without service' => [['request_mode' => 'service', 'visa_type_id' => ''], 'service_id'],
            'other with service' => [['request_mode' => 'other', 'visa_type_id' => '', 'service_id' => '1'], 'service_id'],
            'zero id' => [['country_id' => '0'], 'country_id'],
            'signed id' => [['country_id' => '+3'], 'country_id'],
            'float id' => [['country_id' => 3.0], 'country_id'],
            'id over integer range' => [['country_id' => '9223372036854775808'], 'country_id'],
            'managed and custom supplier' => [['supplier_id' => '4', 'custom_supplier_name' => 'آخر'], 'custom_supplier_name'],
            'padded payment' => [['payment_status' => 'installment '], 'payment_status'],
            'unknown customer type' => [['customer_type' => 'vip'], 'customer_type'],
            'lowercase currency' => [['currency_code' => 'usd'], 'currency_code'],
            'padded currency' => [['currency_code' => 'USD '], 'currency_code'],
            'unsupported currency' => [['currency_code' => 'EUR'], 'currency_code'],
            'blank customer' => [['customer_name' => " \u{00A0} "], 'customer_name'],
            'customer over 200' => [['customer_name' => str_repeat('ع', 201)], 'customer_name'],
            'control character' => [['customer_name' => "عميل\u{0007}"], 'customer_name'],
            'bidi override' => [['customer_name' => "عميل\u{202E}"], 'customer_name'],
            'newline in one-line text' => [['phone' => "011\n222"], 'phone'],
            'invalid utf8' => [['customer_name' => "\xC3\x28"], 'customer_name'],
            'array text' => [['customer_name' => ['a']], 'customer_name'],
            'phone over 40' => [['phone' => str_repeat('1', 41)], 'phone'],
            'route endpoint over 120' => [['transport_from' => str_repeat('a', 121)], 'transport_from'],
            'blank notes' => [['initial_notes' => "\n \n"], 'initial_notes'],
            'missing date' => [['submission_date' => ''], 'submission_date'],
            'impossible date' => [['submission_date' => '2026-02-30'], 'submission_date'],
            'loose date' => [['submission_date' => '2026-1-05'], 'submission_date'],
            'date with time' => [['submission_date' => '2026-10-18 10:00'], 'submission_date'],
            'negative amount' => [['sale_amount' => '-1'], 'sale_amount'],
            'float amount' => [['sale_amount' => 10.5], 'sale_amount'],
            'four decimals' => [['cost_amount' => '1.0001'], 'cost_amount'],
            'sixteen integer digits' => [['sale_amount' => '1000000000000000'], 'sale_amount'],
            'leading zero amount' => [['sale_amount' => '01'], 'sale_amount'],
            'exponent amount' => [['sale_amount' => '1e3'], 'sale_amount'],
            'comma amount' => [['sale_amount' => '1,5'], 'sale_amount'],
            'no passports' => [['passports' => []], 'passports'],
            'passports object' => [['passports' => ['a' => 'N1']], 'passports'],
            'passport punctuation' => [['passports' => ['N-123']], 'passports.0'],
            'arabic digits passport' => [['passports' => ['N١٢٣']], 'passports.0'],
            'blank passport' => [['passports' => ['  ']], 'passports.0'],
            'passport over 80' => [['passports' => [str_repeat('A', 81)]], 'passports.0'],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_input_is_rejected_with_a_field_error(array $overrides, string $field): void
    {
        $this->rejected(self::valid($overrides), $field);
    }
}
