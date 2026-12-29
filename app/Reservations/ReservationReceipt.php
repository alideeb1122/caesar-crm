<?php

namespace App\Reservations;

use App\Visa\VisaRequestInput;
use Illuminate\Validation\ValidationException;

trait ReservationReceipt
{
    private function receipt(array $input, ?string $payment, bool $allowLegacy): array
    {
        $location = $method = $channel = null;
        if ($payment === 'cash_payment') {
            $location = $this->choice($input, 'cash_location', TicketInput::CASH_LOCATIONS);
            $routes = VisaRequestInput::CASH_DETAILS[$location] ?? [];
            if (! $allowLegacy || ! $this->absent($input['cash_method'] ?? null)) {
                $method = $this->choice($input, 'cash_method', array_keys($routes));
            }
            $channels = $routes[$method] ?? [];
            $channel = $channels === [] ? $this->optionalChoice($input, 'cash_channel', [])
                : $this->choice($input, 'cash_channel', $channels);
        } elseif ($payment === null) {
            $this->optionalChoice($input, 'cash_location', TicketInput::CASH_LOCATIONS);
        }

        return ['cash_location' => $location, 'cash_method' => $method, 'cash_channel' => $channel];
    }

    public static function paymentChoices(?string $original = null): array
    {
        $labels = __('visa_request_ui.payment_statuses');
        $choices = ['cash_payment' => $labels['cash_customer'], 'on_account' => $labels['on_account']];
        if ($original === 'installment') {
            $choices['installment'] = $labels['installment'];
        }

        return $choices;
    }

    /** Called after checking for an exact replay, before creating or correcting a record. */
    public static function requireReceipt(array $values, ?object $original = null): void
    {
        if ($values['payment_status'] === 'installment' && $original?->payment_status !== 'installment') {
            throw ValidationException::withMessages(['payment_status' => [__('reservation_ticket.invalid')]]);
        }
        if ($values['payment_status'] !== 'cash_payment' || $values['cash_method'] !== null) {
            return;
        }
        if ($original !== null && $original->payment_status === 'cash_payment' && $original->cash_method === null
            && $original->cash_channel === null && $original->cash_location === $values['cash_location']) {
            return;
        }

        throw ValidationException::withMessages(['cash_method' => [__('reservation_ticket.required')]]);
    }
}
