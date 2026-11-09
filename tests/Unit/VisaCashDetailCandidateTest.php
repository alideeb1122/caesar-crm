<?php

namespace Tests\Unit;

use App\Visa\VisaEntryCorrectionCandidate;
use App\Visa\VisaVersionChange;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\TestCase;

/** S14-B through the shared candidate used by entry correction, change proposals and administrative correction. No database. */
#[RequiresPhpExtension('intl')]
class VisaCashDetailCandidateTest extends TestCase
{
    /** An approved cash snapshot written before S14-B: no cash_method or cash_channel key at all. */
    private function historical(array $overrides = []): array
    {
        return array_replace([
            'request_mode' => 'other', 'country_id' => null, 'visa_type_id' => null, 'service_id' => null, 'supplier_id' => null,
            'custom_supplier_name' => 'مورد', 'transport_from' => null, 'transport_to' => null, 'payment_status' => 'cash_customer',
            'cash_location' => 'syria', 'customer_type' => 'regular_customer', 'customer_name' => 'عميل', 'phone' => null,
            'submission_date' => '2026-10-18', 'currency_code' => 'USD', 'sale_amount' => '100.000', 'cost_amount' => '40.000',
            'initial_notes' => 'ملاحظة', 'requires_transport_route_snapshot' => 0, 'status' => 'submitted',
            'country_name_ar_snapshot' => null, 'country_name_en_snapshot' => null, 'visa_type_name_ar_snapshot' => null, 'visa_type_name_en_snapshot' => null,
            'service_name_ar_snapshot' => null, 'service_name_en_snapshot' => null, 'supplier_name_ar_snapshot' => null, 'supplier_name_en_snapshot' => null,
        ], $overrides);
    }

    private function candidate(): VisaEntryCorrectionCandidate
    {
        return app(VisaEntryCorrectionCandidate::class);
    }

    private function rejected(array $base, array $submitted, string $field): void
    {
        try {
            $this->candidate()->normalize($base, $submitted);
            $this->fail("$field must be rejected.");
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors(), json_encode($error->errors(), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_a_historical_snapshot_without_the_keys_reads_them_as_not_recorded(): void
    {
        $base = $this->candidate()->base($this->historical(), ['N1']);
        $this->assertSame([null, null], [$base['cash_method'], $base['cash_channel']]);
    }

    public function test_an_edit_outside_the_payment_group_keeps_unrecorded_cash_without_inferring_a_method(): void
    {
        $base = $this->candidate()->base($this->historical(), ['N1']);
        $values = $this->candidate()->normalize($base, ['customer_name' => 'عميل جديد']);
        $this->assertSame(['cash_customer', 'syria', null, null, 'عميل جديد'],
            [$values['payment_status'], $values['cash_location'], $values['cash_method'], $values['cash_channel'], $values['customer_name']]);
    }

    public function test_any_payment_group_edit_needs_a_complete_consistent_combination(): void
    {
        $base = $this->candidate()->base($this->historical(), ['N1']);
        $this->rejected($base, ['cash_location' => 'erbil'], 'cash_method');
        $this->rejected($base, ['payment_status' => 'cash_customer'], 'cash_method');
        $this->rejected($base, ['cash_channel' => 'hawala'], 'cash_method');
        $this->rejected($base, ['cash_method' => 'transfer'], 'cash_channel');
        $this->rejected($base, ['cash_method' => 'bank'], 'cash_method');
        $this->rejected($base, ['cash_location' => 'uae', 'cash_method' => 'transfer', 'cash_channel' => 'hawala'], 'cash_method');
        $values = $this->candidate()->normalize($base, ['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'fib']);
        $this->assertSame(['erbil', 'transfer', 'fib'], [$values['cash_location'], $values['cash_method'], $values['cash_channel']]);
    }

    public function test_payment_transitions_between_cash_and_on_account(): void
    {
        // Cash -> on account: location and detail must be cleared explicitly, as the location already had to be.
        $recorded = $this->candidate()->base($this->historical(['cash_method' => 'cash', 'cash_channel' => null]), ['N1']);
        $this->rejected($recorded, ['payment_status' => 'on_account', 'cash_location' => ''], 'cash_method');
        $account = $this->candidate()->normalize($recorded, ['payment_status' => 'on_account', 'cash_location' => '', 'cash_method' => '']);
        $this->assertSame(['on_account', null, null, null], [$account['payment_status'], $account['cash_location'], $account['cash_method'], $account['cash_channel']]);
        // A recorded detail is never dropped by an unrelated edit, and an unselected value cannot silently change.
        $kept = $this->candidate()->normalize($recorded, ['phone' => '+963']);
        $this->assertSame('cash', $kept['cash_method']);

        // On account -> cash: the full branch is required.
        $onAccount = $this->candidate()->base($this->historical(['payment_status' => 'on_account', 'cash_location' => null]), ['N1']);
        $this->rejected($onAccount, ['payment_status' => 'cash_customer', 'cash_location' => 'uae'], 'cash_method');
        $cash = $this->candidate()->normalize($onAccount, ['payment_status' => 'cash_customer', 'cash_location' => 'uae', 'cash_method' => 'bank']);
        $this->assertSame(['uae', 'bank', null], [$cash['cash_location'], $cash['cash_method'], $cash['cash_channel']]);
    }

    public function test_s14b3_partial_payment_selection_and_the_proven_legacy_allowance_stay_narrow(): void
    {
        $candidate = $this->candidate();
        $this->assertSame([true, true, false, false, false], [$candidate->partialPayment(['cash_location']), $candidate->partialPayment(['payment_status', 'cash_location', 'phone']),
            $candidate->partialPayment(['phone']), $candidate->partialPayment(['payment_status', 'cash_location', 'cash_method', 'cash_channel']), $candidate->partialPayment([])]);
        $this->assertSame([false, true], [$candidate->recordsCashDetail($this->historical()), $candidate->recordsCashDetail($this->historical(['cash_method' => null]))]);

        // A proven pre-S14-B review finishes its old payment edit unrecorded; nothing is inferred.
        $base = $candidate->base($this->historical(), ['N1']);
        $values = $candidate->normalize($base, ['cash_location' => 'erbil'], true);
        $this->assertSame(['erbil', null, null], [$values['cash_location'], $values['cash_method'], $values['cash_channel']]);
        // A submitted method or channel is judged in full even then, and an empty one is not an unrecorded one.
        foreach ([['cash_method' => ''], ['cash_method' => 'transfer'], ['cash_channel' => 'fib']] as $detail) {
            try {
                $candidate->normalize($base, ['cash_location' => 'erbil'] + $detail, true);
                $this->fail('A submitted cash detail must be complete.');
            } catch (ValidationException $error) {
                $this->assertNotSame([], array_intersect_key($error->errors(), ['cash_method' => 0, 'cash_channel' => 0]));
            }
        }
        // The allowance never applies to a base that records a method.
        $recorded = $candidate->base($this->historical(['cash_method' => 'cash', 'cash_channel' => null]), ['N1']);
        try {
            $candidate->normalize($recorded, ['cash_location' => 'uae', 'cash_method' => 'transfer'], true);
            $this->fail('A recorded method is judged in full.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('cash_method', $error->errors());
        }
    }

    public function test_absent_keys_and_null_values_compare_equal_so_no_difference_is_fabricated(): void
    {
        $change = app(VisaVersionChange::class);
        $old = $change->comparable($this->historical(), ['N1']);
        $new = $change->comparable($this->historical(['cash_method' => null, 'cash_channel' => null]), ['N1']);
        $this->assertSame($old, $new);
        $this->assertNotSame($old, $change->comparable($this->historical(['cash_method' => 'cash']), ['N1']));
    }
}
