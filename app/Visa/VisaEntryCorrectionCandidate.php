<?php

namespace App\Visa;

use Illuminate\Validation\ValidationException;

/**
 * The complete request an entry correction would produce: the approved base with only the selected fields replaced,
 * validated by the same create rules. Unselected values must come back exactly as approved, and unchanged catalog
 * choices keep their recorded names and route flag; nothing outside the selection is rewritten.
 */
final class VisaEntryCorrectionCandidate
{
    private const CATALOG = ['country_id' => 'country', 'visa_type_id' => 'visa_type', 'service_id' => 'service', 'supplier_id' => 'supplier'];

    /** Entry fields added after snapshots were first written (S14-B, migration 000072). */
    private const LATER = ['cash_method', 'cash_channel'];

    public function __construct(private readonly VisaRequestInput $input, private readonly VisaCatalogSnapshot $catalog) {}

    /**
     * Entry values of an approved snapshot in VisaRequestInput::FIELDS order. A snapshot without every field
     * (an older shape) is refused instead of being completed by guessing; only the S14-B cash method and channel,
     * which no earlier snapshot records, read as NULL (not recorded) without being inferred.
     *
     * @param  list<string>  $passports  traveler passport numbers in order
     */
    public function base(array $snapshot, array $passports): array
    {
        $recorded = [...array_diff(VisaRequestInput::FIELDS, self::LATER), 'requires_transport_route_snapshot'];
        foreach (self::CATALOG as $prefix) {
            array_push($recorded, "{$prefix}_name_ar_snapshot", "{$prefix}_name_en_snapshot");
        }
        foreach ($recorded as $field) {
            if ($field !== 'passports' && ! array_key_exists($field, $snapshot)) {
                throw ValidationException::withMessages(['request' => [__('visa_entry.unsupported_history')]]);
            }
        }
        $values = [];
        foreach (VisaRequestInput::FIELDS as $field) {
            $values[$field] = $field === 'passports' ? $passports : (in_array($field, self::LATER, true) ? $snapshot[$field] ?? null : $snapshot[$field]);
        }

        return $values;
    }

    /** True when the keys take part of the payment group but not all of it; new returns and rejections refuse such a selection. */
    public function partialPayment(array $keys): bool
    {
        $selected = array_intersect(VisaRequestInput::PAYMENT_GROUP, $keys);

        return $selected !== [] && count($selected) < count(VisaRequestInput::PAYMENT_GROUP);
    }

    /** False for a snapshot written before S14-B: every later snapshot records the cash method key, even as NULL. */
    public function recordsCashDetail(array $snapshot): bool
    {
        return array_key_exists('cash_method', $snapshot);
    }

    /**
     * Normalizes the whole candidate; any unselected value that would not come back unchanged is refused. A cash base
     * without a recorded method stays valid while no payment field is submitted; editing the payment needs it complete.
     * $legacyPayment (S14-B3) is set only by a caller that proved from stored rows that the review was opened before S14-B
     * with part of the payment group selected: it finishes with the method and channel unrecorded while neither is submitted.
     */
    public function normalize(array $base, array $submitted, bool $legacyPayment = false): array
    {
        $unrecorded = $base['cash_method'] === null && $base['cash_channel'] === null
            && ($legacyPayment ? array_intersect_key($submitted, ['cash_method' => true, 'cash_channel' => true]) === []
                : array_intersect_key($submitted, array_flip(VisaRequestInput::PAYMENT_GROUP)) === []);
        $values = $this->input->normalize(array_replace($base, $submitted), $unrecorded);
        foreach (array_diff_key($base, $submitted) as $field => $before) {
            $after = $field === 'passports' ? array_column($values['passports'], 'passport_number') : $values[$field];
            if ($after !== $before) {
                throw ValidationException::withMessages([$field => [__('visa_entry.historical_value')]]);
            }
        }

        return $values;
    }

    /**
     * Inside the caller's transaction: normalized candidate plus catalog checks and snapshot columns.
     *
     * @return array{fields: array<string, mixed>, passports: list<array{passport_number: string, normalized_passport_number: string}>}
     */
    public function complete(array $snapshot, array $base, array $submitted, bool $legacyPayment = false): array
    {
        $values = $this->normalize($base, $submitted, $legacyPayment);
        $kept = [];
        foreach (self::CATALOG as $field => $prefix) {
            if ($values[$field] !== null && $values[$field] === $snapshot[$field]) {
                $kept[$field] = ['name_ar' => $snapshot["{$prefix}_name_ar_snapshot"], 'name_en' => $snapshot["{$prefix}_name_en_snapshot"]];
            }
        }
        if (isset($kept['service_id'])) {
            $kept['service_id']['requires_transport_route'] = $snapshot['requires_transport_route_snapshot'];
        }

        return [
            'fields' => array_diff_key($values, ['passports' => true]) + $this->catalog->lock($values, $kept),
            'passports' => $values['passports'],
        ];
    }
}
