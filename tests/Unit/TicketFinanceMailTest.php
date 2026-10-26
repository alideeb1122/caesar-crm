<?php

namespace Tests\Unit;

use App\Finance\FinanceMessage;
use RuntimeException;
use Tests\TestCase;

/** The air ticket creation notice (D-091) is built only from its frozen payload, with no approval and honest file readiness. */
class TicketFinanceMailTest extends TestCase
{
    private function payload(array $record = [], array $overrides = []): array
    {
        return array_replace([
            'module' => 'air_ticket', 'public_id' => 'TKT-2026-000007', 'event_type' => 'request', 'record_version' => 1, 'department_id' => 4,
            'creator_user_id' => 9, 'created_at' => '2026-10-26 07:00:00.000000',
            'record' => array_replace([
                'operation_type' => 'issued', 'passenger_name' => 'مسافر <b>أول</b>', 'pnr' => 'AB12CD', 'customer_type' => 'cash_customer',
                'customer_name' => 'عميل', 'agent_rep_name' => null, 'supplier_name_snapshot' => 'مورد', 'supplier_name_ar_snapshot' => 'مورد',
                'supplier_name_en_snapshot' => 'Supplier EN', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil',
                'flight_at_utc' => '2026-11-01 10:00:00.000000', 'flight_at_local' => '2026-11-01 13:00', 'currency_code' => 'USD',
                'adult_count' => 2, 'child_count' => 1, 'infant_count' => 0, 'fare_mode' => 'per_category',
                'sale_amount' => '250.000', 'cost_amount' => '260.500', 'refund_from_supplier' => '0.000', 'refund_to_customer' => '0.000',
                'result_amount' => '-10.500', 'notes' => null,
                'fare_lines' => [
                    ['passenger_category' => 'adult', 'passenger_count_snapshot' => 2, 'unit_sale_amount' => '100.000', 'unit_cost_amount' => '105.000',
                        'line_sale_amount' => '200.000', 'line_cost_amount' => '210.000'],
                    ['passenger_category' => 'child', 'passenger_count_snapshot' => 1, 'unit_sale_amount' => '50.000', 'unit_cost_amount' => '50.500',
                        'line_sale_amount' => '50.000', 'line_cost_amount' => '50.500'],
                ],
            ], $record),
            'files' => [['id' => 3, 'name' => 'ticket.pdf', 'sha256' => str_repeat('a', 64)]],
            'display' => ['creator' => ['ar' => 'موظف الحجز', 'en' => 'Booking Clerk'], 'approver' => ['ar' => 'موظف الحجز', 'en' => 'Booking Clerk'],
                'department' => ['ar' => 'الحجوزات', 'en' => 'Reservations']],
            'locale' => 'ar',
        ], $overrides);
    }

    public function test_ordinary_ticket_shows_saved_values_lines_and_creation_context_without_approval(): void
    {
        $mail = app(FinanceMessage::class)->render($this->payload(), 1);

        $this->assertSame('ar', $mail['locale']);
        $this->assertSame('تذكرة طيران جديدة TKT-2026-000007', $mail['subject']);
        $this->assertStringContainsString('مسافر &lt;b&gt;أول&lt;/b&gt;', $mail['html']);
        $this->assertStringNotContainsString('<b>أول</b>', $mail['html']);
        $this->assertStringContainsString('الربح (البيع − التكلفة): -10.500 USD', $mail['text']);
        $this->assertStringContainsString('إجمالي التكلفة: 260.500 USD', $mail['text']);
        $this->assertStringContainsString('سطر تسعير: بالغ', $mail['text']);
        $this->assertStringContainsString('2026-11-01 13:00 (بتوقيت دمشق)', $mail['text']);
        $this->assertStringContainsString('أنشأها: موظف الحجز', $mail['text']);
        $this->assertStringContainsString('الملفات: ticket.pdf', $mail['text']);
        $this->assertStringNotContainsString(trans('finance_mail.approval.approver', [], 'ar'), $mail['text']);
        $this->assertStringNotContainsString(trans('finance_mail.approval_title', [], 'ar'), $mail['html']);
        $this->assertStringNotContainsString(str_repeat('a', 64), $mail['text']);
    }

    public function test_refund_ticket_shows_supplier_minus_customer_result_and_no_sale_rows(): void
    {
        $mail = app(FinanceMessage::class)->render($this->payload([
            'operation_type' => 'partial_refund', 'fare_mode' => 'total_only', 'fare_lines' => [], 'sale_amount' => '0.000', 'cost_amount' => '0.000',
            'refund_from_supplier' => '80.000', 'refund_to_customer' => '75.250', 'result_amount' => '4.750',
        ], ['locale' => 'en']), 1);

        $this->assertSame('New air ticket TKT-2026-000007', $mail['subject']);
        $this->assertStringContainsString('Refund from supplier: 80.000 USD', $mail['text']);
        $this->assertStringContainsString('Refund to customer: 75.250 USD', $mail['text']);
        $this->assertStringContainsString('Refund result (supplier refund − customer refund): 4.750 USD', $mail['text']);
        $this->assertStringNotContainsString('Total sale', $mail['text']);
        $this->assertStringNotContainsString('Fare line', $mail['text']);
        $this->assertStringContainsString('Supplier: Supplier EN', $mail['text']);
    }

    public function test_later_attempt_is_labelled_as_a_resend_of_the_same_notice(): void
    {
        $mail = app(FinanceMessage::class)->render($this->payload([], ['locale' => 'en']), 2);

        $this->assertSame('[Resent] New air ticket TKT-2026-000007', $mail['subject']);
        $this->assertStringContainsString(trans('finance_mail.resend_notice', [], 'en'), $mail['html']);
    }

    public function test_ticket_payload_with_changes_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        app(FinanceMessage::class)->render($this->payload([], ['changes' => []]), 1);
    }

    public function test_only_a_genuinely_available_file_is_ready(): void
    {
        $row = fn (array $values): object => (object) array_replace(['scan_status' => 'available', 'removed_at' => null,
            'scanned_at' => '2026-10-26 08:00:00.000000', 'available_at' => '2026-10-26 08:00:01.000000', 'checked_at' => '2026-10-26 09:00:00.000000'], $values);

        $this->assertTrue(FinanceMessage::ticketFileReady($row([])));
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['scan_status' => 'pending_scan', 'scanned_at' => null, 'available_at' => null])));
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['scan_status' => 'quarantined'])));
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['scan_status' => 'removed', 'removed_at' => '2026-10-26 08:30:00.000000'])));
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['available_at' => '2026-10-26 07:59:59.000000'])));
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['available_at' => '2026-10-26 09:00:01.000000'])));
    }
}
