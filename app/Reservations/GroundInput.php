<?php

namespace App\Reservations;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * Pure normalization of the internal ground transport create fields (RESERVATIONS_WORKFLOW_SPEC ground, D-075/D-076).
 * No database: supplier activity/existence and the audited loss belong to GroundCreation. Public ID, creator,
 * department, profit, version and supplier snapshots are never accepted. Payment, customer, currency and text bounds
 * are the ticket rules, except route text uses its TEXT byte limit; no fare mode, passenger counts, PNR or refund field
 * exists here. Nothing is truncated.
 */
final class GroundInput
{
    /** The pre-trip reminder is chosen explicitly; there is no implicit default. */
    public const REMINDER_OFFSETS = [12, 24];

    public const FIELDS = [
        'payment_status', 'cash_location', 'customer_type', 'customer_name', 'agent_rep_name', 'passenger_name',
        'supplier_id', 'currency', 'origin_location', 'destination_location', 'trip_datetime', 'reminder_offset_hours',
        'total_sale_amount', 'total_cost_amount', 'notes', 'loss_confirmed',
    ];

    /** The TicketInput pattern: joiners stay valid in names, other format/control/private/unassigned characters are refused. */
    private const UNSAFE = '/(?![\x{200C}\x{200D}])[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u';

    private array $errors = [];

    /**
     * @return array<string, mixed> canonical scalars; trip_at_utc as Y-m-d H:i:s; amounts as exact 3-decimal strings;
     *                              server profit_amount/is_loss and the loss_confirmed flag (never stored on the row)
     */
    public function normalize(array $input): array
    {
        $this->errors = [];
        foreach (array_keys($input) as $key) {
            if (! in_array($key, self::FIELDS, true)) {
                $this->errors[(string) $key][] = __('reservation_ground.unknown_field');
            }
        }
        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }

        $payment = $this->choice($input, 'payment_status', TicketInput::PAYMENT_STATUSES);
        $customerType = $this->choice($input, 'customer_type', TicketInput::CUSTOMER_TYPES);
        $values = [
            'payment_status' => $payment,
            // Installment discards a retained hidden cash location; without a valid payment only its shape is judged.
            'cash_location' => $payment === 'installment' ? null : ($payment === 'cash_payment'
                ? $this->choice($input, 'cash_location', TicketInput::CASH_LOCATIONS)
                : $this->optionalChoice($input, 'cash_location', TicketInput::CASH_LOCATIONS)),
            'customer_type' => $customerType,
            // An agency may keep its own customer name; the agent name never replaces it.
            'customer_name' => $this->line($input, 'customer_name', $customerType === 'cash_customer'),
            'agent_rep_name' => $customerType === 'cash_customer' ? null : $this->line($input, 'agent_rep_name', $customerType === 'agent_representative'),
            'passenger_name' => $this->line($input, 'passenger_name', true),
            'supplier_id' => $this->id($input, 'supplier_id'),
            'currency' => $this->choice($input, 'currency', TicketInput::CURRENCIES),
            'origin_location' => $this->route($input, 'origin_location'),
            'destination_location' => $this->route($input, 'destination_location'),
            'trip_at_utc' => $this->tripAt($input, 'trip_datetime'),
            'reminder_offset_hours' => $this->reminder($input, 'reminder_offset_hours'),
            'total_sale_amount' => $this->money($input, 'total_sale_amount'),
            'total_cost_amount' => $this->money($input, 'total_cost_amount'),
            'notes' => $this->notes($input, 'notes'),
        ];
        if ($values['origin_location'] !== null && $values['destination_location'] !== null
            && $this->routeKey($values['origin_location']) === $this->routeKey($values['destination_location'])) {
            $this->errors['destination_location'][] = __('reservation_ground.same_route');
        }
        $confirmed = $this->confirmation($input, 'loss_confirmed');
        $profit = null;
        if ($values['total_sale_amount'] !== null && $values['total_cost_amount'] !== null) {
            // Two bounded non-negative amounts cannot overflow their difference.
            $profit = $this->thousandths($values['total_sale_amount']) - $this->thousandths($values['total_cost_amount']);
            if ($profit < 0 && $confirmed === false) {
                $this->errors['loss_confirmed'][] = __('reservation_ground.loss_confirmation_required');
            }
        }

        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }

        return $values + ['profit_amount' => $this->format($profit), 'is_loss' => $profit < 0, 'loss_confirmed' => $confirmed];
    }

    /**
     * Route identity: compatibility forms, spacing and case only. Letter variants such as Arabic hamza forms or
     * transliterations stay distinct, so different legitimate places are never merged.
     */
    private function routeKey(string $value): string
    {
        return mb_strtolower($this->collapse(Normalizer::normalize($value, Normalizer::FORM_KC)), 'UTF-8');
    }

    /** No inherited route length is established; use the TEXT storage bound rather than a new name-length business cap. */
    private function route(array $input, string $field): ?string
    {
        $route = $this->line($input, $field, true, TicketInput::NOTES_MAX_BYTES);
        if ($route !== null && strlen($route) > TicketInput::NOTES_MAX_BYTES) {
            $this->errors[$field][] = __('reservation_ground.route_too_long', ['max' => TicketInput::NOTES_MAX_BYTES]);

            return null;
        }

        return $route;
    }

    private function absent(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    private function choice(array $input, string $field, array $allowed): ?string
    {
        if ($this->absent($input[$field] ?? null)) {
            $this->errors[$field][] = __('reservation_ground.required');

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
            $this->errors[$field][] = __('reservation_ground.invalid');

            return null;
        }

        return $value;
    }

    /** Positive ID shape only; whether the supplier exists and is active is checked by the create command. */
    private function id(array $input, string $field): ?int
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $this->errors[$field][] = __('reservation_ground.required');

            return null;
        }
        if (is_int($value) && $value > 0) {
            return $value;
        }
        $max = (string) PHP_INT_MAX;
        if (! is_string($value) || preg_match('/\A[1-9][0-9]{0,18}\z/', $value) !== 1
            || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
            $this->errors[$field][] = __('reservation_ground.invalid');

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

    /** Safe one-line UTF-8, collapsed spacing and original case; names use NAME_MAX, routes their TEXT storage bound. */
    private function line(array $input, string $field, bool $required, int $maxCharacters = TicketInput::NAME_MAX): ?string
    {
        $value = $input[$field] ?? null;
        if ($value !== null && (! is_string($value) || ! $this->isSafe($value))) {
            $this->errors[$field][] = __('reservation_ground.invalid');

            return null;
        }
        $clean = $value === null ? '' : $this->collapse($value);
        if ($clean === '') {
            if ($required) {
                $this->errors[$field][] = __('reservation_ground.required');
            }

            return null;
        }
        if (mb_strlen($clean, 'UTF-8') > $maxCharacters) {
            $this->errors[$field][] = __('reservation_ground.too_long', ['max' => $maxCharacters]);

            return null;
        }

        return $clean;
    }

    /** Optional multi-line notes: line endings become \n, each line cleaned like one-line text, blank edges dropped. */
    private function notes(array $input, string $field): ?string
    {
        $value = $input[$field] ?? null;
        if ($value !== null && ! is_string($value)) {
            $this->errors[$field][] = __('reservation_ground.invalid');

            return null;
        }
        $lines = preg_split('/\r\n|\r|\n/', str_replace("\t", ' ', $value ?? ''));
        foreach ($lines as $line) {
            if (! $this->isSafe($line)) {
                $this->errors[$field][] = __('reservation_ground.invalid');

                return null;
            }
        }
        $clean = trim(implode("\n", array_map(fn (string $line): string => $this->collapse($line), $lines)), "\n");
        if (strlen($clean) > TicketInput::NOTES_MAX_BYTES) {
            $this->errors[$field][] = __('reservation_ground.notes_too_long', ['max' => TicketInput::NOTES_MAX_BYTES]);

            return null;
        }

        return $clean === '' ? null : $clean;
    }

    /** Strict Damascus YYYY-MM-DDTHH:MM; the round trip refuses rolled-over or nonexistent local times. No past/future rule. */
    private function tripAt(array $input, string $field): ?string
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $this->errors[$field][] = __('reservation_ground.required');

            return null;
        }
        $local = is_string($value) && preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}\z/', $value) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone(TicketInput::TIMEZONE))
            : false;
        if ($local === false || $local->format('Y-m-d\TH:i') !== $value) {
            $this->errors[$field][] = __('reservation_ground.datetime');

            return null;
        }

        $utc = $local->setTimezone(new DateTimeZone('UTC'));
        // A valid local year1000 can cross below MariaDB's DATETIME lower bound when converted to UTC.
        if ((int) $utc->format('Y') < 1000) {
            $this->errors[$field][] = __('reservation_ground.datetime');

            return null;
        }

        return $utc->format('Y-m-d H:i:s');
    }

    private function reminder(array $input, string $field): ?int
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $this->errors[$field][] = __('reservation_ground.required');

            return null;
        }
        foreach (self::REMINDER_OFFSETS as $offset) {
            if ($value === $offset || $value === (string) $offset) {
                return $offset;
            }
        }
        $this->errors[$field][] = __('reservation_ground.reminder_offset');

        return null;
    }

    private function confirmation(array $input, string $field): bool
    {
        $value = $input[$field] ?? null;
        if ($value === null) {
            return false;
        }
        if (! in_array($value, [true, false, 1, 0, '1', '0'], true)) {
            $this->errors[$field][] = __('reservation_ground.invalid');

            return false;
        }

        return in_array($value, [true, 1, '1'], true);
    }

    /** Exact non-negative DECIMAL(18,3) text, returned canonical (three decimals); floats and exponents are refused. */
    private function money(array $input, string $field): ?string
    {
        $value = $input[$field] ?? null;
        if ($this->absent($value)) {
            $this->errors[$field][] = __('reservation_ground.required');

            return null;
        }
        if (is_int($value) && $value >= 0) {
            $value = (string) $value;
        }
        if (! is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,3})?\z/', $value) !== 1) {
            $this->errors[$field][] = __('reservation_ground.money');

            return null;
        }

        return $this->format($this->thousandths($value));
    }

    private function thousandths(string $value): int
    {
        [$whole, $fraction] = explode('.', $value.'.', 3);

        return (int) $whole * 1000 + (int) str_pad($fraction, 3, '0');
    }

    private function format(?int $thousandths): ?string
    {
        if ($thousandths === null) {
            return null;
        }
        $absolute = abs($thousandths);

        return ($thousandths < 0 ? '-' : '').intdiv($absolute, 1000).'.'.str_pad((string) ($absolute % 1000), 3, '0', STR_PAD_LEFT);
    }
}
