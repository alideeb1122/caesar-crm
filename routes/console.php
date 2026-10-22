<?php

use Illuminate\Support\Facades\Schedule;

// Each delivery command leases its own bounded rows; expired uncertain outcomes are never resent.
Schedule::command('identity:deliver-email-verifications --limit=10')->everyMinute()->environments(['staging']);
Schedule::command('identity:deliver-staff-email-verifications --limit=10')->everyMinute()->environments(['staging']);
// Row leases already prevent double sends; the cache mutex only skips a redundant overlapping run.
Schedule::command('identity:deliver-password-recovery --limit=10')->everyMinute()->environments(['staging'])->withoutOverlapping(10);
Schedule::command('finance:deliver-notifications --limit=10')->everyMinute()->environments(['staging'])->withoutOverlapping(10);
