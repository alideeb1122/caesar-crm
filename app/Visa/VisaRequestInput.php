<?php

namespace App\Visa;

use Illuminate\Validation\ValidationException;

/**
 * Pure normalization of the employee create fields (VISA_WORKFLOW_SPEC, D-139/D-140/D-160). No database or files:
 * catalog activity, country membership, route flag and snapshots are checked by the create service under locks.
 * Status, public ID, actor, department, snapshots and profit are never accepted from the client.
 */
final class VisaRequestInput
{
    public const MODES = ['visa', 'service', 'other'];

    /** Accepted for new requests (D-251). Stored installment and agent_representative stay readable but are never accepted here. */
    public const PAYMENT_STATUSES = ['cash_customer', 'on_account'];

    public const CUSTOMER_TYPES = ['regular_customer', 'agency'];

    public const LEGACY_PAYMENT_STATUSES = ['installment'];

    public const LEGACY_CUSTOMER_TYPES = ['agent_representative'];

    /** Where a cash payment is received; required for a new cash request, refused otherwise. */
    public const CASH_LOCATIONS = ['syria', 'erbil', 'uae'];

    /**
     * S14-B: how cash is received at each location, then the channel of a transfer. A method without channels takes none.
     * Syria: cash, or transfer by Sham Cash or hawala; Erbil: cash, or transfer by FIB, Super Qi or hawala; UAE: cash or bank.
     */
    public const CASH_DETAILS = [
        'syria' => ['cash' => [], 'transfer' => ['sham_cash', 'hawala']],
        'erbil' => ['cash' => [], 'transfer' => ['fib', 'super_qi', 'hawala']],
        'uae' => ['cash' => [], 'bank' => []],
    ];

    public const CASH_METHODS = ['cash', 'transfer', 'bank'];

    public const CASH_CHANNELS = ['sham_cash', 'hawala', 'fib', 'super_qi'];

    /** Editing any of these is a payment edit and needs a complete, consistent combination. */
    public const PAYMENT_GROUP = ['payment_status', 'cash_location', 'cash_method', 'cash_channel'];

    public const CURRENCIES = ['USD', 'AED', 'JOD', 'SYP', 'IQD'];

    /** Employee-entered fields; entry correction selects only from these (D-142/D-162). */
    public const FIELDS = [
        'request_mode', 'country_id', 'visa_type_id', 'service_id', 'supplier_id', 'custom_supplier_name', 'transport_from', 'transport_to',
        'payment_status', 'cash_location', 'cash_method', 'cash_channel', 'customer_type', 'customer_name', 'phone', 'submission_date', 'currency_code', 'sale_amount', 'cost_amount',
        'initial_notes', 'passports',
    ];

    /** initial_notes is a MariaDB TEXT column: 65,535 bytes. */
    private const NOTES_BYTES = 65535;

    private array $errors = [];

    public function __construct(private readonly CatalogNames $names) {}

    /**
     * $unrecordedCash lets a cash request keep a NULL method and channel (a record saved before S14-B) when the caller
     * established that the payment group itself is not being edited; a submitted method or channel is still judged in full.
     *
     * @return array<string, mixed> canonical values; passports as [{passport_number, normalized_passport_number}]
     */
    public function normalize(array $input, bool $unrecordedCash = false): array
    {
        $this->errors = [];
        foreach (array_keys($input) as $key) {
            if (! in_array($key, self::FIELDS, true)) {
                $this->errors[(string) $key][] = __('visa_request.unknown_field');
            }
        }
        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }

        $values = [
            'request_mode' => $this->choice($input, 'request_mode', self::MODES),
            'country_id' => $this->id($input, 'country_id'),
            'visa_type_id' => $this->id($input, 'visa_type_id'),
            'service_id' => $this->id($input, 'service_id'),
            'supplier_id' => $this->id($input, 'supplier_id'),
            'custom_supplier_name' => $this->line($input, 'custom_supplier_name', 120, false),
            'transport_from' => $this->line($input, 'transport_from', 120, false),
            'transport_to' => $this->line($input, 'transport_to', 120, false),
            'payment_status' => $payment = $this->choice($input, 'payment_status', self::PAYMENT_STATUSES),
            'cash_location' => $location = $this->cashLocation($input, $payment),
            ...$this->cashDetail($input, $payment, $location, $unrecordedCash),
            'customer_type' => $this->choice($input, 'customer_type', self::CUSTOMER_TYPES),
            'customer_name' => $this->line($input, 'customer_name', 200, true),
            'phone' => $this->line($input, 'phone', 40, false),
            'submission_date' => $this->date($input, 'submission_date'),
            'currency_code' => $this->choice($input, 'currency_code', self::CURRENCIES),
            'sale_amount' => $this->money($input, 'sale_amount'),
            'cost_amount' => $this->money($input, 'cost_amount'),
            'initial_notes' => $this->notes($input, 'initial_notes'),
            'passports' => $this->passports($input['passports'] ?? null),
        ];

        $required = ['visa' => ['country_id', 'visa_type_id'], 'service' => ['country_id', 'service_id'], 'other' => []][$values['request_mode']] ?? [];
        $forbidden = ['visa' => ['service_id'], 'service' => ['visa_type_id'], 'other' => ['visa_type_id', 'service_id']][$values['request_mode']] ?? [];
        foreach ($required as $field) {
            if ($values[$field] === null && ! isset($this->errors[$field])) {
                $this->errors[$field][] = __('visa_request.required');
            }
        }
        foreach ($forbidden as $field) {
            if (! $this->absent($input[$field] ?? null)) {
                $this->errors[$field] = [__('visa_request.not_allowed')];
            }
        }
        if ($values['supplier_id'] !== null && $values['custom_supplier_name'] !== null) {
            $this->errors['custom_supplier_name'][] = __('visa_request.supplier_choice');
        }

        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }

        return $values;
    }

    private function absent(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    private function choice(array $input, string $field, array $allowed): ?string
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $this->errors[$field][] = __('visa_request.required');

            return null;
        }
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            $this->errors[$field][] = __('visa_request.invalid');

            return null;
        }

        return $value;
    }

    /** Required with cash, refused with on account; without a valid payment only its own shape is judged. */
    private function cashLocation(array $input, ?string $payment): ?string
    {
        if ($payment === 'cash_customer') {
            return $this->choice($input, 'cash_location', self::CASH_LOCATIONS);
        }
        $value = $input['cash_location'] ?? null;
        if ($this->absent($value)) {
            return null;
        }
        if ($payment !== null) {
            $this->errors['cash_location'][] = __('visa_request.not_allowed');
        } elseif (! is_string($value) || ! in_array($value, self::CASH_LOCATIONS, true)) {
            $this->errors['cash_location'][] = __('visa_request.invalid');
        }

        return null;
    }

    /**
     * Method then channel from the location's own branch, required for cash and refused otherwise. While the payment or the
     * location is itself invalid only the shape of each value is judged, so one mistake is reported once.
     *
     * @return array{cash_method: ?string, cash_channel: ?string}
     */
    private function cashDetail(array $input, ?string $payment, ?string $location, bool $unrecordedCash): array
    {
        $none = ['cash_method' => null, 'cash_channel' => null];
        $given = array_filter(['cash_method' => $input['cash_method'] ?? null, 'cash_channel' => $input['cash_channel'] ?? null], fn (mixed $value): bool => ! $this->absent($value));
        if ($payment === 'cash_customer' && $location !== null && ! ($unrecordedCash && $given === [])) {
            $branches = self::CASH_DETAILS[$location];
            $method = $this->choice($input, 'cash_method', array_keys($branches));
            if ($method !== null && $branches[$method] !== []) {
                return ['cash_method' => $method, 'cash_channel' => $this->choice($input, 'cash_channel', $branches[$method])];
            }
            if ($method !== null && isset($given['cash_channel'])) {
                $this->errors['cash_channel'][] = __('visa_request.not_allowed');
            }

            return ['cash_method' => $method, 'cash_channel' => null];
        }
        $known = ['cash_method' => self::CASH_METHODS, 'cash_channel' => self::CASH_CHANNELS];
        foreach ($given as $field => $value) {
            if ($payment !== null && $payment !== 'cash_customer') {
                $this->errors[$field][] = __('visa_request.not_allowed');
            } elseif (! is_string($value) || ! in_array($value, $known[$field], true)) {
                $this->errors[$field][] = __('visa_request.invalid');
            }
        }

        return $none;
    }

    private function id(array $input, string $field): ?int
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            return null;
        }
        if (is_int($value) && $value > 0) {
            return $value;
        }
        $max = (string) PHP_INT_MAX;
        if (! is_string($value) || preg_match('/\A[1-9][0-9]{0,18}\z/', $value) !== 1
            || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
            $this->errors[$field][] = __('visa_request.invalid');

            return null;
        }

        return (int) $value;
    }

    /** One-line text: safe UTF-8, NFC, collapsed spaces, character bound equal to the column. */
    private function line(array $input, string $field, int $max, bool $required): ?string
    {
        $value = $input[$field] ?? null;
        if ($value !== null && ! is_string($value)) {
            $this->errors[$field][] = __('visa_request.invalid');

            return null;
        }
        if ($value !== null && ! $this->names->isSafe($value)) {
            $this->errors[$field][] = __('visa_request.invalid');

            return null;
        }
        $clean = $value === null ? '' : $this->names->display($value);
        if ($clean === '') {
            if ($required) {
                $this->errors[$field][] = __('visa_request.required');
            }

            return null;
        }
        if (mb_strlen($clean, 'UTF-8') > $max) {
            $this->errors[$field][] = __('visa_request.too_long', ['max' => $max]);

            return null;
        }

        return $clean;
    }

    /** Multi-line notes: each line cleaned like one-line text, line breaks kept, bounded by TEXT bytes. */
    private function notes(array $input, string $field): ?string
    {
        $value = $input[$field] ?? null;
        if ($value !== null && ! is_string($value)) {
            $this->errors[$field][] = __('visa_request.invalid');

            return null;
        }
        $lines = preg_split('/\r\n|\r|\n/', str_replace("\t", ' ', $value ?? ''));
        foreach ($lines as $line) {
            if (! $this->names->isSafe($line)) {
                $this->errors[$field][] = __('visa_request.invalid');

                return null;
            }
        }
        $clean = trim(implode("\n", array_map(fn (string $line): string => $this->names->display($line), $lines)), "\n");
        if ($clean === '') {
            $this->errors[$field][] = __('visa_request.required');

            return null;
        }
        if (strlen($clean) > self::NOTES_BYTES) {
            $this->errors[$field][] = __('visa_request.notes_too_long');

            return null;
        }

        return $clean;
    }

    /** A real calendar date in strict Y-m-d; no business rule about past or future dates is assumed. */
    private function date(array $input, string $field): ?string
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $this->errors[$field][] = __('visa_request.required');

            return null;
        }
        if (! is_string($value) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1
            || (int) $parts[1] < 1000 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->errors[$field][] = __('visa_request.date');

            return null;
        }

        return $value;
    }

    /** Exact non-negative DECIMAL(18,3) text; floats are refused so no binary rounding enters the record. */
    private function money(array $input, string $field): ?string
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $this->errors[$field][] = __('visa_request.required');

            return null;
        }
        $amount = self::amount($value);
        if ($amount === null) {
            $this->errors[$field][] = __('visa_request.money');
        }

        return $amount;
    }

    /** A given value as canonical DECIMAL(18,3) text, or null when it is not an exact non-negative amount. */
    public static function amount(mixed $value): ?string
    {
        if (is_int($value) && $value >= 0) {
            $value = (string) $value;
        }
        if (! is_string($value) || preg_match('/\A(0|[1-9][0-9]{0,14})(?:\.([0-9]{1,3}))?\z/', $value, $parts) !== 1) {
            return null;
        }

        return $parts[1].'.'.str_pad($parts[2] ?? '', 3, '0');
    }

    /** 1-20 passports; canonical key drops spaces and uppercases Latin letters, unique within the request (D-140). */
    private function passports(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > 20) {
            $this->errors['passports'][] = __('visa_request.passports_count');

            return [];
        }
        $passports = [];
        $seen = [];
        foreach ($value as $index => $passport) {
            $display = is_string($passport) && $this->names->isSafe($passport) ? $this->names->display($passport) : '';
            $key = strtoupper(str_replace(' ', '', $display));
            if ($display === '' || mb_strlen($display, 'UTF-8') > 80 || preg_match('/\A[A-Z0-9]{1,80}\z/', $key) !== 1) {
                $this->errors["passports.$index"][] = __('visa_request.passport_invalid');

                continue;
            }
            if (isset($seen[$key])) {
                $this->errors["passports.$index"][] = __('visa_request.passport_duplicate');

                continue;
            }
            $seen[$key] = true;
            $passports[] = ['passport_number' => $display, 'normalized_passport_number' => $key];
        }

        return $passports;
    }
}
