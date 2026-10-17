<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordRecoveryCommandTest extends TestCase
{
    #[DataProvider('invalidLimits')]
    public function test_invalid_limit_refuses_without_network_or_database_work(string $limit): void
    {
        DB::shouldReceive('connection')->never();
        Mail::shouldReceive('mailer')->never();
        $this->artisan('identity:deliver-password-recovery', ['--limit' => $limit])
            ->expectsOutputToContain('email_delivery_invalid_limit')
            ->assertExitCode(1);
    }

    public static function invalidLimits(): array
    {
        return [['0'], ['101'], ['invalid'], ['1.5'], ['-1']];
    }

    public function test_recovery_delivery_is_bounded_every_minute_on_staging_only_without_overlap(): void
    {
        $this->app->make(Kernel::class)->bootstrap();
        $events = array_values(array_filter(app(Schedule::class)->events(), fn ($event) => str_contains($event->command ?? '', 'identity:deliver-password-recovery')));
        $this->assertCount(1, $events);
        $this->assertStringContainsString('--limit=10', $events[0]->command);
        $this->assertSame('* * * * *', $events[0]->expression);
        $this->assertTrue($events[0]->withoutOverlapping);
        $this->assertTrue($events[0]->runsInEnvironment('staging'));
        $this->assertFalse($events[0]->runsInEnvironment('production'));
        $this->assertFalse($events[0]->runsInEnvironment('local'));
    }
}
