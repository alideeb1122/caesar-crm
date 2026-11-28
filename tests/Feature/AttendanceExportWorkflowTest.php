<?php

namespace Tests\Feature;

use App\Attendance\AttendanceAccess;
use App\Attendance\Exports\AttendanceExportClaimLost;
use App\Attendance\Exports\AttendanceExportFiles;
use App\Attendance\Exports\AttendanceExportRequests;
use App\Attendance\Exports\AttendanceExportUnavailable;
use App\Attendance\Exports\AttendanceExportWorker;
use App\Identity\EligibilityHistory;
use App\Identity\StaffSessions;
use App\Notifications\NotificationCenter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\AttendanceExportTestCase;
use ZipArchive;

/**
 * ATT6-INTEGRATION request, worker, publication, download, retry, expiry and notices over real logins, real clock commands
 * and MariaDB. Nothing in the domain is mocked; a crashed or stale attempt is reproduced with the exact rows and files a real
 * attempt leaves. The current work day stays pending and unknown figures stay null, as the capture reads them.
 */
class AttendanceExportWorkflowTest extends AttendanceExportTestCase
{
    public function test_a_direct_request_is_idempotent_and_publishes_the_capture_for_its_requester_only(): void
    {
        $this->worked('staff');
        $exports = app(AttendanceExportRequests::class);
        $session = $this->actors['staff']['session'];
        $key = $this->key();
        $input = ['kind' => 'monthly', 'month' => '2026-10', 'format' => 'xlsx'];
        $first = $this->ask($session, $input, false, $key);
        $this->assertSame([false, true], [$first['replayed'], $first['direct']]);
        $this->assertSame(['id' => $first['id'], 'replayed' => true, 'direct' => false], $this->ask($session, $input, false, $key));
        try {
            $this->ask($session, ['format' => 'pdf'] + $input, false, $key);
            $this->fail('A reused key with another payload must be refused.');
        } catch (ValidationException $error) {
            $this->assertSame([__('attendance.idempotency_conflict')], $error->errors()['idempotency_key']);
        }
        $this->assertSame(1, $this->database->table('attendance_export_requests')->count());
        // The worker does not take a request left to its HTTP request during the grace time.
        $this->assertSame(0, app(AttendanceExportWorker::class)->work(5)['ready']);

        $this->assertSame('ready', app(AttendanceExportWorker::class)->runDirect($first['id'], 10.0));
        $row = $this->row($first['id']);
        $this->assertSame(['ready', 'employee', null, 4, $this->utc('2026-10-04 17:00:00'), 1], [$row->state, $row->requester_role, $row->subject_user_id,
            (int) $row->row_count, $row->read_at_utc, (int) $row->attempts]);
        $this->assertSame(604800, (int) $this->database->selectOne('SELECT TIMESTAMPDIFF(SECOND, ready_at, expires_at) AS s FROM attendance_export_requests WHERE id = ?', [$first['id']])->s);
        $file = $exports->download($session, false, $first['id']);
        $this->assertSame(['caesar-attendance-monthly-2026-10.xlsx', 'xlsx'], [$file['name'], $file['format']]);
        $this->assertSame('PK', substr((string) file_get_contents($file['path']), 0, 2));
        $published = $this->database->table('attendance_export_files')->where('request_id', $first['id'])->sole();
        $this->assertSame(['published', $file['bytes'], hash_file('sha256', $file['path'])], [$published->state, (int) $published->bytes, $published->sha256]);
        // The snapshot of the attempt is gone; only the published document remains under its key.
        $this->assertFalse(is_file(app(AttendanceExportFiles::class)->path($published->file_key, 'jsonl')));
        $this->assertSame(['attendance.export_downloaded', 'attendance.export_ready', 'attendance.export_requested'], $this->database->table('audit_events')
            ->where('subject_type', 'attendance_export_request')->where('subject_id', $first['id'])->orderBy('event_type')->pluck('event_type')->all());

        // One ready notice to the requester, in its own inbox; nobody else's center shows it.
        $notice = $this->database->table('notification_events')->where('attendance_export_request_id', $first['id'])->sole();
        $this->assertSame(['attendance_export_ready', $this->staff['department'], null], [$notice->kind, (int) $notice->department_id, $notice->attendance_user_id]);
        $this->assertSame([$this->staff['id']], $this->database->table('user_notifications')->where('notification_event_id', $notice->id)->pluck('recipient_user_id')->map(fn ($id) => (int) $id)->all());
        $center = app(NotificationCenter::class);
        $item = $center->page($session, ['type' => 'attendance', 'status' => null, 'page' => 1])->getCollection()->first();
        $this->assertSame(['attendance_exports.notice_ready', ['staff.attendance.exports.show', ['id' => $first['id']]], 'attendance_exports.open_request'], [$item->title_key, $item->open, $item->open_key]);
        $this->assertSame(['unread_calendar' => 0, 'unread_attendance' => 1, 'unread_total' => 1, 'unread_announcements' => 0, 'latest_announcement' => null], $center->summary($session));
        $this->assertSame('attendance_read', $center->read($session, $item->id));
        $this->assertSame(['unread_calendar' => 0, 'unread_attendance' => 0, 'unread_total' => 0, 'unread_announcements' => 0, 'latest_announcement' => null], $center->summary($session));

        // A colleague, HR and the Owner never see or download it.
        $this->member('colleague', 'employee', $this->staff['department']);
        $this->member('hr', 'hr', $this->department('HR'));
        foreach ([[$this->actors['colleague']['session'], false], [$this->actors['hr']['session'], false], [$this->session, true]] as [$other, $asOwner]) {
            $this->forbidden(fn () => $exports->download($other, $asOwner, $first['id']));
            $this->forbidden(fn () => $exports->show($other, $asOwner, $first['id']));
            $this->assertSame([], $exports->page($other, $asOwner, 1)['rows']);
        }
        $this->assertSame(0, $center->page($this->actors['colleague']['session'], ['type' => null, 'status' => null, 'page' => 1])->total());
    }

    public function test_the_owner_follows_its_export_on_the_reports_pages_only_and_an_employee_has_no_daily_export(): void
    {
        $this->worked('staff');
        $id = $this->ask($this->session, ['kind' => 'daily', 'work_date' => '2026-10-04', 'format' => 'pdf'], true)['id'];
        $this->assertSame('ready', app(AttendanceExportWorker::class)->runDirect($id, 10.0));
        $this->assertSame(['owner', null], [$this->row($id)->requester_role, $this->row($id)->requester_department_id]);
        $this->assertSame(0, $this->database->table('notification_events')->where('attendance_export_request_id', $id)->count());
        $file = app(AttendanceExportRequests::class)->download($this->session, true, $id);
        $this->assertSame('%PDF', substr((string) file_get_contents($file['path']), 0, 4));
        $this->assertSame([$id], array_column(app(AttendanceExportRequests::class)->page($this->session, true, 1)['rows'], 'id'));

        $this->forbidden(fn () => $this->ask($this->actors['staff']['session'], ['kind' => 'daily', 'work_date' => '2026-10-04', 'format' => 'xlsx']));
        $this->forbidden(fn () => $this->ask($this->actors['staff']['session'], ['kind' => 'monthly', 'month' => '2026-10', 'user_id' => '999999', 'format' => 'xlsx']));
        foreach ([['kind' => 'weekly'], ['kind' => 'daily', 'work_date' => '2026-02-30', 'format' => 'pdf'], ['kind' => 'monthly', 'month' => '2026-13', 'format' => 'pdf'],
            ['kind' => 'monthly', 'month' => '2026-10', 'format' => 'docx'], ['kind' => 'monthly', 'month' => '2026-10', 'format' => 'pdf', 'extra' => '1'],
            ['kind' => 'monthly', 'month' => '2026-10', 'format' => 'pdf', 'user_id' => ['1']]] as $input) {
            try {
                $this->ask($this->actors['staff']['session'], $input);
                $this->fail('A malformed export must be refused.');
            } catch (ValidationException $error) {
                $this->assertSame([__('attendance_exports.input_invalid')], $error->errors()['export']);
            }
        }
        $this->assertSame(1, $this->database->table('attendance_export_requests')->count());
    }

    public function test_an_empty_daily_report_exports_and_a_queued_request_waits_for_the_worker(): void
    {
        $this->recorder('department_head');
        $id = $this->ask($this->actors['staff']['session'], ['kind' => 'daily', 'work_date' => '2026-10-03', 'format' => 'xlsx'])['id'];
        $this->assertSame(0, app(AttendanceExportWorker::class)->work(5)['ready']);
        $this->tick(121);
        $counts = app(AttendanceExportWorker::class)->work(5);
        $this->assertSame([1, 0, 0], [$counts['ready'], $counts['failed'], $counts['errors']]);
        $this->assertSame(['ready', 0, 'department_head', $this->staff['department']], [$this->row($id)->state, (int) $this->row($id)->row_count,
            $this->row($id)->requester_role, (int) $this->row($id)->requester_department_id]);
        $this->assertSame('caesar-attendance-daily-2026-10-03.xlsx', app(AttendanceExportRequests::class)->download($this->actors['staff']['session'], false, $id)['name']);
    }

    public function test_a_logged_out_browser_keeps_the_request_but_a_suspended_account_stops_it(): void
    {
        $this->recorder('department_head');
        $first = $this->ask($this->actors['staff']['session'], ['kind' => 'daily', 'work_date' => '2026-10-03', 'format' => 'xlsx'])['id'];
        $second = $this->ask($this->actors['staff']['session'], ['kind' => 'daily', 'work_date' => '2026-10-02', 'format' => 'xlsx'])['id'];
        app(StaffSessions::class)->logout($this->actors['staff']['session']);
        $this->tick(121);
        $this->database->table('attendance_export_requests')->where('id', $second)->update(['available_at' => $this->utc('2026-01-01 00:00:00')]);
        // The worker needs no browser session: only the persisted requester's current account.
        $this->assertSame('ready', app(AttendanceExportWorker::class)->runDirect($first, 10.0));
        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
        $this->assertSame(1, app(AttendanceExportWorker::class)->work(5)['failed']);
        $this->assertSame(['ready', 'failed', 'access_changed'], [$this->row($first)->state, $this->row($second)->state, $this->row($second)->failure_code]);
        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'active']);
    }

    public function test_a_changed_department_stops_the_request_and_the_ceiling_never_widens(): void
    {
        $this->recorder('department_head');
        $this->member('member', 'employee', $this->staff['department']);
        $this->worked('member');
        $before = $this->listing();
        $id = $this->ask($this->actors['staff']['session'], ['kind' => 'daily', 'work_date' => '2026-10-04', 'format' => 'xlsx'])['id'];
        $this->transfer('staff', $this->department('OPS'));
        $this->assertSame('failed', app(AttendanceExportWorker::class)->runDirect($id, 10.0));
        $this->assertSame(['failed', 'access_changed', 0], [$this->row($id)->state, $this->row($id)->failure_code,
            $this->database->table('attendance_export_files')->where('request_id', $id)->whereNull('deleted_at')->count()]);
        $failed = $this->database->table('notification_events')->where('attendance_export_request_id', $id)->sole();
        $this->assertSame(['attendance_export_failed', (int) $this->row($id)->requester_department_id], [$failed->kind, (int) $failed->department_id]);
        // The request is still the requester's to see, but under the new department it can neither be retried nor downloaded.
        $exports = app(AttendanceExportRequests::class);
        $shown = $exports->show($this->actors['staff']['session'], false, $id);
        $this->assertSame([false, false, false], [$shown['current'], $shown['retryable'], $shown['downloadable']]);
        try {
            $exports->retry($this->actors['staff']['session'], false, $id);
            $this->fail('A request made under another department must not be retried.');
        } catch (ValidationException $error) {
            $this->assertSame([__('attendance_exports.retry_unavailable')], $error->errors()['export']);
        }
        $this->assertSame($before, $this->listing());
    }

    public function test_a_crashed_attempt_is_recovered_and_its_exact_files_removed_while_a_stale_claim_publishes_nothing(): void
    {
        $this->worked('staff');
        $files = app(AttendanceExportFiles::class);
        $id = $this->ask($this->actors['staff']['session'], ['kind' => 'monthly', 'month' => '2026-10', 'format' => 'xlsx'])['id'];
        // Exactly what a crashed attempt leaves: its claim, its pending file row and its half-written files.
        $stale = bin2hex(random_bytes(32));
        $key = bin2hex(random_bytes(16));
        $this->database->table('attendance_export_requests')->where('id', $id)->update(['state' => 'processing', 'attempts' => 1, 'claim_token_hash' => hash('sha256', $stale),
            'claim_file_key' => $key, 'lease_expires_at' => $this->utc('2026-10-04 16:59:00')]);
        $this->database->table('attendance_export_files')->insert(['request_id' => $id, 'file_key' => $key, 'format' => 'xlsx', 'state' => 'pending', 'created_at' => $this->utc('2026-10-04 16:58:00')]);
        file_put_contents($files->reserve('jsonl', $key), 'half');
        file_put_contents($files->reserve('xlsx', $key), 'half');
        $sentinel = $this->made[] = $files->reserve('xlsx');
        file_put_contents($sentinel, 'not an export of this request');

        $this->expectClaimLost(fn () => app(AttendanceAccess::class)->asExportRequest($id, $stale, fn () => null));
        $counts = app(AttendanceExportWorker::class)->work(5);
        $this->assertSame([1, 0], [$counts['ready'], $counts['errors']]);
        $this->assertSame(['ready', 2], [$this->row($id)->state, (int) $this->row($id)->attempts]);
        $this->assertSame('abandoned', $this->database->table('attendance_export_files')->where('file_key', $key)->value('state'));
        // The stale claim can no longer act, even under the requester's own current authority.
        $this->expectClaimLost(fn () => app(AttendanceAccess::class)->asExportRequest($id, $stale, fn () => null));
        $this->assertSame(1, app(AttendanceExportWorker::class)->work(5)['swept']);
        $this->assertFalse(is_file($files->path($key, 'jsonl')) || is_file($files->path($key, 'xlsx')));
        $this->assertNotNull($this->database->table('attendance_export_files')->where('file_key', $key)->value('deleted_at'));
        $this->assertSame('not an export of this request', file_get_contents($sentinel));
        $this->assertTrue(is_file(app(AttendanceExportRequests::class)->download($this->actors['staff']['session'], false, $id)['path']));
    }

    public function test_attempts_are_bounded_then_fail_visibly_once_and_a_manual_retry_is_bounded_too(): void
    {
        $this->worked('staff');
        $session = $this->actors['staff']['session'];
        $exports = app(AttendanceExportRequests::class);
        $id = $this->ask($session, ['kind' => 'monthly', 'month' => '2026-10', 'format' => 'xlsx'])['id'];
        $this->database->table('attendance_export_requests')->where('id', $id)->update(['state' => 'processing', 'attempts' => 3, 'claim_token_hash' => hash('sha256', 'x'),
            'claim_file_key' => str_repeat('a', 32), 'lease_expires_at' => $this->utc('2026-10-04 16:00:00')]);
        $this->assertSame(1, app(AttendanceExportWorker::class)->work(5)['failed']);
        $this->assertSame(['failed', 'export_failed'], [$this->row($id)->state, $this->row($id)->failure_code]);
        $this->assertSame('failure', $this->database->table('audit_events')->where('event_type', 'attendance.export_failed')->where('subject_id', $id)->value('result'));
        $this->assertSame(1, $this->database->table('notification_events')->where('attendance_export_request_id', $id)->count());

        $this->assertSame('queued', $exports->retry($session, false, $id));
        $this->assertSame('already', $exports->retry($session, false, $id));
        $this->assertSame([0, 1], [(int) $this->row($id)->attempts, (int) $this->row($id)->retries]);
        $this->assertSame(1, app(AttendanceExportWorker::class)->work(5)['ready']);
        $this->assertSame(['attendance_export_failed', 'attendance_export_ready'], $this->database->table('notification_events')
            ->where('attendance_export_request_id', $id)->orderBy('kind')->pluck('kind')->all());
        try {
            $exports->retry($session, false, $id);
            $this->fail('A ready export is not retried.');
        } catch (ValidationException $error) {
            $this->assertSame([__('attendance_exports.retry_unavailable')], $error->errors()['export']);
        }
        $this->database->table('attendance_export_requests')->where('id', $id)->update(['state' => 'failed', 'failure_code' => 'export_failed', 'finished_at' => $this->row($id)->updated_at,
            'ready_at' => null, 'expires_at' => null, 'read_at_utc' => null, 'row_count' => null, 'retries' => 3]);
        $this->assertFalse($exports->show($session, false, $id)['retryable']);
    }

    public function test_a_pdf_that_would_not_fit_in_memory_is_refused_rather_than_cut(): void
    {
        $this->worked('staff');
        $before = $this->listing();
        $id = $this->ask($this->actors['staff']['session'], ['kind' => 'monthly', 'month' => '2026-10', 'format' => 'pdf'])['id'];
        $limit = ini_get('memory_limit');
        // Less free memory than the PDF budget's fixed base: the guard must refuse before mPDF starts.
        ini_set('memory_limit', (string) (memory_get_usage(true) + 25165824));
        try {
            $outcome = app(AttendanceExportWorker::class)->runDirect($id, 10.0);
        } finally {
            ini_set('memory_limit', $limit);
        }
        $this->assertSame(['failed', 'failed', 'too_large_for_pdf'], [$outcome, $this->row($id)->state, $this->row($id)->failure_code]);
        $this->assertSame($before, $this->listing());
    }

    public function test_bytes_expire_after_seven_days_and_the_history_stays(): void
    {
        $this->worked('staff');
        $session = $this->actors['staff']['session'];
        $id = $this->ask($session, ['kind' => 'monthly', 'month' => '2026-10', 'format' => 'xlsx'])['id'];
        app(AttendanceExportWorker::class)->runDirect($id, 10.0);
        $path = app(AttendanceExportRequests::class)->download($session, false, $id)['path'];
        $this->moveTo('2026-10-11 16:59:00');
        $this->assertSame(0, app(AttendanceExportWorker::class)->work(5)['expired']);
        $this->assertTrue(is_file($path));
        $this->moveTo('2026-10-11 17:01:00');
        // Past the expiry the file is refused even before the worker ran.
        $this->assertUnavailable('expired', fn () => app(AttendanceExportRequests::class)->download($this->actors['staff']['session'], false, $id));
        $this->assertSame(1, app(AttendanceExportWorker::class)->work(5)['expired']);
        $this->assertFalse(is_file($path));
        $file = $this->database->table('attendance_export_files')->where('request_id', $id)->sole();
        $this->assertSame(['expired', 'expired'], [$this->row($id)->state, $file->state]);
        $this->assertNotNull($file->deleted_at);
        $this->assertNotNull($file->sha256);
        $this->assertSame('expired', app(AttendanceExportRequests::class)->show($this->actors['staff']['session'], false, $id)['state']);
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'attendance.export_expired')->where('subject_id', $id)->count());
        $this->assertUnavailable('expired', fn () => app(AttendanceExportRequests::class)->download($this->actors['staff']['session'], false, $id));
        // Counted once: the bytes went with the expiry, so nothing is left for a later run to expire or remove.
        $this->assertSame([0, 0, 0], array_values(array_intersect_key(app(AttendanceExportWorker::class)->work(5), array_flip(['expired', 'swept', 'errors']))));
    }

    public function test_hostile_names_never_reach_the_file_name_or_the_notice(): void
    {
        $this->recorder('department_head');
        $this->member('member', 'employee', $this->staff['department']);
        $this->database->table('users')->where('id', $this->actors['member']['id'])->update(['display_name_en' => '=HYPERLINK("http://x")<script>{PAGENO}', 'display_name_ar' => '../../etc']);
        $this->worked('member');
        foreach (['xlsx', 'pdf'] as $format) {
            $id = $this->ask($this->actors['staff']['session'], ['kind' => 'monthly', 'month' => '2026-10', 'user_id' => (string) $this->actors['member']['id'], 'format' => $format])['id'];
            $this->assertSame('ready', app(AttendanceExportWorker::class)->runDirect($id, 10.0));
            $this->assertSame('caesar-attendance-monthly-2026-10.'.$format, app(AttendanceExportRequests::class)->download($this->actors['staff']['session'], false, $id)['name']);
        }
        $summaries = $this->database->table('user_notifications')->pluck('safe_summary')->implode(' ');
        $this->assertStringNotContainsString('HYPERLINK', $summaries);
        $this->assertStringNotContainsString('2026-10', $summaries);
    }

    /**
     * A real report cohort at the direct bound, through the AttendanceExportDataTest fixture approach: real accounts and an
     * activated eligibility history, so every account is proven required on the closed 4th. 498 colleagues: the Owner's
     * cohort is 501 people, the staff department head's (its department only) exactly 500.
     */
    public function test_the_direct_bound_is_real_and_a_501_person_cohort_is_exported_whole_in_the_background(): void
    {
        $this->recorder();
        $this->member('lead', 'department_head', $this->staff['department']);
        $this->member('head', 'department_head', $this->department('OPS'));
        for ($colleague = 1; $colleague <= 498; $colleague++) {
            $this->member('colleague'.$colleague, 'employee', $this->staff['department']);
            // They never act, so later clock moves do not sign them in again.
            unset($this->actors['colleague'.$colleague]);
        }
        $this->moveTo('2026-10-02 06:00:00');
        $this->assertTrue(app(EligibilityHistory::class)->activate()['activated']);
        $this->moveTo('2026-10-05 10:00:00');
        $daily = ['kind' => 'daily', 'work_date' => '2026-10-04'];
        $lead = $this->actors['lead']['session'];

        // Exactly 500 light rows: direct. The same 500 rows as a PDF, and 501 rows as Excel: background, due at once.
        $bound = $this->ask($lead, $daily + ['format' => 'xlsx']);
        $all = $this->ask($this->session, $daily + ['format' => 'xlsx'], true);
        $heavy = $this->ask($lead, $daily + ['format' => 'pdf']);
        $small = $this->ask($lead, ['kind' => 'monthly', 'month' => '2026-10', 'user_id' => (string) $this->staff['id'], 'format' => 'xlsx']);
        $this->assertSame([true, false, false, true], [$bound['direct'], $all['direct'], $heavy['direct'], $small['direct']]);
        foreach ([$all['id'], $heavy['id']] as $id) {
            $this->assertSame(['queued', $this->row($id)->created_at], [$this->row($id)->state, $this->row($id)->available_at]);
        }
        $this->assertGreaterThan($this->row($bound['id'])->created_at, $this->row($bound['id'])->available_at);

        // The direct 500: every person of the department, nobody else.
        $this->assertSame('ready', app(AttendanceExportWorker::class)->runDirect($bound['id'], 300.0));
        $sheet = $this->details($bound['id']);
        $this->assertSame([500, 501], [(int) $this->row($bound['id'])->row_count, substr_count($sheet, '<row ')]);
        $this->assertStringNotContainsString($this->actors['head']['code'], $sheet);

        // The worker takes the oldest due request only: the Owner's 501, whole, down to the last person of the report order.
        $counts = app(AttendanceExportWorker::class)->work(1);
        $this->assertSame([1, 0, 0], [$counts['ready'], $counts['failed'], $counts['errors']]);
        $sheet = $this->details($all['id']);
        $this->assertSame([501, 502], [(int) $this->row($all['id'])->row_count, substr_count($sheet, '<row ')]);
        $codes = $this->database->table('users')->join('roles', 'roles.id', '=', 'users.current_role_id')->whereIn('roles.key', ['employee', 'department_head'])
            ->orderBy('users.account_code')->pluck('users.account_code');
        $this->assertCount(501, $codes);
        foreach ([$codes->first(), $codes->last(), $this->actors['head']['code']] as $code) {
            $this->assertStringContainsString($code, $sheet);
        }
        $this->assertSame('queued', $this->row($heavy['id'])->state);
    }

    /**
     * A real second connection holds the request row while the worker runs: the claim waits, gives up and changes nothing,
     * so two holders never work one request; once the row is free the next run works it normally.
     */
    public function test_a_request_held_by_another_connection_is_not_claimed_twice(): void
    {
        $this->worked('staff');
        $id = $this->ask($this->actors['staff']['session'], ['kind' => 'monthly', 'month' => '2026-10', 'format' => 'xlsx'])['id'];
        $this->tick(121);
        config(['database.connections.export_probe' => config('database.connections.mariadb')]);
        $probe = DB::connection('export_probe');
        $timeout = $this->database->selectOne('SELECT @@session.innodb_lock_wait_timeout AS seconds')->seconds;
        try {
            $probe->beginTransaction();
            $probe->table('attendance_export_requests')->where('id', $id)->lockForUpdate()->sole();
            $this->database->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $counts = app(AttendanceExportWorker::class)->work(5);
            $this->assertSame([0, 1], [$counts['ready'], $counts['errors']]);
            $this->assertNotNull($counts['reference']);
            $this->assertSame(['queued', 0], [$this->row($id)->state, (int) $this->row($id)->attempts]);
            $this->assertSame(0, $this->database->table('attendance_export_files')->where('request_id', $id)->count());
        } finally {
            $probe->rollBack();
            $probe->disconnect();
            DB::purge('export_probe');
            $this->database->statement('SET SESSION innodb_lock_wait_timeout = '.(int) $timeout);
        }
        $this->assertSame(1, app(AttendanceExportWorker::class)->work(5)['ready']);
        $this->assertSame(['ready', 1], [$this->row($id)->state, (int) $this->row($id)->attempts]);
    }

    /** The details sheet of a ready request's own file, as written. */
    private function details(int $id): string
    {
        $file = $this->database->table('attendance_export_files')->where('request_id', $id)->where('state', 'published')->sole();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(app(AttendanceExportFiles::class)->path($file->file_key, 'xlsx'), ZipArchive::RDONLY));
        $sheet = $zip->getFromName('xl/worksheets/sheet2.xml');
        $zip->close();
        $this->assertIsString($sheet);

        return $sheet;
    }

    private function expectClaimLost(callable $action): void
    {
        try {
            $action();
            $this->fail('A stale claim must not act.');
        } catch (AttendanceExportClaimLost) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertUnavailable(string $reason, callable $action): void
    {
        try {
            $action();
            $this->fail('The file must not be available.');
        } catch (AttendanceExportUnavailable $error) {
            $this->assertSame($reason, $error->reason);
        } catch (AuthorizationException) {
            $this->fail('The requester must not be refused as a stranger.');
        }
    }
}
