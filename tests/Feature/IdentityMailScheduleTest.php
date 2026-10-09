<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Tests\TestCase;

class IdentityMailScheduleTest extends TestCase
{
    public function test_verification_delivery_is_bounded_every_minute_on_staging_only(): void
    {
        $this->app->make(Kernel::class)->bootstrap();
        $events = app(Schedule::class)->events();
        $deliveries = array_values(array_filter($events, fn ($event) => str_contains($event->command ?? '', 'identity:deliver-')));
        $this->assertCount(2, $deliveries);
        foreach ($deliveries as $event) {
            $this->assertStringContainsString('--limit=10', $event->command);
            $this->assertSame('* * * * *', $event->expression);
            $this->assertTrue($event->runsInEnvironment('staging'));
            $this->assertFalse($event->runsInEnvironment('production'));
            $this->assertFalse($event->runsInEnvironment('local'));
        }
    }
}
