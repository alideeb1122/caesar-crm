<?php

namespace App\Identity;

final class StaffEmailDelivery
{
    public function __construct(private readonly StaffFirstLogin $setup, private readonly RecoveryEmailDelivery $delivery) {}

    /** @return array{completed: int, cancelled: int, unknown: int} */
    public function deliverDue(int $limit = 10): array
    {
        return $this->delivery->deliverDue(StaffEmailVerification::EVENT, $this->setup->pendingStaff(), '/staff/first-login/email/verify', $limit);
    }
}
