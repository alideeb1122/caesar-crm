<?php

use Illuminate\Support\Facades\Schedule;

// Each delivery command leases its own bounded rows; expired uncertain outcomes are never resent.
Schedule::command('identity:deliver-email-verifications --limit=10')->everyMinute()->environments(['staging']);
Schedule::command('identity:deliver-staff-email-verifications --limit=10')->everyMinute()->environments(['staging']);
