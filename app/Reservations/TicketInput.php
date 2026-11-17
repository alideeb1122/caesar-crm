<?php

namespace App\Reservations;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Pure normalization of the ordinary and refund ticket create fields (RESERVATIONS_WORKFLOW_SPEC, D-072..D-076). No database:
 * supplier activity/existence, the negative-result audit and version checks belong to the locked create command.
 * Public ID, creator, department, profit and supplier snapshots are never accepted; fares are recomputed by TicketFares.
 * Text bounds mirror the air_tickets columns and are checked on the cleaned value; nothing is truncated.
 */
final class TicketInput
{
    public const ORDINARY_OPERATIONS = ['issued', 'change', 'split'];

    /** Independent refund records: no original ticket is required or looked up (D-074). */
    public const REFUND_OPERATIONS = ['full_refund', 'partial_refund'];

    public const OPERATION_TYPES = [...self::ORDINARY_OPERATIONS, ...self::REFUND_OPERATIONS];

    public const PAYMENT_STATUSES = ['cash_payment', 'installment'];

    public const CUSTOMER_TYPES = ['cash_customer', 'agent_representative'];

    /** Where a cash payment is received; required with cash whatever the customer type. */
    public const CASH_LOCATIONS = ['syria', 'erbil', 'uae'];

    public const CURRENCIES = ['USD', 'AED', 'JOD', 'SYP', 'IQD'];

    /** flight_datetime is entered and read in Damascus time (D-075). */
    public const TIMEZONE = 'Asia/Damascus';

    public const REFUND_FIELDS = ['refund_to_customer', 'refund_from_supplier'];

    /** VARCHAR(190) names, in characters. */
    public const NAME_MAX = 190;

    public const PNR_MAX = 50;

    /** TKT-PDF-INTAKE: optional and independent of the PNR; VARCHAR(50) like it. */
    public const BOOKING_REFERENCE_MAX = 50;

    /** TEXT column, in UTF-8 bytes. */
    public const NOTES_MAX_BYTES = 65535;

    public const FIELDS = [
        'operation_type', 'payment_status', 'cash_location', 'customer_type', 'customer_name', 'agent_rep_name',
        'passenger_name', 'pnr', 'booking_reference', 'supplier_id', 'currency', 'flight_datetime', 'notes',
        'fare_mode', 'adult_count', 'child_count', 'infant_count', 'total_sale_amount', 'total_cost_amount',
        'adult_unit_sale_amount', 'adult_unit_cost_amount', 'child_unit_sale_amount', 'child_unit_cost_amount',
        'infant_unit_sale_amount', 'infant_unit_cost_amount', 'refund_to_customer', 'refund_from_supplier', 'loss_confirmed',
    ];

    /** Joiners are valid in names; unlike bidi overrides, they must not be rejected with other format controls. */
    private const UNSAFE = '/(?![\x{200C}\x{200D}])[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u';

    private array $errors = [];

    /**
     * @return array<string, mixed> canonical scalars plus the TicketFares result flattened in (fare_mode, counts, totals,
     *                              server profit_amount/is_loss, lines); flight_at_utc as Y-m-d H:i:s; ordinary refunds
     *                              always '0.000'; refunds return total_only with zero ordinary totals and loss_confirmed false
     */
    public function normalize(array $input): array
    {
        $this->errors = [];
        foreach (array_keys($input) as $key) {
            if (! in_array($key, self::FIELDS, true)) {
                $this->errors[(string) $key][] = __('reservation_ticket.unknown_field');
            }
        }
        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }

        $payment = $this->choice($input, 'payment_status', self::PAYMENT_STATUSES);
        $customerType = $this->choice($input, 'customer_type', self::CUSTOMER_TYPES);
        $values = [
            'operation_type' => $this->choice($input, 'operation_type', self::OPERATION_TYPES),
            'payment_status' => $payment,
            // Installment discards a retained hidden cash location; without a valid payment only its shape is judged.
            'cash_location' => $payment === 'installment' ? null : ($payment === 'cash_payment'
                ? $this->choice($input, 'cash_location', self::CASH_LOCATIONS)
                : $this->optionalChoice($input, 'cash_location', self::CASH_LOCATIONS)),
            'customer_type' => $customerType,
            // An agency may keep its own customer name; the agent name never replaces it.
            'customer_name' => $this->line($input, 'customer_name', $customerType === 'cash_customer', self::NAME_MAX),
            'agent_rep_name' => $customerType === 'cash_customer' ? null : $this->line($input, 'agent_rep_name', $customerType === 'agent_representative', self::NAME_MAX),
            'passenger_name' => $this->line($input, 'passenger_name', true, self::NAME_MAX),
            'pnr' => $this->line($input, 'pnr', true, self::PNR_MAX),
            'booking_reference' => $this->line($input, 'booking_reference', false, self::BOOKING_REFERENCE_MAX),
            'supplier_id' => $this->id($input, 'supplier_id'),
            'currency' => $this->choice($input, 'currency', self::CURRENCIES),
            'flight_at_utc' => $this->flightAt($input, 'flight_datetime'),
            'notes' => $this->notes($input, 'notes'),
        ];
        if (in_array($values['operation_type'], self::REFUND_OPERATIONS, true)) {
            // Retained ordinary fields after a mode switch must never influence a refund.
            $fares = $this->refund($input);
            $confirmed = false;
        } else {
            foreach (self::REFUND_FIELDS as $field) {
                $values[$field] = $this->zeroRefund($input, $field);
            }
            $confirmed = $this->confirmation($input, 'loss_confirmed');
            $fares = $this->fares($input);
            // Only an ordinary negative result needs confirmation; a refund result may be negative as entered.
            if ($fares !== null && $fares['is_loss'] && $confirmed === false) {
                $this->errors['loss_confirmed'][] = __('reservation_ticket.loss_confirmation_required');
            }
        }

        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }

        return $values + $fares + ['loss_confirmed' => $confirmed];
    }

    private function absent(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    private function choice(array $input, string $field, array $allowed): ?string
    {
        if ($this->absent($input[$field] ?? null)) {
            $this->errors[$field][] = __('reservation_ticket.required');

            return null;
        }

        return $this->optionalChoice($input, $field, $allowed);
    }

    private function optionalChoice(array $input, string $field, array $allowed): ?string
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            return null;
        }
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            $this->errors[$field][] = __('reservation_ticket.invalid');

            return null;
        }

        return $value;
    }

    /** Positive ID shape only; whether the supplier exists and is active is checked by the create command. */
    private function id(array $input, string $field): ?int
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $this->errors[$field][] = __('reservation_ticket.required');

            return null;
        }
        if (is_int($value) && $value > 0) {
            return $value;
        }
        $max = (string) PHP_INT_MAX;
        if (! is_string($value) || preg_match('/\A[1-9][0-9]{0,18}\z/', $value) !== 1
            || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
            $this->errors[$field][] = __('reservation_ticket.invalid');

            return null;
        }

        return (int) $value;
    }

    private function isSafe(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && preg_match(self::UNSAFE, $value) === 0;
    }

    /** Callers pass only safe text, so the space-collapsing pattern always sees valid UTF-8. */
    private function collapse(string $value): string
    {
        return trim(preg_replace('/[ \p{Zs}]+/u', ' ', $value), ' ');
    }

    /** One-line text: safe UTF-8, trimmed, collapsed spaces, case kept as entered, at most $max characters. */
    private function line(array $input, string $field, bool $required, int $max): ?string
    {
        $value = $input[$field] ?? null;
        if ($value !== null && (! is_string($value) || ! $this->isSafe($value))) {
            $this->errors[$field][] = __('reservation_ticket.invalid');

            return null;
        }
        $clean = $value === null ? '' : $this->collapse($value);
        if ($clean === '') {
            if ($required) {
                $this->errors[$field][] = __('reservation_ticket.required');
            }

            return null;
        }
        if (mb_strlen($clean, 'UTF-8') > $max) {
            $this->errors[$field][] = __('reservation_ticket.too_long', ['max' => $max]);

            return null;
        }

        return $clean;
    }

    /** Optional multi-line notes: line endings become \n, each line cleaned like one-line text, blank edges dropped. */
    private function notes(array $input, string $field): ?string
    {
        $value = $input[$field] ?? null;
        if ($value !== null && ! is_string($value)) {
            $this->errors[$field][] = __('reservation_ticket.invalid');

            return null;
        }
        $lines = preg_split('/\r\n|\r|\n/', str_replace("\t", ' ', $value ?? ''));
        foreach ($lines as $line) {
            if (! $this->isSafe($line)) {
                $this->errors[$field][] = __('reservation_ticket.invalid');

                return null;
            }
        }
        $clean = trim(implode("\n", array_map(fn (string $line): string => $this->collapse($line), $lines)), "\n");
        if (strlen($clean) > self::NOTES_MAX_BYTES) {
            $this->errors[$field][] = __('reservation_ticket.notes_too_long', ['max' => self::NOTES_MAX_BYTES]);

            return null;
        }

        return $clean === '' ? null : $clean;
    }

    /** Strict Damascus YYYY-MM-DDTHH:MM; the round trip refuses rolled-over or nonexistent local times. No past/future rule. */
    private function flightAt(array $input, string $field): ?string
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $this->errors[$field][] = __('reservation_ticket.required');

            return null;
        }
        $local = is_string($value) && preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}\z/', $value) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone(self::TIMEZONE))
            : false;
        if ($local === false || $local->format('Y-m-d\TH:i') !== $value) {
            $this->errors[$field][] = __('reservation_ticket.datetime');

            return null;
        }

        return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Ordinary operations carry no refund: absent or an explicit zero only, always returned as zero. */
    private function zeroRefund(array $input, string $field): string
    {
        $value = $input[$field] ?? null;
        if (! $this->absent($value) && $value !== 0
            && (! is_string($value) || preg_match('/\A0(?:\.0{1,3})?\z/', $value) !== 1)) {
            $this->errors[$field][] = __('reservation_ticket.refund_not_allowed');
        }

        return '0.000';
    }

    private function confirmation(array $input, string $field): bool
    {
        $value = $input[$field] ?? null;
        if ($value === null) {
            return false;
        }
        if (! in_array($value, [true, false, 1, 0, '1', '0'], true)) {
            $this->errors[$field][] = __('reservation_ticket.invalid');

            return false;
        }

        return in_array($value, [true, 1, '1'], true);
    }

    /** Shapes are checked here with localized keys; TicketFares then computes, so only arithmetic overflow can remain. */
    private function fares(array $input): ?array
    {
        $before = $this->errors;
        $mode = $this->choice($input, 'fare_mode', TicketFares::MODES);
        $counts = $this->counts($input);
        $amounts = $mode === 'total_only' ? ['total_sale_amount', 'total_cost_amount'] : [];
        if ($mode === 'per_category') {
            foreach (TicketFares::CATEGORIES as $category) {
                if ($counts[$category.'_count'] !== 0) {
                    array_push($amounts, $category.'_unit_sale_amount', $category.'_unit_cost_amount');
                }
            }
        }
        $fareInput = ['fare_mode' => $mode] + $counts;
        foreach ($amounts as $field) {
            $fareInput[$field] = $this->money($input, $field);
        }
        if ($this->errors !== $before) {
            return null;
        }

        try {
            return TicketFares::calculate($fareInput);
        } catch (InvalidArgumentException) {
            $this->errors['fares'][] = __('reservation_ticket.fare_overflow');

            return null;
        }
    }

    /**
     * Refund result = refund_from_supplier - refund_to_customer. TicketFares' exact total_only difference is reused with
     * the supplier refund as its internal sale operand and the customer refund as its cost operand; those operands are
     * not returned as fares, so a refund carries zero ordinary totals and no per-person lines.
     */
    private function refund(array $input): ?array
    {
        $before = $this->errors;
        $counts = $this->counts($input);
        $toCustomer = $this->money($input, 'refund_to_customer');
        $fromSupplier = $this->money($input, 'refund_from_supplier');
        if ($this->errors !== $before) {
            return null;
        }

        // Two bounded amounts cannot overflow their difference, so no fare_overflow path exists here.
        $result = TicketFares::calculate(['fare_mode' => 'total_only', 'total_sale_amount' => $fromSupplier, 'total_cost_amount' => $toCustomer] + $counts);

        return ['refund_to_customer' => $result['total_cost_amount'], 'refund_from_supplier' => $result['total_sale_amount']]
            + array_replace($result, ['total_sale_amount' => '0.000', 'total_cost_amount' => '0.000']);
    }

    /** @return array<string, ?int> keyed by {category}_count; an all-zero total is reported on adult_count. */
    private function counts(array $input): array
    {
        $counts = [];
        foreach (TicketFares::CATEGORIES as $category) {
            $counts[$category.'_count'] = $this->count($input, $category.'_count');
        }
        if (! in_array(null, $counts, true) && array_sum($counts) === 0) {
            $this->errors['adult_count'][] = __('reservation_ticket.passengers_required');
        }

        return $counts;
    }

    private function count(array $input, string $field): ?int
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $this->errors[$field][] = __('reservation_ticket.required');

            return null;
        }
        if (is_int($value) && $value >= 0 && $value <= 999_999_999_999_999_999) {
            return $value;
        }
        // Up to 18 digits, the TicketFares count bound derived from the amount range.
        if (! is_string($value) || preg_match('/\A(0|[1-9][0-9]{0,17})\z/', $value) !== 1) {
            $this->errors[$field][] = __('reservation_ticket.count');

            return null;
        }

        return (int) $value;
    }

    /** Exact non-negative DECIMAL(18,3) text; floats are refused so no binary rounding enters the fare. */
    private function money(array $input, string $field): ?string
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $this->errors[$field][] = __('reservation_ticket.required');

            return null;
        }
        if (is_int($value) && $value >= 0) {
            $value = (string) $value;
        }
        if (! is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,3})?\z/', $value) !== 1) {
            $this->errors[$field][] = __('reservation_ticket.money');

            return null;
        }

        return $value;
    }
}
