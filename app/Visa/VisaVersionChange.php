<?php

namespace App\Visa;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The shared rules of the next approved values of a visa request, used by operational change proposals (VisaChangeRequests)
 * and the administrative correction after the lock (VisaAdministrativeCorrection): the status and entry fields applied to an
 * anchor through the entry candidate (create rules, recorded catalog names kept for unchanged choices), the refund pair of a
 * refundable rejection (S15-VISA-FIN), the field-by-field difference, the no-op and currency-only rules, and the traveler rewrite.
 * It decides nothing about who may change what or when; callers hold the request row lock.
 */
final class VisaVersionChange
{
    /** S15-VISA-FIN refund amounts of a refundable rejection; their result is from supplier minus to customer. */
    public const REFUND = ['refund_to_customer', 'refund_from_supplier'];

    public function __construct(private readonly VisaEntryCorrectionCandidate $candidate) {}

    /**
     * The anchor (approved version or previous proposal) with the submitted status and entry values applied, compared with the
     * approved version. $values never carries the file set. $legacyPayment is the caller's stored-row proof of a pre-S14-B review
     * (VisaEntryCorrectionCandidate::normalize); other callers leave it false.
     *
     * @param  list<string>  $passports  the anchor's traveler passport numbers
     * @param  array{snapshot: array, travelers: list<string>}  $version  the approved version compared against
     * @return array{snapshot: array, passports: list<string>, changed: array<string, array{0: mixed, 1: mixed}>}
     */
    public function apply(array $anchor, array $passports, array $version, array $values, bool $legacyPayment = false): array
    {
        $status = array_key_exists('status', $values) ? $values['status'] : $anchor['status'];
        if (! is_string($status) || ! in_array($status, VisaChangeRequests::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => [__('visa_change.invalid')]]);
        }
        $refund = $this->refund($anchor, $values, $status);
        $candidate = $this->candidate->complete($anchor, $this->candidate->base($anchor, $passports),
            array_diff_key($values, ['status' => true] + array_flip(self::REFUND)), $legacyPayment);
        $snapshot = $candidate['fields'] + ['status' => $status] + $refund;
        $normalized = array_column($candidate['passports'], 'normalized_passport_number');

        $approved = $this->comparable($version['snapshot'], $version['travelers']);
        $changed = [];
        foreach ($this->comparable($snapshot, $normalized) as $field => $value) {
            if ($value !== $approved[$field]) {
                $changed[$field] = [$approved[$field], $value];
            }
        }

        return ['snapshot' => $snapshot, 'passports' => $normalized, 'changed' => $changed];
    }

    /** Refuses a change that changes nothing, and a currency-only change that was not acknowledged as keeping the amounts (D-160). */
    public function assertChange(array $changed, bool $currencyOnlyConfirmed): void
    {
        if ($changed === []) {
            throw ValidationException::withMessages(['values' => [__('visa_change.no_difference')]]);
        }
        $currencyOnly = isset($changed['currency_code']) && array_intersect_key($changed, array_flip(['sale_amount', 'cost_amount', ...self::REFUND])) === [];
        if ($currencyOnly !== $currencyOnlyConfirmed) {
            throw ValidationException::withMessages(['currency_only_confirmed' => [__($currencyOnly ? 'visa_change.currency_confirmation' : 'visa_change.currency_confirmation_unused')]]);
        }
    }

    /**
     * The changeable values of a stored snapshot in VisaRequestInput::FIELDS order plus status and the refund pair; passports as
     * given. A snapshot written before S15-VISA-FIN has no refund keys and reads as not recorded.
     *
     * @return array<string, mixed>
     */
    public function comparable(array $snapshot, array $passports): array
    {
        return $this->candidate->base($snapshot, $passports) + ['status' => $snapshot['status']] + self::refundOf($snapshot);
    }

    /** @return array{refund_to_customer: ?string, refund_from_supplier: ?string} the snapshot's refund pair, NULL when not recorded */
    public static function refundOf(array $snapshot): array
    {
        return ['refund_to_customer' => $snapshot['refund_to_customer'] ?? null, 'refund_from_supplier' => $snapshot['refund_from_supplier'] ?? null];
    }

    /**
     * S15-VISA-FIN: the refund pair of the next values, kept apart from the original sale and cost. A new move to the refundable
     * rejection needs both amounts entered; a request already rejected keeps its pair unless one is submitted, and a rejection
     * recorded before the pair existed stays without one. Any other status records none: an empty submitted amount is
     * ignored, an entered one refused.
     *
     * @return array{refund_to_customer: ?string, refund_from_supplier: ?string}
     */
    private function refund(array $anchor, array $values, string $status): array
    {
        $given = array_filter(array_intersect_key($values, array_flip(self::REFUND)), fn (mixed $value): bool => $value !== null && $value !== '');
        if ($status !== 'rejected') {
            if ($given !== []) {
                throw ValidationException::withMessages(array_fill_keys(array_keys($given), [__('visa_change.refund_not_allowed')]));
            }

            return array_fill_keys(self::REFUND, null);
        }
        $fresh = $anchor['status'] !== 'rejected';
        $merged = array_map(fn (mixed $value): mixed => $value === '' ? null : $value,
            array_replace($fresh ? array_fill_keys(self::REFUND, null) : self::refundOf($anchor), array_intersect_key($values, array_flip(self::REFUND))));
        if (! $fresh && array_filter($merged, fn (mixed $value): bool => $value !== null) === []) {
            return $merged;
        }
        $refund = [];
        $errors = [];
        foreach ($merged as $field => $value) {
            $refund[$field] = $value === null ? null : VisaRequestInput::amount($value);
            if ($refund[$field] === null) {
                $errors[$field] = [__($value === null ? 'visa_change.refund_required' : 'visa_request.money')];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $refund;
    }

    /** Travelers in the approved order; a passport kept from before keeps its entered spelling, a new one is stored normalized. */
    public function replaceTravelers(object $request, array $passports): void
    {
        $database = DB::connection('mariadb');
        $entered = $database->table('visa_travelers')->where('visa_request_id', $request->id)->pluck('passport_number', 'normalized_passport_number')->all();
        $database->table('visa_travelers')->where('visa_request_id', $request->id)->delete();
        foreach ($passports as $index => $passport) {
            $database->table('visa_travelers')->insert([
                'visa_request_id' => $request->id, 'passport_number' => $entered[$passport] ?? $passport,
                'normalized_passport_number' => $passport, 'display_order' => $index + 1,
            ]);
        }
    }
}
