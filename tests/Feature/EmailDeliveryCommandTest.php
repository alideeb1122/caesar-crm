<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailDeliveryCommandTest extends TestCase
{
    public function test_live_email_command_is_hard_locked_without_network_or_database_work(): void
    {
        DB::shouldReceive('connection')->never();
        Mail::shouldReceive('mailer')->never();
        $this->artisan('identity:deliver-email-verifications')
            ->expectsOutputToContain('email_delivery_receiver_not_ready')
            ->assertExitCode(1);
    }
}
