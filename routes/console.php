<?php

use App\Attendance\AttendanceMaintenance;
use App\Attendance\AttendanceReminders;
use App\Attendance\Exports\AttendanceExportWorker;
use App\Calendar\GoogleMeet\GoogleMeetSync;
use App\DepartmentFiles\DepartmentFileScans;
use App\Identity\EligibilityHistory;
use App\Reservations\GroundFinancePreparation;
use App\Reservations\GroundReminders;
use App\Reservations\ReservationAttachmentCleanup;
use App\Reservations\ReservationAttachmentOffload;
use App\Reservations\ReservationAttachmentStore;
use App\Reservations\TicketFinancePreparation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// Each delivery command leases its own bounded rows; expired uncertain outcomes are never resent.
Schedule::command('identity:deliver-email-verifications --limit=10')->everyMinute()->environments(['staging']);
Schedule::command('identity:deliver-staff-email-verifications --limit=10')->everyMinute()->environments(['staging']);
// Row leases already prevent double sends; the cache mutex only skips a redundant overlapping run.
Schedule::command('identity:deliver-password-recovery --limit=10')->everyMinute()->environments(['staging'])->withoutOverlapping(10);
// Air ticket notices wait without a due time until every frozen file is genuinely available; this only sets that time.
Schedule::command('finance:prepare-ticket-notices --limit=10')->everyMinute()->environments(['staging'])->withoutOverlapping(10);
// Ground notices with files wait the same way; a ground notice without files is due at creation.
Schedule::command('finance:prepare-ground-notices --limit=10')->everyMinute()->environments(['staging'])->withoutOverlapping(10);
Schedule::command('finance:deliver-notifications --limit=10')->everyMinute()->environments(['staging'])->withoutOverlapping(10);
// Ground pre-trip reminders go to the internal notification center only; no SMTP, push or page visit is involved.
Schedule::command('reservations:ground-reminders --limit=25')->everyMinute()->environments(['staging'])->withoutOverlapping(10);
// D-274 closures lock each user row like any clock or HR change; the cache mutex only skips a redundant overlapping run.
Schedule::command('attendance:close-overdue --limit=25')->everyMinute()->environments(['staging'])->withoutOverlapping(10);
// Missing clock-in reminders lock each user row like a clock command; the unique day key prevents a second reminder.
Schedule::command('attendance:missing-checkin --limit=25')->everyMinute()->environments(['staging'])->withoutOverlapping(10);
// Manual attendance exports: request leases already prevent a double attempt; the mutex only skips an overlapping run.
Schedule::command('attendance:exports --limit=5')->everyMinute()->environments(['staging'])->withoutOverlapping(20);
// CAL-GOOGLE-MEET: link claims already prevent a double Google call; the mutex only skips an overlapping run.
Schedule::command('calendar:google-meet-sync --limit=10')->everyMinute()->environments(['staging'])->withoutOverlapping(10);
// RES-B2-30: background offload and storage health every 15 minutes while B2 is enabled; the named lock bounds overlap.
Schedule::command('reservations:attachments-offload --limit=50')->everyFifteenMinutes()->environments(['staging'])
    ->when(fn (): bool => config('reservations.b2.enabled') === true)->withoutOverlapping(30);
// RES-B2-30: hourly through the first Damascus day of each month, bounded batches; nothing runs while the cleanup flag is off.
Schedule::command('reservations:attachments-cleanup --limit=100 --execute')->cron('0 * 1 * *')->timezone(ReservationAttachmentCleanup::TIMEZONE)
    ->environments(['staging'])->when(fn (): bool => config('reservations.attachment_cleanup_enabled') === true)->withoutOverlapping(60);

// Pre-deploy check, read-only, same name as under D-255. S14 lets an open change on a never-locked version be decided again, so
// only open change requests that VisaChangeEligibility still refuses are stranded: an unlocked current version after a lock,
// or a locked one without the historical initial-approval notice. They need a human decision, never a silent bypass.
// Lists public IDs only and fails when any exist.
Artisan::command('visa:legacy-open-changes', function (): int {
    $rows = DB::connection('mariadb')->table('visa_active_review_guards as g')->join('visa_change_requests as c', 'c.id', '=', 'g.change_request_id')
        ->join('visa_requests as r', 'r.id', '=', 'g.visa_request_id')
        ->join('visa_request_versions as v', fn ($join) => $join->on('v.visa_request_id', '=', 'r.id')->on('v.version_number', '=', 'r.current_version'))
        ->where(fn ($stranded) => $stranded
            ->where(fn ($unlocked) => $unlocked->whereNull('v.locked_at')->whereExists(fn ($lock) => $lock->from('visa_request_versions as l')
                ->whereColumn('l.visa_request_id', 'r.id')->whereNotNull('l.locked_at')))
            ->orWhere(fn ($locked) => $locked->whereNotNull('v.locked_at')->whereNotExists(fn ($notice) => $notice->from('finance_notifications as n')
                ->whereColumn('n.visa_request_id', 'r.id')->where('n.event_type', 'request')->whereColumn('n.record_version', 'v.version_number')
                ->whereColumn('n.created_at', 'v.locked_at'))))
        ->orderBy('r.public_id')->get(['r.public_id', 'c.state', 'c.base_version']);
    foreach ($rows as $row) {
        $this->line($row->public_id.' '.$row->state.' v'.$row->base_version);
    }
    // The count line stays verbatim for existing read-only verifiers; it now counts only the stranded requests above.
    $this->info('open legacy change requests before initial approval: '.$rows->count());

    return $rows->isEmpty() ? 0 : 1;
})->purpose('Read-only: list open change requests VisaChangeEligibility can no longer decide (S14)');

// FIN-WORKSPACE (D-210): administrative file versions become usable only through a scanner verdict. With no scanner bound the
// command reports every version as still pending and changes nothing; it is not scheduled until a real scanner is selected.
// Versions stored unscanned under the Staging exception (D-282) are pending too, so a later real verdict still decides them.
Artisan::command('department-files:scan {--limit=20}', function (DepartmentFileScans $scans): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    if ($limit === false) {
        $this->error('limit must be 1-100');

        return 1;
    }
    $counts = $scans->run($limit);
    $this->info('available: '.$counts['available'].', rejected: '.$counts['rejected'].', still pending: '.$counts['pending']);

    return 0;
})->purpose('Scan pending administrative file versions with the bound scanner');

// Bounded, idempotent: never scans, marks files clean, opens an attempt or sends mail.
Artisan::command('finance:prepare-ticket-notices {--limit=10}', function (TicketFinancePreparation $preparation): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    if ($limit === false) {
        $this->error('limit must be 1-100');

        return 1;
    }
    $counts = $preparation->prepare($limit);
    $this->info('prepared: '.$counts['prepared'].', still waiting for files: '.$counts['waiting']);

    return 0;
})->purpose('Set the due time of air ticket finance notices whose frozen files are all available');

// Bounded, idempotent: never scans, marks files clean, opens an attempt or sends mail.
Artisan::command('finance:prepare-ground-notices {--limit=10}', function (GroundFinancePreparation $preparation): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    if ($limit === false) {
        $this->error('limit must be 1-100');

        return 1;
    }
    $counts = $preparation->prepare($limit);
    $this->info('prepared: '.$counts['prepared'].', still waiting for files: '.$counts['waiting']);

    return 0;
})->purpose('Set the due time of ground transport finance notices whose frozen files are all available');

// Bounded, idempotent: plans missing current-version reminders, then emits due ones to the internal inbox. Never sends mail
// or push. Planning and emission each take at most --limit rows; a failure is reported after the rest of the batch ran.
Artisan::command('reservations:ground-reminders {--limit=10}', function (GroundReminders $reminders): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    if ($limit === false) {
        $this->error('limit must be 1-100');

        return 1;
    }
    // A planning failure never holds back due reminders; it is still reported once emission ran.
    try {
        $planned = $reminders->reconcile($limit);
    } catch (Throwable $error) {
        $failure = $error;
    }
    $due = $reminders->deliverDue($limit);
    if (isset($failure)) {
        throw $failure;
    }
    $this->info('planned: '.$planned['planned'].', past trips: '.$planned['passed'].', notified: '.$due['notified']
        .', trip passed: '.$due['trip_passed'].', superseded: '.$due['superseded'].', skipped: '.$due['skipped']);

    return 0;
})->purpose('Plan and emit ground transport pre-trip reminders to the internal notification center');

// RES-B2-30: one random synthetic object outside the attachment key space (put, head, get, presign, version-specific delete);
// never a real file. Prints step outcomes and AWS error codes only, never credentials, endpoint, bucket or URL.
Artisan::command('reservations:attachments-storage-check', function (ReservationAttachmentStore $store): int {
    $this->line('b2 enabled for new files: '.(config('reservations.b2.enabled') === true ? 'yes' : 'no'));
    $steps = $store->check();
    foreach ($steps as $step) {
        $this->line($step['step'].': '.($step['ok'] ? 'ok' : 'failed ('.$step['detail'].')'));
    }

    return collect($steps)->every(fn (array $step): bool => $step['ok']) && count($steps) > 1 ? 0 : 1;
})->purpose('Check the private B2 reservation attachment bucket with one synthetic object');

// Local counters and the latest background measurement only. No network calls or file names.
Artisan::command('reservations:attachments-usage', function (): int {
    $db = DB::connection('mariadb');
    $files = $db->table('reservation_attachments')->whereNull('purged_at');
    foreach (['local', 'b2'] as $backend) {
        $this->line($backend.'_bytes='.(int) (clone $files)->where('storage_backend', $backend)->sum('size_bytes'));
    }
    $this->line('pending_bytes='.(int) $files->whereNotNull('offload_pending_at')->sum('size_bytes'));
    $snapshot = $db->table('reservation_storage_state')->where('id', 1)->first();
    $this->line('bucket_bytes='.($snapshot->usage_bytes ?? 'unknown'));
    $this->line('measured_utc='.($snapshot->measured_at ?? 'never'));

    return 0;
})->purpose('Show reservation attachment usage and the latest B2 measurement');

// RES-B2-30: moves local fallback copies to B2 after verifying them, measures the bucket when due and sends Owner storage alerts.
// One MariaDB named lock makes overlapping runs a no-op. Nothing happens while B2 is off.
Artisan::command('reservations:attachments-offload {--limit=50}', function (ReservationAttachmentOffload $offload): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
    if ($limit === false) {
        $this->error('limit must be 1-200');

        return 1;
    }
    $counts = $offload->run($limit);
    $this->info('state: '.$counts['state'].', moved: '.$counts['offloaded'].', skipped: '.$counts['skipped'].', failed: '.$counts['failed']
        .', waiting: '.$counts['backlog']);

    return $counts['failed'] === 0 ? 0 : 1;
})->purpose('Move locally kept reservation attachments to B2 and check its health');

// RES-B2-30: lists earlier months' removable attachment bytes; removes them only with --execute while the cleanup flag is on.
Artisan::command('reservations:attachments-cleanup {--limit=100} {--execute}', function (ReservationAttachmentCleanup $cleanup): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
    if ($limit === false) {
        $this->error('limit must be 1-500');

        return 1;
    }
    $execute = $this->option('execute') === true;
    if ($execute && config('reservations.attachment_cleanup_enabled') !== true) {
        $this->error('reservation attachment cleanup is disabled (RESERVATION_ATTACHMENT_CLEANUP_ENABLED); nothing was removed');

        return 1;
    }
    $counts = $cleanup->run($limit, $execute);
    $this->info(($execute ? '' : 'dry run, nothing removed. ').'before (UTC): '.$counts['cutoff'].', eligible: '.$counts['eligible']
        .', removed: '.$counts['purged'].', failed: '.$counts['failed']);

    return $counts['failed'] === 0 ? 0 : 1;
})->purpose('Remove the stored bytes of earlier months\' reservation attachments, keeping every record and message');

// Bounded, idempotent D-274 closure of sessions open 24 hours; never sends a notice. Refused outside local, testing and staging.
Artisan::command('attendance:close-overdue {--limit=25}', function (AttendanceMaintenance $maintenance): int {
    if (! app()->environment(['local', 'testing', 'staging'])) {
        $this->error('attendance:close-overdue is not enabled in this environment');

        return 1;
    }
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    if ($limit === false) {
        $this->error('limit must be 1-100');

        return 1;
    }
    $counts = $maintenance->closeDue($limit);
    $this->info('closed: '.$counts['closed'].', already reconciled: '.$counts['skipped'].', failed: '.$counts['failed']
        .($counts['reference'] === null ? '' : ', reference: '.$counts['reference']));

    return $counts['failed'] === 0 ? 0 : 1;
})->purpose('Close attendance sessions open 24 hours from their effective start for HR review (D-274)');

// Bounded, idempotent missing clock-in reminders of the current work day, to the internal inbox only (D-121, D-272).
Artisan::command('attendance:missing-checkin {--limit=25}', function (AttendanceReminders $reminders): int {
    if (! app()->environment(['local', 'testing', 'staging'])) {
        $this->error('attendance:missing-checkin is not enabled in this environment');

        return 1;
    }
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    if ($limit === false) {
        $this->error('limit must be 1-100');

        return 1;
    }
    $counts = $reminders->deliverDue($limit);
    $this->info('sent: '.$counts['sent'].', no longer due: '.$counts['skipped'].', failed: '.$counts['failed']
        .($counts['reference'] === null ? '' : ', reference: '.$counts['reference']));

    return $counts['failed'] === 0 ? 0 : 1;
})->purpose('Send due missing clock-in reminders of the current work day to the internal inbox');

// Bounded manual attendance exports: removes expired and abandoned file bytes by exact key, then works due requests under
// their lease. Refused outside local, testing and staging.
Artisan::command('attendance:exports {--limit=5}', function (AttendanceExportWorker $worker): int {
    if (! app()->environment(['local', 'testing', 'staging'])) {
        $this->error('attendance:exports is not enabled in this environment');

        return 1;
    }
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
    if ($limit === false) {
        $this->error('limit must be 1-20');

        return 1;
    }
    $counts = $worker->work($limit);
    $this->info('ready: '.$counts['ready'].', retrying: '.$counts['retrying'].', failed: '.$counts['failed'].', lost claims: '.$counts['lost']
        .', expired: '.$counts['expired'].', files removed: '.$counts['swept'].', errors: '.$counts['errors']
        .($counts['reference'] === null ? '' : ', reference: '.$counts['reference']));

    return $counts['errors'] === 0 ? 0 : 1;
})->purpose('Prepare queued manual attendance exports and remove expired export files');

// CAL-GOOGLE-MEET: bounded retries of due meeting links outside any calendar transaction; a disabled environment changes nothing.
Artisan::command('calendar:google-meet-sync {--limit=10}', function (GoogleMeetSync $sync): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
    if ($limit === false) {
        $this->error('limit must be 1-50');

        return 1;
    }
    $counts = $sync->due($limit);
    $this->info('synced: '.$counts['synced'].', still pending: '.$counts['pending'].', stopped: '.$counts['failed'].', skipped: '.$counts['skipped']);

    return 0;
})->purpose('Create, update or cancel the Google Meet events of due calendar meetings');

// ATT5: explicit, idempotent operator activation of the dated eligibility history; never scheduled or run by a migration.
// It snapshots the state at its own instant only, never an earlier day. Refused outside local, testing and staging.
Artisan::command('attendance:activate-eligibility-history', function (EligibilityHistory $history): int {
    if (! app()->environment(['local', 'testing', 'staging'])) {
        $this->error('attendance:activate-eligibility-history is not enabled in this environment');

        return 1;
    }
    $result = $history->activate();
    $this->info(($result['activated'] ? 'activated at ' : 'already activated at ').$result['activated_at'].' UTC, users: '
        .$result['users'].', departments: '.$result['departments']);

    return 0;
})->purpose('Activate the dated attendance eligibility history from this instant (no backfill)');
