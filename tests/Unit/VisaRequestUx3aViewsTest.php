<?php

namespace Tests\Unit;

use App\Visa\VisaRequestInput;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * V-UX3a synthetic direct-Blade rendering: detail grouping and bidi isolation, explicit loss wording, required supplier escape,
 * transport discoverability and route rows in entry correction. Markup contracts only, not browser or authorization evidence.
 */
class VisaRequestUx3aViewsTest extends TestCase
{
    private const XSS = '<script>alert("x")</script>';

    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function shell(string $locale): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'account_code' => 'S-000123'],
            'department' => (object) ['code' => 'VISA', 'status' => 'active', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa department'],
            'role' => 'employee', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'errors' => new ViewErrorBag, 'catalogLanguageUrl' => '/x',
        ];
    }

    private function record(array $overrides = []): object
    {
        return (object) ($overrides + [
            'public_id' => 'VIS-000001', 'request_mode' => 'visa', 'country_name_ar_snapshot' => 'الأردن', 'country_name_en_snapshot' => 'Jordan',
            'visa_type_name_ar_snapshot' => 'سياحية', 'visa_type_name_en_snapshot' => 'Tourist', 'service_name_ar_snapshot' => null, 'service_name_en_snapshot' => null,
            'supplier_name_ar_snapshot' => null, 'supplier_name_en_snapshot' => null, 'custom_supplier_name' => 'مورد خارجي '.self::XSS, 'requires_transport_route_snapshot' => 0,
            'transport_from' => null, 'transport_to' => null, 'payment_status' => 'on_account', 'cash_location' => null, 'customer_type' => 'regular_customer',
            'customer_name' => 'عميل تجريبي Test-Customer-With-A-Very-Long-Name', 'phone' => '+963 11 000', 'submission_date' => '2026-10-18', 'currency_code' => 'USD',
            'sale_amount' => '10.000', 'cost_amount' => '25.500', 'initial_notes' => 'n', 'status' => 'submitted', 'preparation_status' => 'preparing',
            'created_at' => '2026-10-18 08:00:00', 'travelers' => ['N1'], 'attachments' => [], 'transitions' => [],
            'creator_name_ar' => 'موظف', 'creator_name_en' => 'Employee',
        ]);
    }

    #[DataProvider('locales')]
    public function test_detail_groups_values_isolates_numbers_and_states_a_loss_with_its_currency(string $locale): void
    {
        $html = view('visa.requests.show', $this->shell($locale) + ['item' => $this->record()])->render();
        foreach (['request', 'customer', 'financial', 'notes'] as $group) {
            $this->assertStringContainsString(e(__('visa_request_ui.detail_groups.'.$group)), $html);
        }
        $this->assertSame(3, substr_count($html, 'class="visa-request-facts"'));
        $this->assertStringContainsString('<bdi dir="ltr">10.000 USD</bdi>', $html);
        $this->assertStringContainsString('<bdi dir="ltr">25.500 USD</bdi>', $html);
        $this->assertStringContainsString('<bdi dir="ltr">-15.500 USD</bdi>', $html, 'Exact signed profit with currency.');
        $this->assertMatchesRegularExpression('/<dd\s+class="text-danger"\s+data-record-profit>/', $html);
        $loss = str_replace(e(':amount'), '<bdi dir="ltr">15.500 USD</bdi>', e(__('visa_request_ui.loss_warning_detail')));
        $this->assertStringContainsString($loss, $html);
        $this->assertStringContainsString('<bdi dir="ltr">+963 11 000</bdi>', $html);
        $this->assertStringContainsString('<bdi dir="ltr">2026-10-18</bdi>', $html);
        $this->assertStringNotContainsString(self::XSS, $html);
        $this->assertStringContainsString('<bdi dir="auto">'.e('مورد خارجي '.self::XSS).'</bdi>', $html);
        $this->assertStringNotContainsString('<dt><i class="ti tabler-bus"', $html, 'No route rows for a request whose service has no route.');
    }

    #[DataProvider('locales')]
    public function test_head_details_share_the_record_with_creator_profit_and_no_loss_text(string $locale): void
    {
        $this->shell($locale);
        $html = view('visa.reviews._details', ['locale' => $locale, 'item' => $this->record([
            'cost_amount' => '5.000', 'request_mode' => 'service', 'requires_transport_route_snapshot' => 1, 'transport_from' => 'أربيل', 'transport_to' => 'Amman Airport',
        ])])->render();
        $this->assertStringContainsString($locale === 'ar' ? 'موظف' : 'Employee', $html);
        $this->assertStringContainsString('<bdi dir="ltr">5.000 USD</bdi>', $html);
        $this->assertStringNotContainsString('text-danger', $html);
        $this->assertStringContainsString('<bdi dir="auto">Amman Airport</bdi>', $html);
        $this->assertSame(2, substr_count($html, '<dt><i class="ti tabler-bus"'));
    }

    #[DataProvider('locales')]
    public function test_create_form_requires_the_other_supplier_name_explains_transport_and_prepares_the_loss_warning(string $locale): void
    {
        $html = view('visa.requests.form', array_replace($this->shell($locale), [
            'state' => ['mode' => 'visa', 'ids' => ['country' => 3, 'type' => null, 'service' => null, 'supplier' => null], 'picker' => null, 'q' => null, 'lang' => $locale],
            'chosen' => ['country' => (object) ['id' => 3, 'name_ar' => 'الأردن', 'name_en' => 'Jordan', 'status' => 'active'], 'type' => null, 'service' => null, 'supplier' => null],
            'key' => 'k'.str_repeat('a', 31), 'hidden' => ['request_mode' => 'visa', 'country_id' => '3'], 'old' => [], 'outcome' => null, 'keyProblem' => false,
            'failed' => false, 'route' => false, 'notices' => [], 'options' => null, 'searchError' => null,
            'link' => fn (array $changes = []): string => '/staff/visa/requests/create?'.http_build_query($changes), 'newUrl' => '/staff/visa/requests/create',
            'errors' => (new ViewErrorBag)->put('default', new MessageBag),
        ]))->render();
        $this->assertMatchesRegularExpression('/name="custom_supplier_name" value="" maxlength="120"\s+required\s/', $html);
        $this->assertStringContainsString(e(__('visa_request_ui.supplier_or_other')), $html);
        $this->assertStringContainsString(e(__('visa_request_ui.transport_help')), $html);
        $this->assertStringContainsString('data-template="'.e(__('visa_request_ui.loss_warning')).'"', $html);
        $this->assertStringContainsString('data-profit>—</output>', $html);
        $this->assertStringContainsString('js/visa-request-profit.js?v=', $html);
        $this->assertStringContainsString('&quot;route&quot;:', $html, 'The in-place service list can mark route services.');
        $this->assertDoesNotMatchRegularExpression('/name="profit/', $html);
    }

    private function correction(string $locale, array $selected, array $base): string
    {
        $round = (object) ['id' => 7, 'round_number' => 1, 'state' => 'awaiting_employee', 'base_version' => 1, 'return_reason' => 'سبب',
            'returned_at' => '2026-10-21 10:00:00.000000', 'resubmitted_at' => null, 'claimed_at' => null, 'claimed_by_me' => false, 'decided_at' => null,
            'decision_reason' => null, 'returned_name_ar' => 'رئيس', 'returned_name_en' => 'Head', 'claimed_name_ar' => null, 'claimed_name_en' => null,
            'decided_name_ar' => null, 'decided_name_en' => null,
            'fields' => array_map(fn (string $key): object => (object) ['key' => $key, 'note' => null, 'before' => $base[$key], 'proposed_given' => false, 'proposed' => null], $selected)];
        $item = (object) ['public_id' => 'VIS-000001', 'status' => 'submitted', 'current_version' => 1, 'rounds' => [$round], 'round' => $round, 'base' => $base,
            'unsupported' => false, 'base_names' => ['country_id' => ['الأردن', 'Jordan', false], 'visa_type_id' => null, 'service_id' => ['نقل', null, false], 'supplier_id' => null],
            'route_snapshot' => $base['transport_from'] !== null];

        return view('visa.requests.correction', $this->shell($locale) + [
            'item' => $item, 'values' => array_map(fn ($value) => is_array($value) ? implode("\n", $value) : (string) $value, array_intersect_key($base, array_flip($selected))),
            'picker' => null, 'outcome' => null, 'key' => str_repeat('k', 32), 'expected_round' => '1', 'expected_version' => '1',
            'chosen' => ['country' => null, 'type' => null, 'service' => null, 'supplier' => null], 'errors' => new ViewErrorBag,
        ])->render();
    }

    private function base(array $overrides = []): array
    {
        return array_replace(array_fill_keys(VisaRequestInput::FIELDS, null), ['request_mode' => 'service', 'country_id' => 3, 'service_id' => 9,
            'custom_supplier_name' => 'مورد', 'payment_status' => 'on_account', 'customer_type' => 'agency', 'customer_name' => 'وكالة', 'currency_code' => 'IQD',
            'sale_amount' => '10.000', 'cost_amount' => '4.000', 'submission_date' => '2026-10-18', 'initial_notes' => 'n', 'passports' => ['N1']], $overrides);
    }

    #[DataProvider('locales')]
    public function test_correction_hides_empty_route_rows_explains_a_route_change_and_previews_profit_from_context(string $locale): void
    {
        $html = $this->correction($locale, ['service_id', 'cost_amount'], $this->base());
        foreach (['transport_from', 'transport_to'] as $field) {
            $this->assertStringNotContainsString('<dt>'.e(__('visa_request_ui.fields.'.$field)).'</dt>', $html, 'No empty route row for an unrelated request.');
            $this->assertStringNotContainsString('name="values['.$field.']"', $html, 'Unselected route fields never become editable.');
        }
        $this->assertSame(2, preg_match_all('/name="values\[/', $html), 'Only the head-selected fields are posted.');
        $this->assertStringContainsString(e(__('visa_review_ui.route_not_returned')), $html);
        $this->assertMatchesRegularExpression('/data-profit-block\s+data-fixed-sale-amount="10.000"\s+data-fixed-currency-code="IQD"\s*>/', $html);
        $this->assertStringContainsString('js/visa-request-profit.js?v=', $html);
        $this->assertStringNotContainsString('visa-request-form.js', $html);
    }

    #[DataProvider('locales')]
    public function test_correction_of_an_unrelated_field_keeps_the_recorded_route_read_only_without_a_note(string $locale): void
    {
        $html = $this->correction($locale, ['customer_name'], $this->base(['transport_from' => 'أربيل', 'transport_to' => 'Amman']));
        foreach (['transport_from', 'transport_to'] as $field) {
            $this->assertStringContainsString('<dt>'.e(__('visa_request_ui.fields.'.$field)).'</dt>', $html);
            $this->assertStringNotContainsString('name="values['.$field.']"', $html);
        }
        $this->assertStringNotContainsString(e(__('visa_review_ui.route_not_returned')), $html);
        $this->assertStringNotContainsString('data-profit-block', $html, 'No profit preview when no amount is editable.');
    }
}
