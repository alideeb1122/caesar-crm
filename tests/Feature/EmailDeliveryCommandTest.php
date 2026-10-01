<?php

namespace Tests\Feature;

use Tests\TestCase;

class EmailDeliveryCommandTest extends TestCase
{
    public function test_live_email_command_is_hard_locked_without_network_or_database_work(): void
    {
        $this->artisan('identity:deliver-email-verifications')
            ->expectsOutputToContain('email_delivery_receiver_not_ready')
            ->assertExitCode(1);
    }
}
