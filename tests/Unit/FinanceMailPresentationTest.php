<?php

namespace Tests\Unit;

use App\Finance\FinanceMessage;
use RuntimeException;
use Tests\TestCase;

/** The financial email is built only from the frozen payload, escaped, in the captured language. */
class FinanceMailPresentationTest extends TestCase
{
    private function payload(array $overrides = []): array
    {
        return array_replace([
            'public_id' => 'VIS-2026-000042', 'event_type' => 'approved_change', 'record_version' => 3, 'previous_version' => 2, 'department_id' => 7,
            'creator_user_id' => 11, 'approved_by_user_id' => 12, 'approved_at' => '2026-10-23 08:15:00.000000', 'source_proposal_id' => 5,
            'employee_note' => "سطر <script>x</script>\nسطر ثان",
            'record' => [
                'request_mode' => 'visa', 'country_name_ar_snapshot' => 'الأردن', 'country_name_en_snapshot' => 'Jordan',
                'visa_type_name_ar_snapshot' => 'سياحية', 'visa_type_name_en_snapshot' => 'Tourist', 'service_name_ar_snapshot' => null,
                'service_name_en_snapshot' => null, 'supplier_name_ar_snapshot' => 'مورد', 'supplier_name_en_snapshot' => 'Supplier',
                'custom_supplier_name' => null, 'transport_from' => 'دمشق', 'transport_to' => 'عمان', 'payment_status' => 'cash_customer',
                'cash_location' => 'syria', 'customer_type' => 'agency', 'customer_name' => 'وكالة <b>النور</b>', 'phone' => null,
                'submission_date' => '2026-10-18', 'status' => 'issued', 'currency_code' => 'USD', 'sale_amount' => '100.500', 'cost_amount' => '116.000',
                'initial_notes' => 'ملاحظة أولى', 'passports' => ['N1234567', 'P7654321'], 'profit_amount' => '-15.500',
            ],
            'changes' => ['status' => ['before' => 'submitted', 'after' => 'issued'], 'cost_amount' => ['before' => '0.000', 'after' => '116.000']],
            'display' => [
                'creator' => ['ar' => 'موظف <i>أول</i>', 'en' => 'First Clerk'], 'approver' => ['ar' => 'المعتمد سامر', 'en' => 'Approver Samer'],
                'department' => ['ar' => 'الفيزا', 'en' => 'Visa'],
            ],
            'locale' => 'ar',
        ], $overrides);
    }

    /** The administrative_correction payload FinanceNotifications freezes: no proposal or employee note, its own correction context. */
    private function correction(array $overrides = [], array $context = []): array
    {
        $payload = $this->payload(['event_type' => 'administrative_correction', 'correction' => array_replace([
            'reason' => "خطأ في الاسم <script>x</script>\nسطر ثان", 'actor_role' => 'department_head', 'command_id' => 9,
            'previous_notification_id' => 41, 'superseded_notification_id' => null,
        ], $context)] + $overrides);
        unset($payload['source_proposal_id'], $payload['employee_note']);

        return $payload;
    }

    /** S-11-V: a correction says it is a correction, never a new transaction, with frozen role, reason and previous notice. */
    public function test_administrative_correction_is_rendered_as_a_correction_in_both_languages_without_a_proposal(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $mail = app(FinanceMessage::class)->render($this->correction(['locale' => $locale]), 1);
            $copy = fn (string $key, array $replace = []): string => trans('finance_mail.'.$key, $replace, $locale);

            $this->assertSame($copy('modules.visa.tag').' '.$copy('correction.subject', ['id' => 'VIS-2026-000042']), $mail['subject']);
            foreach ([$copy('correction.title', ['id' => 'VIS-2026-000042']), $copy('correction.intro'), $copy('correction.context_title'), $copy('correction.by'),
                $copy('correction.at'), $copy('correction.roles.department_head'), $copy('correction.previous_value', ['id' => '41']),
                $copy('versions', ['before' => 2, 'after' => 3])] as $shown) {
                $this->assertStringContainsString(e($shown), $mail['html'], $shown);
            }
            foreach ([$copy('approval.proposal'), $copy('approval.note'), $copy('approval_title'), $copy('subject', ['id' => 'VIS-2026-000042']), $copy('correction.superseded')] as $absent) {
                $this->assertStringNotContainsString(e($absent), $mail['html'], $absent);
            }
            $this->assertStringContainsString('خطأ في الاسم &lt;script&gt;x&lt;/script&gt;<br>', $mail['html']);
            $this->assertStringNotContainsString('<script>', $mail['html']);
            $this->assertStringContainsString($copy('correction.reason').': '."خطأ في الاسم <script>x</script>\nسطر ثان", $mail['text']);
        }
    }

    public function test_a_correction_that_superseded_a_failed_notice_says_so_and_a_resend_is_labelled(): void
    {
        $mail = app(FinanceMessage::class)->render($this->correction(['locale' => 'en'], ['actor_role' => 'owner', 'superseded_notification_id' => 41]), 2);

        $this->assertSame('[Resent] [Visa] Administrative correction to request VIS-2026-000042', $mail['subject']);
        $this->assertStringContainsString(e(trans('finance_mail.resend_notice', [], 'en')), $mail['html']);
        $this->assertStringContainsString(e(trans('finance_mail.correction.superseded', [], 'en')), $mail['html']);
        $this->assertStringContainsString(trans('finance_mail.correction.roles.owner', [], 'en'), $mail['text']);
    }

    public function test_a_malformed_correction_payload_is_never_rendered(): void
    {
        $base = $this->correction();
        $cases = [
            ['correction' => null], ['changes' => []], ['previous_version' => 1], ['source_proposal_id' => 5], ['employee_note' => 'x'],
            ['correction' => ['actor_role' => 'employee'] + $base['correction']], ['correction' => ['reason' => '  '] + $base['correction']],
            ['correction' => ['previous_notification_id' => '41'] + $base['correction']], ['correction' => ['superseded_notification_id' => 7] + $base['correction']],
            ['correction' => array_diff_key($base['correction'], ['superseded_notification_id' => true])], ['correction' => ['command_id' => 0] + $base['correction']],
        ];
        foreach ($cases as $index => $override) {
            try {
                app(FinanceMessage::class)->render(array_replace($base, $override), 1);
                $this->fail('Malformed correction payload '.$index.' must be refused.');
            } catch (RuntimeException $error) {
                $this->assertSame('finance_payload_unsupported', $error->getMessage());
            }
        }
    }

    /** S-08-A: request and approved-change visa notices name the Visa department in the subject, HTML and plain text. */
    public function test_every_visa_event_names_the_visa_department_and_never_reservations(): void
    {
        $request = $this->payload(['event_type' => 'request', 'record_version' => 1]);
        unset($request['changes'], $request['previous_version'], $request['source_proposal_id'], $request['employee_note']);
        foreach (['ar' => ['[الفيزا] ', 'إشعار مالي — قسم الفيزا', 'الحجوزات'], 'en' => ['[Visa] ', 'Finance notice — Visa department', 'Reservations']] as $locale => [$tag, $workspace, $other]) {
            foreach ([$request, $this->payload()] as $payload) {
                $mail = app(FinanceMessage::class)->render(['locale' => $locale] + $payload, 1);
                $this->assertStringStartsWith($tag, $mail['subject']);
                $this->assertStringContainsString($workspace.'</p>', $mail['html']);
                $this->assertStringStartsWith($mail['subject']."\n".$workspace."\n", $mail['text']);
                $this->assertStringNotContainsString($other, $mail['subject'].$mail['html'].$mail['text']);
            }
        }
    }

    public function test_arabic_body_shows_the_whole_frozen_record_escaped_with_approval_context(): void
    {
        $mail = app(FinanceMessage::class)->render($this->payload(), 1);
        $html = $mail['html'];

        $this->assertSame(['ar', '[الفيزا] '.trans('finance_mail.subject', ['id' => 'VIS-2026-000042'], 'ar')], [$mail['locale'], $mail['subject']]);
        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('src="cid:caesar-logo"', $html);
        foreach (['الأردن', 'سياحية', 'مورد', 'دمشق', 'عمان', trans('finance_mail.fields.transport_from', [], 'ar'), trans('finance_mail.fields.transport_to', [], 'ar'),
            trans('visa_request_ui.modes.visa', [], 'ar'), 'N1234567, P7654321', '2026-10-18', '100.500 USD', '116.000 USD', '-15.500 USD', 'ملاحظة أولى',
            trans('visa_request_ui.cash_locations.syria', [], 'ar'), trans('visa_request_ui.customer_types.agency', [], 'ar'),
            trans('visa_request_ui.payment_statuses.cash_customer', [], 'ar'), trans('visa_request_ui.statuses.submitted', [], 'ar'),
            'الفيزا', 'المعتمد سامر', '2026-10-23 08:15:00.000000 UTC', trans('finance_mail.versions', ['before' => 2, 'after' => 3], 'ar')] as $shown) {
            $this->assertStringContainsString(e($shown), $html, $shown);
        }
        $this->assertStringNotContainsString('Jordan', $html);
        $this->assertStringContainsString('وكالة &lt;b&gt;النور&lt;/b&gt;', $html);
        $this->assertStringContainsString('موظف &lt;i&gt;أول&lt;/i&gt;', $html);
        $this->assertStringContainsString('سطر &lt;script&gt;x&lt;/script&gt;<br>', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString(trans('finance_mail.resend_notice', [], 'ar'), $html);
        $this->assertStringContainsString('وكالة <b>النور</b>', $mail['text'], 'the plain text part is not HTML-escaped');
    }

    public function test_english_uses_english_snapshots_and_a_resend_is_labelled_without_a_new_event(): void
    {
        $mail = app(FinanceMessage::class)->render($this->payload(['locale' => 'en']), 2);

        $this->assertSame('[Resent] [Visa] Approved change to request VIS-2026-000042', $mail['subject']);
        $this->assertStringContainsString('dir="ltr"', $mail['html']);
        $this->assertStringContainsString(e(trans('finance_mail.resend_notice', [], 'en')), $mail['html']);
        foreach (['Jordan', 'Tourist', 'First Clerk', 'Approver Samer', 'Visa', 'Issued'] as $shown) {
            $this->assertStringContainsString($shown, $mail['html']);
        }
        $this->assertStringNotContainsString('الأردن', $mail['html']);
    }

    public function test_older_payloads_show_stored_ids_and_default_to_arabic(): void
    {
        $payload = $this->payload();
        unset($payload['display'], $payload['locale']);
        $mail = app(FinanceMessage::class)->render($payload, 1);

        $this->assertSame('ar', $mail['locale']);
        foreach (['7', '11', '12'] as $id) {
            $this->assertStringContainsString(e(trans('finance_mail.unavailable', ['id' => $id], 'ar')), $mail['html']);
        }
        $this->assertStringNotContainsString('المعتمد سامر', $mail['html']);
    }

    public function test_flags_catalog_ids_legacy_cash_and_names_in_the_other_stored_language_are_readable(): void
    {
        $payload = $this->payload([
            'changes' => ['country_id' => ['before' => 3, 'after' => 4], 'requires_transport_route_snapshot' => ['before' => 0, 'after' => 1]],
            'display' => ['creator' => ['en' => 'Only English'], 'approver' => ['ar' => '', 'en' => 'Approver EN'], 'department' => ['ar' => 'الفيزا']],
        ]);
        $payload['record']['cash_location'] = null;
        $html = app(FinanceMessage::class)->render($payload, 1)['html'];

        foreach (['country_id', 'requires_transport_route_snapshot'] as $field) {
            $this->assertStringContainsString(e(trans('finance_mail.fields.'.$field, [], 'ar')), $html);
            $this->assertStringNotContainsString('>'.$field.'<', $html);
        }
        $this->assertStringContainsString(e(trans('finance_mail.no', [], 'ar')), $html);
        $this->assertStringContainsString(e(trans('finance_mail.yes', [], 'ar')), $html);
        $this->assertStringContainsString(e(trans('visa_request_ui.cash_location_unknown', [], 'ar')), $html);
        $this->assertStringContainsString('Only English', $html);
        $this->assertStringContainsString('Approver EN', $html);
        $this->assertStringNotContainsString(e(trans('finance_mail.unavailable', ['id' => '11'], 'ar')), $html);
        $this->assertStringNotContainsString('→', $html);
    }

    public function test_layout_is_fixed_width_safe_without_hiding_content(): void
    {
        $long = str_repeat('N', 300);
        $payload = $this->payload();
        $payload['record']['passports'] = [$long];
        $html = app(FinanceMessage::class)->render($payload, 1)['html'];

        $this->assertStringContainsString($long, $html);
        $this->assertStringContainsString('table-layout:fixed', $html);
        $this->assertStringContainsString('overflow-wrap:anywhere', $html);
        $this->assertStringNotContainsString('overflow:hidden', $html);
        $this->assertStringNotContainsString('width="680"', $html);
    }

    public function test_unsupported_payloads_are_never_rendered(): void
    {
        $this->expectException(RuntimeException::class);
        app(FinanceMessage::class)->render($this->payload(['event_type' => 'request']), 1);
    }

    public function test_s14b_cash_detail_is_shown_only_when_frozen_and_old_payloads_render_as_before(): void
    {
        $mail = app(FinanceMessage::class);
        // A payload frozen before S14-B has neither key: no new row, no inferred method.
        $old = $mail->render($this->payload(), 1);
        $this->assertStringNotContainsString('طريقة استلام النقد', $old['text']);
        $this->assertStringNotContainsString('قناة التحويل', $old['text']);
        $this->assertStringNotContainsString('غير مسجل', $old['text']);

        $record = $this->payload()['record'];
        $transfer = $mail->render($this->payload(['record' => ['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'fib'] + $record,
            'changes' => ['cash_method' => ['before' => 'cash', 'after' => 'transfer'], 'cash_channel' => ['before' => null, 'after' => 'fib']]]), 1);
        $this->assertStringContainsString('طريقة استلام النقد: تحويل/حوالة', $transfer['text']);
        $this->assertStringContainsString('قناة التحويل: FIB', $transfer['text']);
        $this->assertStringContainsString('FIB', $transfer['html']);

        $bank = $mail->render($this->payload(['locale' => 'en', 'record' => ['cash_location' => 'uae', 'cash_method' => 'bank', 'cash_channel' => null] + $record]), 1);
        $this->assertStringContainsString('Cash received by: UAE bank', $bank['text']);
        $this->assertStringNotContainsString('Transfer channel:', $bank['text']);

        // Frozen after S14-B for a cash record saved earlier: the key exists with NULL and reads as not recorded.
        $unrecorded = $mail->render($this->payload(['record' => ['cash_method' => null, 'cash_channel' => null] + $record]), 1);
        $this->assertStringContainsString('طريقة استلام النقد: غير مسجل', $unrecorded['text']);
        // On account never shows the rows.
        $account = $mail->render($this->payload(['record' => ['payment_status' => 'on_account', 'cash_location' => null, 'cash_method' => null, 'cash_channel' => null] + $record]), 1);
        $this->assertStringNotContainsString('طريقة استلام النقد', $account['text']);
    }

    public function test_s15_refund_pair_is_shown_beside_the_original_amounts_and_unrecorded_rejections_say_so(): void
    {
        $mail = app(FinanceMessage::class);
        $record = $this->payload()['record'];
        // A payload frozen before S15-VISA-FIN has no refund keys and renders as before.
        $this->assertStringNotContainsString('الاسترداد', $mail->render($this->payload(['record' => ['status' => 'rejected'] + $record]), 1)['text']);

        $refund = $mail->render($this->payload(['record' => ['status' => 'rejected', 'refund_to_customer' => '100.000', 'refund_from_supplier' => '60.250',
            'refund_result_amount' => '-39.750'] + $record, 'changes' => ['refund_to_customer' => ['before' => null, 'after' => '100.000']]]), 1);
        foreach (['سعر البيع: 100.500 USD', 'التكلفة: 116.000 USD', 'الربح: -15.500 USD', 'المسترد للعميل: 100.000 USD', 'المسترد من المورد: 60.250 USD', 'نتيجة الاسترداد (من المورد − للعميل): -39.750 USD'] as $line) {
            $this->assertStringContainsString($line, $refund['text']);
        }
        $english = $mail->render($this->payload(['locale' => 'en', 'record' => ['status' => 'rejected', 'refund_to_customer' => '1.000', 'refund_from_supplier' => '2.000',
            'refund_result_amount' => '1.000'] + $record]), 1);
        $this->assertStringContainsString('Refund result (from supplier − to customer): 1.000 USD', $english['text']);
        $this->assertStringContainsString('Refund from supplier', $english['html']);

        // Frozen after S15-VISA-FIN for a rejection recorded earlier: the key exists with NULL and reads as not recorded, never as zero.
        $unknown = $mail->render($this->payload(['record' => ['status' => 'rejected', 'refund_to_customer' => null, 'refund_from_supplier' => null, 'refund_result_amount' => null] + $record]), 1);
        $this->assertStringContainsString('مبالغ الاسترداد غير مسجلة', $unknown['text']);
        $this->assertStringNotContainsString('المسترد للعميل:', $unknown['text']);
        $issued = $mail->render($this->payload(['record' => ['refund_to_customer' => null, 'refund_from_supplier' => null, 'refund_result_amount' => null] + $record]), 1);
        $this->assertStringNotContainsString('الاسترداد', $issued['text']);
    }
}
