<?php

namespace Tests\Unit;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** TKT-PDF-INTAKE screens: the optional reader on the create form only, and the booking reference beside the PNR. */
class TicketPdfIntakeViewTest extends TestCase
{
    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    private function shell(string $locale, string $role = 'employee'): array
    {
        app()->setLocale($locale);
        view()->share('errors', (new ViewErrorBag)->put('default', new MessageBag));

        return [
            'user' => (object) ['id' => 1, 'display_name_ar' => 'موظف', 'display_name_en' => 'Clerk', 'account_code' => 'EMP-1'],
            'department' => (object) ['code' => 'RESERVATIONS', 'status' => 'active', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'asOwner' => false,
            'ticketRoutes' => 'staff.reservation-tickets.', 'errors' => (new ViewErrorBag)->put('default', new MessageBag),
        ];
    }

    private function form(string $locale, ?object $ticket = null, array $old = []): string
    {
        return view('reservations.tickets.create', $this->shell($locale, $ticket ? 'department_head' : 'employee') + [
            'chosen' => null, 'options' => null, 'searchError' => null, 'q' => '', 'old' => $old, 'key' => str_repeat('a', 32), 'notice' => null,
            'outcome' => null, 'keyProblem' => false, 'ticket' => $ticket, 'failed' => false, 'reason' => '', 'removed' => [], 'expectedVersion' => '1',
        ])->render();
    }

    #[DataProvider('locales')]
    public function test_create_form_offers_the_hidden_reader_outside_the_ticket_form_and_an_optional_booking_reference(string $locale): void
    {
        $html = $this->form($locale, null, ['pnr' => 'AB12CD', 'booking_reference' => '774412']);

        $this->assertMatchesRegularExpression('/<section class="card mb-6" aria-labelledby="ticket-pdf-title" data-ticket-pdf hidden/', $html);
        $reader = strpos($html, 'id="ticket-pdf-reader"');
        $ticketForm = strpos($html, 'id="ticket-form"');
        $this->assertNotFalse($reader);
        // The reader's own form closes before the ticket form opens, so the PDF is never posted with the ticket.
        $this->assertLessThan($ticketForm, strpos($html, '</form>', $reader));
        $this->assertStringContainsString('action="'.route('staff.reservation-tickets.pdf-read', ['lang' => $locale]).'"', $html);
        $this->assertSame(1, substr_count($html, 'name="pdf"'));
        $this->assertStringContainsString('js/reservation-ticket-pdf.js', $html);
        $this->assertStringContainsString(e(__('reservation_ticket_pdf.help')), $html);

        $this->assertMatchesRegularExpression('/id="ticket-booking-reference" name="booking_reference" value="774412" maxlength="50" dir="ltr" autocomplete="off"\s+aria-describedby="ticket-booking-reference-help"\s*>/', $html);
        $this->assertStringContainsString(e(__('reservation_ticket_ui.booking_reference_help')), $html);
        $this->assertMatchesRegularExpression('/id="ticket-pnr" name="pnr" value="AB12CD" maxlength="50" required/', $html);
    }

    public function test_reader_strings_exist_in_both_languages_in_the_same_order(): void
    {
        $keys = fn (array $lines): array => array_merge(...array_map(fn (string $key, mixed $value): array => is_array($value)
            ? array_map(fn (string $child): string => $key.'.'.$child, array_keys($value)) : [$key], array_keys($lines), $lines));
        $this->assertSame($keys(require lang_path('en/reservation_ticket_pdf.php')), $keys(require lang_path('ar/reservation_ticket_pdf.php')));
    }

    public function test_the_head_correction_form_keeps_the_booking_reference_but_has_no_reader(): void
    {
        $ticket = (object) ['public_id' => 'TKT-2026-000007', 'attachments' => []];
        $html = $this->form('en', $ticket, ['booking_reference' => '774412']);

        $this->assertStringContainsString('name="booking_reference" value="774412"', $html);
        $this->assertStringNotContainsString('data-ticket-pdf', $html);
        $this->assertStringNotContainsString('reservation-ticket-pdf.js', $html);
        $this->assertStringNotContainsString('name="pdf"', $html);
    }

    #[DataProvider('locales')]
    public function test_detail_and_list_show_the_booking_reference_separately_from_the_pnr(string $locale): void
    {
        $row = fn (?string $reference): object => (object) ['public_id' => 'TKT-2026-00000'.($reference === null ? '1' : '2'), 'operation_type' => 'issued',
            'customer_name' => 'زبون', 'agent_rep_name' => null, 'passenger_name' => 'راكب', 'pnr' => 'AB12CD', 'booking_reference' => $reference,
            'flight_at_utc' => '2026-11-01 11:30:00', 'creator_name_ar' => 'منشئ', 'creator_name_en' => null];
        $items = new LengthAwarePaginator([$row('774412'), $row(null), (object) array_diff_key((array) $row(null), ['booking_reference' => true])], 3, 25, 1);
        $list = view('reservations.tickets.index', $this->shell($locale) + ['items' => $items, 'q' => '774412', 'operation' => null, 'corrections' => false])->render();
        $label = e(__('reservation_ticket_ui.columns.booking_reference'));
        $this->assertSame(1, substr_count($list, $label.': <span dir="ltr" class="ticket-ltr">774412</span>'));
        $this->assertSame(3, substr_count($list, '<span dir="ltr" class="ticket-ltr">AB12CD</span>'));
        $this->assertStringContainsString(e(__('reservation_ticket_ui.search_label')), $list);

        // A saved reference is shown as recorded; tickets saved without one show the usual dash.
        foreach ([['774412', '<span dir="ltr" class="ticket-ltr">774412</span></dd>'], [null, e(__('reservation_ticket_ui.none')).'</dd>']] as [$reference, $shown]) {
            $html = view('reservations.tickets.show', $this->shell($locale) + ['history' => null, 'ticket' => (object) [
                'public_id' => 'TKT-2026-000007', 'operation_type' => 'issued', 'result_amount' => '10.000', 'is_loss' => false, 'currency' => 'USD',
                'creator_name_ar' => 'منشئ', 'creator_name_en' => null, 'finance' => null, 'supplier_name_snapshot' => 'مورد', 'pnr' => 'AB12CD',
                'booking_reference' => $reference, 'flight_local' => '2026-11-01 14:30', 'created_at' => '2026-10-28 09:00:00.000000', 'passenger_name' => 'راكب',
                'customer_type' => 'cash_customer', 'customer_name' => 'زبون', 'agent_rep_name' => null, 'payment_status' => 'installment', 'cash_location' => null,
                'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000',
                'total_sale_amount' => '110.000', 'total_cost_amount' => '100.000', 'fare_mode' => 'total_only', 'lines' => [], 'notes' => null,
                'unscanned_test_mode' => false, 'attachments' => [],
            ]])->render();
            $this->assertStringContainsString('<dt>'.e(__('reservation_ticket_ui.fields.booking_reference')).'</dt><dd>'.$shown, $html);
        }
    }
}
