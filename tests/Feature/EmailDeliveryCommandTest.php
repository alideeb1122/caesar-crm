<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmailDeliveryCommandTest extends TestCase
{
    #[DataProvider('invalidLimits')]
    public function test_invalid_limit_refuses_without_network_or_database_work(string $limit): void
    {
        DB::shouldReceive('connection')->never();
        Mail::shouldReceive('mailer')->never();
        $this->artisan('identity:deliver-email-verifications', ['--limit' => $limit])
            ->expectsOutputToContain('email_delivery_invalid_limit')
            ->assertExitCode(1);
    }

    public static function invalidLimits(): array
    {
        return [['0'], ['101'], ['invalid']];
    }
}
