<?php

namespace App\Identity;

final class FirstOwnerEmailDelivery
{
    public function __construct(private readonly FirstOwnerOnboarding $onboarding, private readonly RecoveryEmailDelivery $delivery) {}

    /** @return array{completed: int, cancelled: int, unknown: int} */
    public function deliverDue(int $limit = 10): array
    {
        return $this->delivery->deliverDue('identity.recovery_email_verification', $this->onboarding->pendingOwner(), '/onboarding/email/verify', $limit);
    }
}
