<?php

namespace Tests\Unit;

use App\Reservations\TicketInput;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Synthetic direct-Blade rendering of x-reservation-ticket-finance (S-04-U1). Markup evidence only: the live preview is
 * covered by tests/js/reservation-ticket-finance.test.cjs and the authoritative rules by TicketInputTest.
 */
class TicketFinanceViewTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function finance(mixed $values = [], array $errors = [], string $locale = 'en', int $times = 1): string
    {
        app()->setLocale($locale);
        $bag = new ViewErrorBag;
        $bag->put('default', new MessageBag($errors));
        view()->share('errors', $bag);

        return Blade::render(str_repeat('<x-reservation-ticket-finance :values="$values" />', $times), ['values' => $values]);
    }

    /** @return array<string, string> option value => visible label of one select */
    private function choices(string $html, string $name): array
    {
        preg_match('/<select[^>]*name="'.$name.'"[^>]*>(.*?)<\/select>/s', $html, $select);
        preg_match_all('/<option value="([^"]*)"[^>]*>([^<]*)<\/option>/', $select[1], $options);

        return array_combine($options[1], array_map('trim', $options[2]));
    }

    #[DataProvider('locales')]
    public function test_operation_types_keep_the_existing_ticket_form_order_and_english_labels(string $locale): void
    {
        $options = $this->choices($this->finance([], [], $locale), 'operation_type');

        $this->assertSame(['', 'issued', 'change', 'full_refund', 'partial_refund', 'split'], array_keys($options));
        $english = ['issued' => 'Issued', 'change' => 'Change', 'full_refund' => 'Full Refund', 'partial_refund' => 'Partial Refund', 'split' => 'Split'];
        foreach ($english as $value => $label) {
            $locale === 'en'
                ? $this->assertSame($label, $options[$value])
                : $this->assertStringContainsString('('.$label.')', $options[$value], 'Arabic keeps the source English label.');
        }
        if ($locale === 'ar') {
            $this->assertSame('إصدار (Issued)', $options['issued']);
            $this->assertSame('استرداد جزئي (Partial Refund)', $options['partial_refund']);
        }
        $this->assertSame(['', ...TicketInput::CURRENCIES], array_keys($this->choices($this->finance([], [], $locale), 'currency')));
        $this->assertSame(['', 'total_only', 'per_category'], array_keys($this->choices($this->finance([], [], $locale), 'fare_mode')));
    }

    #[DataProvider('locales')]
    public function test_every_control_is_labelled_uniquely_and_errors_are_linked_to_their_field(string $locale): void
    {
        $fields = ['operation_type', 'currency', 'adult_count', 'total_cost_amount', 'child_unit_sale_amount', 'refund_from_supplier', 'loss_confirmed', 'fares'];
        $html = $this->finance([], array_fill_keys($fields, ['Message for <field>']), $locale);

        preg_match_all('/\sid="([^"]+)"/', $html, $ids);
        $this->assertSame(array_unique($ids[1]), $ids[1], 'No duplicate IDs inside the component.');
        preg_match_all('/<(?:input|select)\b[^>]*>/', $html, $controls);
        $this->assertCount(17, $controls[0]);
        foreach ($controls[0] as $control) {
            preg_match('/\sid="(ticket-[a-z-]+)"/', $control, $id);
            $this->assertNotEmpty($id, $control);
            $this->assertStringContainsString('for="'.$id[1].'"', $html, $control);
            preg_match('/aria-describedby="([^"]*)"/', $control, $described);
            foreach (array_filter(explode(' ', $described[1] ?? '')) as $reference) {
                $this->assertContains($reference, $ids[1], $control);
            }
        }
        foreach (array_diff($fields, ['fares']) as $field) {
            $id = 'ticket-'.str_replace('_', '-', $field);
            $this->assertMatchesRegularExpression('/<(?:input|select)[^>]*id="'.$id.'"[^>]*aria-invalid="true"/', $html, $field);
            $this->assertMatchesRegularExpression('/<(?:input|select)[^>]*id="'.$id.'"[^>]*aria-describedby="[^"]*\b'.$id.'-error\b/', $html, $field);
            $this->assertStringContainsString('id="'.$id.'-error">Message for &lt;field&gt;</div>', $html);
        }
        $this->assertMatchesRegularExpression('/<output[^>]*id="ticket-finance-result"[^>]*aria-describedby="[^"]*ticket-fares-error"/', $html);
        $this->assertStringNotContainsString('aria-invalid', $this->finance([], [], $locale), 'No field is invalid without errors.');
        $this->assertStringContainsString(__('reservation_ticket.money_help'), $html);
        $this->assertStringContainsString('inputmode="decimal"', $html);
        $this->assertStringNotContainsString('type="number"', $html, 'Amounts stay text so no float rounding is involved.');
    }

    public function test_it_is_not_a_form_and_posts_no_computed_or_unknown_fields(): void
    {
        $html = $this->finance(['loss_confirmed' => '1']);

        foreach (['<form', '<button', 'type="submit"', 'action=', 'fetch(', 'supplier_id'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        preg_match_all('/\sname="([^"]+)"/', $html, $names);
        $this->assertSame([], array_diff($names[1], TicketInput::FIELDS), 'Every name is a TicketInput field.');
        foreach (['profit_amount', 'is_loss', 'lines', 'line_sale_amount'] as $computed) {
            $this->assertNotContains($computed, $names[1]);
        }
        $this->assertSame(1, substr_count($this->finance([], [], 'en', 2), 'js/reservation-ticket-finance.js'), 'The script is loaded once.');
    }

    public function test_hostile_and_malformed_old_values_are_escaped_or_rendered_blank(): void
    {
        $values = [
            'total_sale_amount' => '"><script>alert(1)</script>', 'total_cost_amount' => ['nested'], 'adult_count' => 7,
            'operation_type' => ['issued'], 'currency' => '<b>USD</b>', 'fare_mode' => 1.5, 'loss_confirmed' => ['1'],
        ];
        $html = $this->finance($values);

        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('value="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"', $html);
        $this->assertMatchesRegularExpression('/name="total_cost_amount"\s+value=""/', $html);
        $this->assertMatchesRegularExpression('/name="adult_count"\s+value="7"/', $html);
        $this->assertStringNotContainsString('selected', $html);
        $this->assertDoesNotMatchRegularExpression('/name="loss_confirmed"[^>]*checked/', $html);
        $this->assertStringContainsString('name="operation_type"', $this->finance('not an array'));
    }

    /** S-08-A: the create form's 1/0/0 start comes from TicketController; the component renders given counts exactly, never a default. */
    public function test_passenger_counts_render_exactly_what_was_given_including_zero_and_empty(): void
    {
        $count = fn (string $html, string $field): string => preg_match('/name="'.$field.'"\s+value="([^"]*)"/', $html, $match) === 1 ? $match[1] : 'missing';
        foreach ([
            'new form' => [['adult_count' => '1', 'child_count' => '0', 'infant_count' => '0'], ['1', '0', '0']],
            'returned zero and empty' => [['adult_count' => '0', 'child_count' => '', 'infant_count' => '3'], ['0', '', '3']],
            'stored correction' => [['adult_count' => '4', 'child_count' => '2', 'infant_count' => '1'], ['4', '2', '1']],
            'nothing given' => [[], ['', '', '']],
        ] as $case => [$values, $expected]) {
            $html = $this->finance($values);
            $this->assertSame($expected, [$count($html, 'adult_count'), $count($html, 'child_count'), $count($html, 'infant_count')], $case);
        }
    }

    #[DataProvider('locales')]
    public function test_without_javascript_every_branch_and_the_confirmation_stay_reachable(string $locale): void
    {
        $html = $this->finance(['operation_type' => 'issued', 'fare_mode' => 'per_category', 'loss_confirmed' => '1'], ['loss_confirmed' => ['Confirm.']], $locale);

        foreach (['data-ticket-branch="ordinary"', 'data-ticket-branch="refund"', 'data-ticket-fare-branch="total_only"', 'data-ticket-fare-branch="per_category"', 'data-ticket-category="infant"', 'data-ticket-confirmation'] as $branch) {
            $this->assertMatchesRegularExpression('/<(?:fieldset|div)[^>]*'.preg_quote($branch, '/').'[^>]*>/', $html, $branch);
            preg_match('/<(?:fieldset|div)[^>]*'.preg_quote($branch, '/').'[^>]*>/', $html, $tag);
            $this->assertDoesNotMatchRegularExpression('/\s(?:hidden|disabled)[\s>=]/', $tag[0], $branch);
        }
        preg_match_all('/<(?:input|select)\b[^>]*>/', $html, $controls);
        foreach ($controls[0] as $control) {
            $this->assertDoesNotMatchRegularExpression('/\s(?:hidden|disabled|readonly)[\s>=]/', $control);
        }
        $this->assertMatchesRegularExpression('/name="loss_confirmed" value="1"\s+checked/', $html);
        $this->assertStringContainsString('<option value="issued" selected>', $html);
        $this->assertStringContainsString(e(__('reservation_ticket.server_note')), $html);
    }
}
