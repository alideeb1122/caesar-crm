<?php

namespace App\Visa;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Catalog checks shared by visa creation and entry correction, inside the caller's transaction.
 * Shared locks in the catalog's own order (country, then type/service), then supplier.
 */
final class VisaCatalogSnapshot
{
    /**
     * Checks activity, country membership and route rules; returns the request snapshot columns.
     * $kept holds the recorded names (and, for service_id, requires_transport_route) of choices that are not being changed:
     * those keep their history and are not re-required to be active. Every other choice must be active now.
     *
     * @param  array<string, array<string, mixed>>  $kept  field (country_id, visa_type_id, service_id, supplier_id) => recorded values
     */
    public function lock(array $values, array $kept = []): array
    {
        $database = DB::connection('mariadb');
        $row = function (string $table, ?int $id, string $field, array $extra = []) use ($database, $kept): ?object {
            if ($id === null) {
                return null;
            }
            $found = $database->table($table)->where('id', $id)->sharedLock()->first(['id', 'name_ar', 'name_en', 'status', ...$extra]);
            $recorded = $kept[$field] ?? null;
            if ($found === null || ($recorded === null && $found->status !== 'active')) {
                throw ValidationException::withMessages([$field => [__('visa_request.inactive')]]);
            }

            return $recorded === null ? $found : (object) ($recorded + (array) $found);
        };
        $country = $row('visa_countries', $values['country_id'], 'country_id');
        $type = $row('visa_types', $values['visa_type_id'], 'visa_type_id', ['country_id']);
        $service = $row('visa_services', $values['service_id'], 'service_id', ['country_id', 'requires_transport_route']);
        $supplier = $row('visa_suppliers', $values['supplier_id'], 'supplier_id');
        foreach (['visa_type_id' => $type, 'service_id' => $service] as $field => $child) {
            if ($child !== null && (int) $child->country_id !== (int) $country->id) {
                throw ValidationException::withMessages([$field => [__('visa_request.wrong_country')]]);
            }
        }

        $route = $service !== null && (int) $service->requires_transport_route === 1;
        if ($route) {
            foreach (['transport_from', 'transport_to'] as $field) {
                if ($values[$field] === null) {
                    throw ValidationException::withMessages([$field => [__('visa_request.required')]]);
                }
            }
            // Same comparison as the stored CHECK (utf8mb4_unicode_ci), so the employee gets a field error, not a SQL failure.
            $same = $database->selectOne('SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci AS same',
                [$values['transport_from'], $values['transport_to']])->same;
            if ((int) $same === 1) {
                throw ValidationException::withMessages(['transport_to' => [__('visa_request.route_same')]]);
            }
        } else {
            foreach (['transport_from', 'transport_to'] as $field) {
                if ($values[$field] !== null) {
                    throw ValidationException::withMessages([$field => [__('visa_request.not_allowed')]]);
                }
            }
        }

        $names = fn (?object $item, string $prefix): array => [
            "{$prefix}_name_ar_snapshot" => $item?->name_ar, "{$prefix}_name_en_snapshot" => $item?->name_en,
        ];

        return $names($country, 'country') + $names($type, 'visa_type') + $names($service, 'service') + $names($supplier, 'supplier')
            + ['requires_transport_route_snapshot' => $route ? 1 : 0];
    }
}
