<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Validation\ValidationException;

final class FirstOwnerActivationProgress
{
    public function __construct(private readonly FirstOwnerOnboarding $onboarding, private readonly FirstOwnerTotp $totp) {}

    /** Display a next step only: POST services independently recheck all requirements. */
    public function phase(Session $session): string
    {
        $id = $this->onboarding->ownerId($session);
        $owner = $this->onboarding->pendingOwner()->where('users.id', $id)->first();
        if ($owner === null) {
            $this->onboarding->forget($session);
            throw ValidationException::withMessages(['onboarding' => __('onboarding.reauthenticate')]);
        }
        $this->onboarding->assertProof($session, $owner);
        if ((int) $owner->must_change_password !== 0) {
            return 'password';
        }
        if ($owner->recovery_email_verified_at === null) {
            return 'email';
        }

        return $this->totp->status($session);
    }
}
