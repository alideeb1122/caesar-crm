<?php

namespace App\Visa;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The shared rules of the next approved values of a visa request, used by operational change proposals (VisaChangeRequests)
 * and the administrative correction after the lock (VisaAdministrativeCorrection): the status and entry fields applied to an
 * anchor through the entry candidate (create rules, recorded catalog names kept for unchanged choices), the refundable
 * rejection amounts (D-160/D-162), the field-by-field difference, the no-op and currency-only rules, and the traveler rewrite.
 * It decides nothing about who may change what or when; callers hold the request row lock.
 */
final class VisaVersionChange
{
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
        // A refundable rejection needs new sale and cost entered explicitly; profit is derived from them (D-160/D-162).
        if (array_key_exists('status', $values) && $status === 'rejected' && $anchor['status'] !== 'rejected') {
            $missing = array_diff(['sale_amount', 'cost_amount'], array_keys($values));
            if ($missing !== []) {
                throw ValidationException::withMessages(array_fill_keys($missing, [__('visa_change.amounts_required')]));
            }
        }
        $candidate = $this->candidate->complete($anchor, $this->candidate->base($anchor, $passports), array_diff_key($values, ['status' => true]), $legacyPayment);
        $snapshot = $candidate['fields'] + ['status' => $status];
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
        $currencyOnly = isset($changed['currency_code']) && ! isset($changed['sale_amount']) && ! isset($changed['cost_amount']);
        if ($currencyOnly !== $currencyOnlyConfirmed) {
            throw ValidationException::withMessages(['currency_only_confirmed' => [__($currencyOnly ? 'visa_change.currency_confirmation' : 'visa_change.currency_confirmation_unused')]]);
        }
    }

    /** @return array<string, mixed> the changeable values of a stored snapshot in VisaRequestInput::FIELDS order plus status; passports as given */
    public function comparable(array $snapshot, array $passports): array
    {
        return $this->candidate->base($snapshot, $passports) + ['status' => $snapshot['status']];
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
