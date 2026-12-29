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

    /** S-08-A: tickets, refunds, corrections and ground orders name the Reservations department in subject, HTML and text. */
    public function test_every_reservations_event_names_the_reservations_department_and_never_visa(): void
    {
        $refund = $this->payload(['operation_type' => 'full_refund', 'fare_mode' => 'total_only', 'fare_lines' => [], 'refund_from_supplier' => '80.000',
            'refund_to_customer' => '75.000', 'result_amount' => '5.000']);
        $correction = $this->payload([], ['event_type' => 'approved_change', 'record_version' => 2, 'previous_version' => 1, 'corrected_by_user_id' => 11,
            'corrected_at' => '2026-10-27 08:00:00.000000', 'reason' => 'تصحيح', 'changes' => ['pnr' => ['before' => 'AB12CD', 'after' => 'ZZ99YY']]]);
        $ground = ['module' => 'ground_transport', 'public_id' => 'GRD-2026-000003', 'event_type' => 'request', 'record_version' => 1, 'department_id' => 4,
            'creator_user_id' => 9, 'created_at' => '2026-10-26 07:00:00.000000', 'files' => [],
            'record' => ['passenger_name' => 'مسافر', 'customer_type' => 'cash_customer', 'customer_name' => 'عميل', 'payment_status' => 'installment',
                'origin_location' => 'دمشق', 'destination_location' => 'بيروت', 'trip_at_local' => '2026-11-02 09:00', 'reminder_offset_hours' => 12,
                'currency_code' => 'USD', 'sale_amount' => '20.000', 'cost_amount' => '15.000', 'profit_amount' => '5.000'],
            'display' => ['creator' => ['ar' => 'موظف الحجز', 'en' => 'Booking Clerk'], 'department' => ['ar' => 'قسم', 'en' => 'Department']]];
        foreach (['ar' => ['[الحجوزات] ', 'إشعار مالي — قسم الحجوزات', 'الفيزا'], 'en' => ['[Reservations] ', 'Finance notice — Reservations department', 'Visa']] as $locale => [$tag, $workspace, $other]) {
            foreach (['ticket' => $this->payload(), 'refund' => $refund, 'correction' => $correction, 'ground' => $ground] as $case => $payload) {
                $mail = app(FinanceMessage::class)->render(['locale' => $locale] + $payload, 1);
                $this->assertStringStartsWith($tag, $mail['subject'], $case);
                $this->assertStringContainsString($workspace.'</p>', $mail['html'], $case);
                $this->assertStringStartsWith($mail['subject']."\n".$workspace."\n", $mail['text'], $case);
                $this->assertStringNotContainsString($other, $mail['subject'].$mail['html'].$mail['text'], $case);
                $this->assertStringStartsWith(trans('finance_mail.resend_prefix', [], $locale).' '.$tag, app(FinanceMessage::class)->render(['locale' => $locale] + $payload, 2)['subject'], $case);
            }
        }
    }

    public function test_transfer_labels_and_previous_payload_compatibility(): void
    {
        $renderer = app(FinanceMessage::class);
        $payload = $this->payload(['cash_method' => 'transfer', 'cash_channel' => 'fib']);
        $this->assertStringContainsString('قناة التحويل: FIB', $renderer->render($payload, 1)['text']);
        $this->assertStringNotContainsString('قناة التحويل', $renderer->render($this->payload(), 1)['text']);
    }

    public function test_ordinary_ticket_shows_saved_values_lines_and_creation_context_without_approval(): void
    {
        $mail = app(FinanceMessage::class)->render($this->payload(), 1);

        $this->assertSame('ar', $mail['locale']);
        $this->assertSame('[الحجوزات] تذكرة طيران جديدة TKT-2026-000007', $mail['subject']);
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

        $this->assertSame('[Reservations] New air ticket TKT-2026-000007', $mail['subject']);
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

        $this->assertSame('[Resent] [Reservations] New air ticket TKT-2026-000007', $mail['subject']);
        $this->assertStringContainsString(trans('finance_mail.resend_notice', [], 'en'), $mail['html']);
    }

    /** TKT-PDF-INTAKE: a recorded booking reference is its own row beside the PNR; notices frozen without one show no row. */
    public function test_booking_reference_is_shown_only_when_recorded_and_its_correction_is_labelled(): void
    {
        $this->assertStringNotContainsString('Booking reference', app(FinanceMessage::class)->render($this->payload([], ['locale' => 'en']), 1)['text']);
        $text = app(FinanceMessage::class)->render($this->payload(['booking_reference' => '774412'], ['locale' => 'en']), 1)['text'];
        $this->assertStringContainsString("PNR: AB12CD\nBooking reference: 774412\n", $text);

        $correction = app(FinanceMessage::class)->render($this->payload(['booking_reference' => '774412'], ['event_type' => 'approved_change', 'record_version' => 2,
            'previous_version' => 1, 'corrected_by_user_id' => 11, 'corrected_at' => '2026-10-27 08:00:00.000000', 'reason' => 'تصحيح',
            'changes' => ['booking_reference' => ['before' => null, 'after' => '774412']]]), 1)['text'];
        $this->assertStringContainsString('مرجع الحجز — قبل: — / بعد: 774412', $correction);
    }

    public function test_ticket_payload_with_changes_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        app(FinanceMessage::class)->render($this->payload([], ['changes' => []]), 1);
    }

    public function test_only_a_genuinely_available_file_is_ready(): void
    {
        $row = fn (array $values): object => (object) array_replace(['scan_status' => 'available', 'removed_at' => null, 'created_at' => '2026-10-26 07:00:00.000000',
            'scanned_at' => '2026-10-26 08:00:00.000000', 'available_at' => '2026-10-26 08:00:01.000000', 'notice_created_at' => '2026-10-26 07:00:00.000000',
            'checked_at' => '2026-10-26 09:00:00.000000'], $values);
        $removed = ['scan_status' => 'removed', 'removed_at' => '2026-10-26 08:30:00.000000', 'removal_proven' => 1];

        $this->assertTrue(FinanceMessage::ticketFileReady($row([])));
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['scan_status' => 'pending_scan', 'scanned_at' => null, 'available_at' => null])));
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['scan_status' => 'quarantined'])));
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['available_at' => '2026-10-26 07:59:59.000000'])));
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['available_at' => '2026-10-26 09:00:01.000000'])));
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['created_at' => '2026-10-26 08:00:02.000000'])), 'available before its own upload');
        // D-194: a file removed after genuine availability still serves a notice written before the removal, and only that.
        $this->assertTrue(FinanceMessage::ticketFileReady($row($removed)));
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['removal_proven' => 0] + $removed)), 'no revision proved it available at removal');
        $this->assertFalse(FinanceMessage::ticketFileReady($row($removed + ['notice_created_at' => '2026-10-26 08:30:00.000000'])));
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['removed_at' => '2026-10-26 08:00:00.500000'] + $removed)), 'removed before it was available');
        $this->assertFalse(FinanceMessage::ticketFileReady($row(['removed_at' => '2026-10-26 09:00:01.000000'] + $removed)), 'removed in the future');
        $this->assertFalse(FinanceMessage::ticketFileReady($row($removed + ['scanned_at' => null, 'available_at' => null])), 'removed while pending');
        $this->assertFalse(FinanceMessage::ticketFileReady($row($removed + ['scanned_at' => '2026-10-26 08:10:00.000000'])), 'later scan finding');
    }

    /** Each before/after amount names its own frozen currency, and file changes show readable names. */
    public function test_correction_amounts_name_both_currencies_and_files_show_names(): void
    {
        $mail = app(FinanceMessage::class)->render($this->payload([], [
            'event_type' => 'approved_change', 'record_version' => 2, 'previous_version' => 1, 'reason' => 'Supplier invoice', 'corrected_by_user_id' => 1,
            'corrected_at' => '2026-10-27 08:00:00.000000', 'currency_before' => 'USD', 'currency_after' => 'EUR',
            'changes' => ['sale_amount' => ['before' => '100.000', 'after' => '90.000'], 'currency_code' => ['before' => 'USD', 'after' => 'EUR'],
                'attachments' => ['before' => ['old.pdf', 'keep.pdf'], 'after' => ['keep.pdf', 'new.pdf']]],
        ]), 1);

        $this->assertStringContainsString('100.000 USD', $mail['text']);
        $this->assertStringContainsString('90.000 EUR', $mail['text']);
        $this->assertStringContainsString('old.pdf, keep.pdf', $mail['text']);
        $this->assertStringContainsString('keep.pdf, new.pdf', $mail['text']);
        $this->assertStringNotContainsString('["', $mail['text']);
    }

    /** A head correction (approved_change) renders the full corrected ticket, its reason, versions and before/after rows. */
    public function test_correction_shows_reason_versions_and_frozen_before_after_values(): void
    {
        $changes = ['pnr' => ['before' => 'AB12CD', 'after' => 'ZZ99YY'], 'operation_type' => ['before' => 'issued', 'after' => 'change'],
            'sale_amount' => ['before' => '200.000', 'after' => '250.000'], 'notes' => ['before' => null, 'after' => 'ملاحظة']];
        $payload = $this->payload([], ['event_type' => 'approved_change', 'record_version' => 3, 'previous_version' => 2, 'revision_id' => 5,
            'corrected_by_user_id' => 11, 'corrected_at' => '2026-10-27 08:00:00.000000', 'reason' => 'تصحيح <i>PNR</i>', 'changes' => $changes,
            'display' => ['creator' => ['ar' => 'موظف الحجز', 'en' => 'Booking Clerk'], 'approver' => ['ar' => 'رئيس الحجوزات', 'en' => 'Head'],
                'department' => ['ar' => 'الحجوزات', 'en' => 'Reservations']]]);
        $mail = app(FinanceMessage::class)->render($payload, 1);

        $this->assertSame('[الحجوزات] تصحيح تذكرة طيران TKT-2026-000007', $mail['subject']);
        $this->assertStringContainsString('صحّحها: رئيس الحجوزات', $mail['text']);
        $this->assertStringContainsString('وقت التصحيح: 2026-10-27 08:00:00.000000 UTC', $mail['text']);
        $this->assertStringContainsString('من النسخة 2 إلى النسخة 3', $mail['text']);
        $this->assertStringContainsString('سبب التصحيح: تصحيح <i>PNR</i>', $mail['text']);
        $this->assertStringContainsString('تصحيح &lt;i&gt;PNR&lt;/i&gt;', $mail['html']);
        $this->assertStringContainsString('PNR — قبل: AB12CD / بعد: ZZ99YY', $mail['text']);
        $this->assertStringContainsString('العملية — قبل: إصدار / بعد: تغيير', str_replace(trans('finance_mail.ticket.fields.operation_type', [], 'ar'), 'العملية', $mail['text']));
        $this->assertStringContainsString('ملاحظات — قبل: — / بعد: ملاحظة', $mail['text']);
        $this->assertStringContainsString(trans('finance_mail.changes_title', [], 'ar'), $mail['html']);
        $this->assertStringContainsString('الملفات: ticket.pdf', $mail['text']);
        $this->assertStringNotContainsString(trans('finance_mail.ticket.created_at', [], 'ar'), $mail['text']);

        $english = app(FinanceMessage::class)->render(['locale' => 'en'] + $payload, 2);
        $this->assertStringStartsWith(trans('finance_mail.resend_prefix', [], 'en').' [Reservations] Corrected air ticket TKT-2026-000007', $english['subject']);
        $this->assertStringContainsString('Correction reason: تصحيح <i>PNR</i>', $english['text']);
        $this->assertStringContainsString('Corrected by: Head', $english['text']);
    }

    public function test_correction_without_reason_or_changes_and_request_with_changes_are_refused(): void
    {
        foreach ([['event_type' => 'approved_change', 'changes' => []], ['event_type' => 'approved_change', 'reason' => 'سبب'],
            ['changes' => []], ['event_type' => 'void', 'changes' => [], 'reason' => 'سبب']] as $overrides) {
            try {
                app(FinanceMessage::class)->render($this->payload([], $overrides), 1);
                $this->fail('An unsupported ticket payload must be refused.');
            } catch (RuntimeException $error) {
                $this->assertSame('finance_payload_unsupported', $error->getMessage());
            }
        }
    }
}
