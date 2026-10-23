<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// Each delivery command leases its own bounded rows; expired uncertain outcomes are never resent.
Schedule::command('identity:deliver-email-verifications --limit=10')->everyMinute()->environments(['staging']);
Schedule::command('identity:deliver-staff-email-verifications --limit=10')->everyMinute()->environments(['staging']);
// Row leases already prevent double sends; the cache mutex only skips a redundant overlapping run.
Schedule::command('identity:deliver-password-recovery --limit=10')->everyMinute()->environments(['staging'])->withoutOverlapping(10);
Schedule::command('finance:deliver-notifications --limit=10')->everyMinute()->environments(['staging'])->withoutOverlapping(10);

// D-255 pre-deploy check, read-only: open change requests on a version the head never initially approved can no longer be
// decided; they need a human decision, never a silent bypass. Lists public IDs only and fails when any exist.
Artisan::command('visa:legacy-open-changes', function (): int {
    $rows = DB::connection('mariadb')->table('visa_active_review_guards as g')->join('visa_change_requests as c', 'c.id', '=', 'g.change_request_id')
        ->join('visa_requests as r', 'r.id', '=', 'g.visa_request_id')
        ->join('visa_request_versions as v', fn ($join) => $join->on('v.visa_request_id', '=', 'r.id')->on('v.version_number', '=', 'r.current_version'))
        ->whereNull('v.locked_at')->orderBy('r.public_id')->get(['r.public_id', 'c.state', 'c.base_version']);
    foreach ($rows as $row) {
        $this->line($row->public_id.' '.$row->state.' v'.$row->base_version);
    }
    $this->info('open legacy change requests before initial approval: '.$rows->count());

    return $rows->isEmpty() ? 0 : 1;
})->purpose('Read-only: list open change requests on versions never initially approved (D-255)');
