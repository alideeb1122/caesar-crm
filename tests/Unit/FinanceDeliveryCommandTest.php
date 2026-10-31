<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class FinanceDeliveryCommandTest extends TestCase
{
    public function test_worker_failure_is_logged_without_exception_message_or_recipient_data(): void
    {
        // The real delivery worker refuses non-MariaDB contexts before querying or sending.
        config()->set('database.connections.mariadb', ['driver' => 'sqlite', 'database' => ':memory:']);
        Log::spy();

        $this->artisan('finance:deliver-notifications', ['--limit' => 1])
            ->expectsOutput('finance_delivery_unavailable')
            ->assertExitCode(1);

        Log::shouldHaveReceived('error')->once()->with('finance_delivery_unavailable', ['exception' => RuntimeException::class]);
    }

    public function test_invalid_limit_is_reported_without_a_worker_failure_log(): void
    {
        Log::spy();

        $this->artisan('finance:deliver-notifications', ['--limit' => 0])
            ->expectsOutput('finance_delivery_invalid_limit')
            ->assertExitCode(1);

        Log::shouldNotHaveReceived('error');
    }
}
