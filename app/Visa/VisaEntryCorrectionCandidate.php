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

    public function __construct(private readonly VisaRequestInput $input, private readonly VisaCatalogSnapshot $catalog) {}

    /**
     * Entry values of an approved snapshot in VisaRequestInput::FIELDS order. A snapshot without every field
     * (an older shape) is refused instead of being completed by guessing.
     *
     * @param  list<string>  $passports  traveler passport numbers in order
     */
    public function base(array $snapshot, array $passports): array
    {
        $recorded = [...VisaRequestInput::FIELDS, 'requires_transport_route_snapshot'];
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
            $values[$field] = $field === 'passports' ? $passports : $snapshot[$field];
        }

        return $values;
    }

    /** Normalizes the whole candidate; any unselected value that would not come back unchanged is refused. */
    public function normalize(array $base, array $submitted): array
    {
        $values = $this->input->normalize(array_replace($base, $submitted));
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
    public function complete(array $snapshot, array $base, array $submitted): array
    {
        $values = $this->normalize($base, $submitted);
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
