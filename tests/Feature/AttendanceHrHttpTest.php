<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\AttendanceTestCase;

/**
 * ATT2-HR screens over real routes, staff logins, CSRF and MariaDB: HR posts Damascus wall times that reach
 * AttendanceCorrections as UTC instants; employees, heads and the Owner never write. Nothing in the domain is mocked.
 */
class AttendanceHrHttpTest extends AttendanceTestCase
{
    private const NAME = 'Ali <b>bold</b> & "quoted"';

    private const REASON = 'Badge log <b>shows</b> the real time';

    protected function setUp(): void
    {
        parent::setUp();
        // routes/web.php must require routes/attendance_hr.php inside its environment gate; the test never registers it itself.
        $this->assertTrue(Route::has('staff.attendance-hr.index'), 'routes/attendance_hr.php is not registered by routes/web.php.');
    }

    /** The employee "staff" and an HR member, at 10:00 Damascus on 2026-11-01, HR signed in over HTTP. */
    private function hrHttp(bool $open = true): array
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-11-01 10:00:00');
        $started = $open ? $this->clockIn() : [];
        $this->staffHttp($this->actors['hr']['code']);

        return $started;
    }

    private function staffHttp(string $code): void
    {
        $this->enableHttp();
        $this->httpRequest('/login?lang=en')->assertOk();
        $this->httpRequest('/login?lang=en', ['account_code' => $code, 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'en']));
    }

    /** The attempt key of the form posting to $action on the page. */
    private function keyFor(string $html, string $action): string
    {
        $at = strpos($html, 'action="'.route('staff.attendance-hr.'.$action, ['lang' => 'en']).'"');
        $this->assertNotFalse($at, 'No '.$action.' form is shown.');
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([A-Za-z0-9-]{16,64})"/', substr($html, $at), $match));

        return $match[1];
    }

    private function sessionUrl(int $id): string
    {
        return route('staff.attendance-hr.session', ['lang' => 'en', 'id' => $id]);
    }

    private function row(int $id): object
    {
        return $this->database->table('attendance_sessions')->where('id', $id)->sole();
    }

    private function assertPrivate(TestResponse $response): void
    {
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $response->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_hr_corrects_an_open_start_from_damascus_time_then_approves_the_automatic_closure_with_the_actual_exit(): void
    {
        $started = $this->hrHttp();
        $id = $started['session']['id'];
        $url = $this->sessionUrl($id);
        $page = $this->httpRequest($url)->assertOk()->assertSee('name="start_shown" value="2026-11-01T10:00:00"', false)
            ->assertSee(__('attendance_hr_ui.actions.add_exit', [], 'en'))->assertDontSee(__('attendance_hr_ui.actions.approve_auto_close', [], 'en'))
            ->assertSee('datetime="'.str_replace(' ', 'T', substr($this->utc('2026-11-01 10:00'), 0, 19)).'Z"', false);
        $this->assertPrivate($page);
        $key = $this->keyFor($page->getContent(), 'correct-time');
        $form = ['idempotency_key' => $key, 'session_id' => (string) $id, 'version' => '1', 'start_shown' => '2026-11-01T10:00:00', 'reason' => self::REASON];

        $this->httpRequest('/staff/attendance/hr/correct-time?lang=en', $form + ['start_at' => '2026-10-31T09:00', '_token' => 'invalid'])->assertStatus(419);
        // A wall time that does not exist, a non-string and an unchanged field never reach the command and keep the typed input.
        foreach (['2026-10-31T25:00', '2026-02-30T09:00', '31/10/2026 09:00', '2026-10-31T09:00:00+03:00'] as $bad) {
            $this->httpRequest('/staff/attendance/hr/correct-time?lang=en', $form + ['start_at' => $bad])->assertStatus(303)->assertRedirect($url.'#attendance-hr-actions');
        }
        $this->httpRequest($url)->assertSee(__('attendance_hr_ui.time_invalid', [], 'en'))->assertSee('name="idempotency_key" value="'.$key.'"', false)
            ->assertSee(e(self::REASON), false)->assertDontSee(self::REASON, false);
        $this->httpRequest('/staff/attendance/hr/correct-time?lang=en', $form + ['start_at' => '2026-11-01T10:00:00'])->assertRedirect($url.'#attendance-hr-actions');
        $this->httpRequest($url)->assertSee(__('attendance_hr_ui.unchanged', [], 'en'));
        $this->httpRequest('/staff/attendance/hr/correct-time?lang=en', ['session_id' => [(string) $id]] + $form + ['start_at' => '2026-10-31T09:00']);
        $this->httpRequest($url)->assertSee(__('attendance.input_invalid', [], 'en'));
        $this->assertSame(0, $this->database->table('attendance_adjustments')->count());

        // D-274: 25 hours back is already due, so the session closes for review; the original movement stays as recorded.
        $this->httpRequest('/staff/attendance/hr/correct-time?lang=en', $form + ['start_at' => '2026-10-31T09:00'])->assertStatus(303)->assertRedirect($url);
        $row = $this->row($id);
        $this->assertSame([$this->utc('2026-10-31 09:00'), $this->utc('2026-11-01 10:00'), 'pending_review', '2026-10-31'],
            [$row->effective_start_at_utc, $row->opened_at_utc, $row->status, $row->effective_work_date]);
        // The only new movement is the server's automatic exit at the corrected start + 24 h; the clock in is untouched.
        $events = $this->database->table('attendance_events')->orderBy('id')->get(['event_type', 'source', 'occurred_at_utc']);
        $this->assertCount(2, $events);
        $this->assertSame(['clock_in', $this->utc('2026-11-01 10:00')], [$events[0]->event_type, $events[0]->occurred_at_utc]);
        $this->assertSame(['clock_out', 'server_auto', $this->utc('2026-11-01 09:00'), $this->utc('2026-11-01 09:00')],
            [$events[1]->event_type, $events[1]->source, $events[1]->occurred_at_utc, $row->original_end_at_utc]);
        $this->httpRequest('/staff/attendance/hr/correct-time?lang=en', $form + ['start_at' => '2026-10-31T09:00'])->assertRedirect($url);
        $this->assertSame(1, $this->database->table('attendance_adjustments')->count());
        $this->httpRequest($url)->assertSee(__('attendance_ui.replayed', [], 'en'));

        $queue = $this->httpRequest('/staff/attendance/hr?lang=en')->assertOk()->assertSee(e($url), false);
        $this->assertPrivate($queue);
        $page = $this->httpRequest($url)->assertOk()->assertSee(__('attendance_hr_ui.kinds.correct_time', [], 'en'))->assertSee(e(self::REASON), false)
            ->assertDontSee(__('attendance_hr_ui.actions.add_exit', [], 'en'));
        $approve = ['idempotency_key' => $this->keyFor($page->getContent(), 'approve-auto-close'), 'session_id' => (string) $id, 'version' => (string) $row->version,
            'reason' => 'Confirmed actual exit'];
        // An old tab still showing version 1 is refused as stale and changes nothing.
        $this->httpRequest('/staff/attendance/hr/approve-auto-close?lang=en', ['version' => '1'] + $approve + ['end_at' => '2026-10-31T17:00']);
        $this->httpRequest($url)->assertSee(__('attendance.session_stale', [], 'en'));
        $this->httpRequest('/staff/attendance/hr/approve-auto-close?lang=en', $approve + ['end_at' => '2026-10-31T17:00:00'])->assertRedirect($url);
        $after = $this->row($id);
        $this->assertSame(['completed', $this->utc('2026-10-31 17:00'), $row->auto_closed_at_utc, $row->end_event_id],
            [$after->status, $after->effective_end_at_utc, $after->auto_closed_at_utc, $after->end_event_id]);
        $this->httpRequest($url)->assertSee(__('attendance_hr_ui.done.approve_auto_close', [], 'en'))->assertSee(__('attendance_ui.statuses.completed', [], 'en'));
        $this->assertSame(2, $this->database->table('attendance_events')->count());
    }

    /** Every file of the test session store (the HTTP session among them). */
    private function sessionFiles(): array
    {
        $paths = glob($this->sessionDirectory.'/*') ?: [];

        return array_combine($paths, array_map('file_get_contents', $paths));
    }

    private function restoreSessionFiles(array $files): void
    {
        foreach ($files as $path => $contents) {
            file_put_contents($path, $contents);
        }
    }

    public function test_a_committed_correction_whose_answer_is_lost_is_recovered_under_the_same_key_without_a_second_write(): void
    {
        $started = $this->hrHttp();
        $this->tick(600);
        $id = $started['session']['id'];
        $url = $this->sessionUrl($id);
        $form = ['idempotency_key' => $this->keyFor($this->httpRequest($url)->getContent(), 'add-exit'), 'session_id' => (string) $id, 'version' => '1',
            'end_at' => '2026-11-01T10:05:00', 'reason' => 'Forgot to clock out'];
        // The session store as the command's own transaction begins: what a request stopped after its commit (the answer lost,
        // or the process ended before the final session save) leaves behind. The command itself runs and commits for real.
        $saved = null;
        $this->database->beforeExecuting(function (string $query) use (&$saved): void {
            if ($saved === null && str_starts_with($query, 'insert into `command_attempts`')) {
                $saved = $this->sessionFiles();
            }
        });
        $this->httpRequest('/staff/attendance/hr/add-exit?lang=en', $form)->assertRedirect($url);
        $this->assertIsArray($saved);
        $this->assertStringContainsString($form['idempotency_key'], implode('', $saved));
        $this->assertSame(['completed', 1], [$this->row($id)->status, $this->database->table('attendance_adjustments')->count()]);

        $this->restoreSessionFiles($saved);
        $this->httpRequest($url)->assertOk()->assertSee(__('attendance_hr_ui.pending_title', [], 'en'))
            ->assertSee('name="idempotency_key" value="'.$form['idempotency_key'].'"', false)->assertSee(__('attendance_hr_ui.pending_first', [], 'en'))
            ->assertDontSee(__('attendance_hr_ui.done.add_exit', [], 'en'));
        $this->httpRequest('/staff/attendance/hr/pending?lang=en', ['idempotency_key' => $form['idempotency_key'], 'action' => 'retry'])->assertRedirect($url);
        $this->httpRequest($url)->assertSee(__('attendance_ui.replayed', [], 'en'))->assertDontSee(__('attendance_hr_ui.pending_title', [], 'en'));

        $this->restoreSessionFiles($saved);
        $this->httpRequest('/staff/attendance/hr/pending?lang=en', ['idempotency_key' => $form['idempotency_key'], 'action' => 'check'])->assertRedirect($url);
        $this->httpRequest($url)->assertSee(__('attendance_hr_ui.recorded', [], 'en'))->assertDontSee(__('attendance_hr_ui.pending_title', [], 'en'));
        // The old tab's same form is a replay too.
        $this->httpRequest('/staff/attendance/hr/add-exit?lang=en', $form)->assertRedirect($url);
        $this->assertSame(1, $this->database->table('attendance_adjustments')->count());
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'attendance.add_exit')->count());
        $this->assertSame(1, $this->database->table('attendance_events')->count());
    }

    public function test_voiding_needs_the_inline_confirmation_and_a_reason_and_keeps_its_sourced_history(): void
    {
        $started = $this->hrHttp();
        $this->tick(600);
        $closed = $this->clockOut($started);
        $id = $started['session']['id'];
        $url = $this->sessionUrl($id);
        $form = ['idempotency_key' => $this->keyFor($this->httpRequest($url)->getContent(), 'void'), 'session_id' => (string) $id,
            'version' => (string) $closed['session']['version']];

        $this->httpRequest('/staff/attendance/hr/void?lang=en', $form + ['reason' => self::REASON])->assertRedirect($url.'#attendance-hr-actions');
        $this->httpRequest($url)->assertSee(__('attendance_hr_ui.confirm_required', [], 'en'));
        $this->httpRequest('/staff/attendance/hr/void?lang=en', $form + ['confirm' => '1', 'reason' => '  ']);
        $this->httpRequest($url)->assertSee(__('attendance.reason_invalid', [], 'en'));
        $this->assertSame('completed', $this->row($id)->status);

        $this->httpRequest('/staff/attendance/hr/void?lang=en', $form + ['confirm' => '1', 'reason' => self::REASON])->assertRedirect($url);
        $this->assertSame('voided', $this->row($id)->status);
        $this->httpRequest($url)->assertOk()->assertSee(__('attendance_hr_ui.no_actions', [], 'en'))->assertSee(__('attendance_hr_ui.kinds.void', [], 'en'))
            ->assertSee(e(self::REASON), false)->assertDontSee(self::REASON, false)->assertSee($this->actors['hr']['code']);
    }

    public function test_hr_adds_an_attested_first_period_for_its_own_account_chosen_from_staff_without_attendance(): void
    {
        $this->hrHttp(false);
        $this->database->table('users')->where('id', $this->staff['id'])->update(['display_name_en' => self::NAME]);
        $this->withHeaders(['Accept' => 'application/json']);
        $hrItem = ['id' => $this->actors['hr']['id'], 'label' => 'Colleague · '.$this->actors['hr']['code']];
        $this->httpRequest('/staff/attendance/hr/options?lang=en&q='.urlencode($this->actors['hr']['code']))->assertOk()->assertExactJson(['items' => [$hrItem]]);
        $this->httpRequest('/staff/attendance/hr/options?lang=en&q=bold')->assertOk()->assertExactJson(['items' => [['id' => $this->staff['id'], 'label' => self::NAME.' · '.$this->staff['account_code']]]]);
        $this->httpRequest('/staff/attendance/hr/options?lang=en&q='.urlencode($this->credentials['account_code']))->assertOk()->assertExactJson(['items' => []]);
        $this->httpRequest('/staff/attendance/hr/options?lang=en&q=%25_')->assertOk()->assertExactJson(['items' => []]);
        $this->httpRequest('/staff/attendance/hr/options?lang=en&q=a')->assertStatus(422);
        $this->withHeaders(['Accept' => 'text/html']);
        $this->httpRequest('/staff/attendance/hr/add?lang=en&q=bold')->assertOk()->assertSee(e(self::NAME), false)->assertDontSee('<b>bold</b>', false);

        $hr = $this->actors['hr']['id'];
        $add = route('staff.attendance-hr.add', ['lang' => 'en', 'user' => $hr]);
        $page = $this->httpRequest($add)->assertOk()->assertSee('value="'.$this->staff['department'].'"', false);
        $form = ['idempotency_key' => $this->keyFor($page->getContent(), 'add-session'), 'user_id' => (string) $hr, 'department_id' => (string) $this->staff['department'],
            'type' => 'regular', 'start_at' => '2026-10-31T08:00', 'end_at' => '2026-10-31T16:00', 'reason' => 'Worked in VISA before moving to HR'];
        $this->httpRequest('/staff/attendance/hr/add-session?lang=en', $form)->assertRedirect($add.'#attendance-hr-actions');
        $this->httpRequest($add)->assertSee(__('attendance.attestation_required', [], 'en'))->assertDontSee('name="attest" value="1" id="attendance-hr-add_session-attest" required checked', false);
        $this->assertSame(0, $this->database->table('attendance_sessions')->count());

        foreach ([['2026-10-31T16:00'], 123] as $invalidEnd) {
            $this->httpRequest('/staff/attendance/hr/add-session?lang=en', ['end_at' => $invalidEnd] + $form + ['attest' => '1'])
                ->assertRedirect($add.'#attendance-hr-actions');
            $this->httpRequest($add)->assertSee(__('attendance_hr_ui.time_invalid', [], 'en'));
            $this->assertSame([0, 0], [$this->database->table('attendance_sessions')->count(), $this->database->table('attendance_adjustments')->count()]);
        }

        $response = $this->httpRequest('/staff/attendance/hr/add-session?lang=en', $form + ['attest' => '1'])->assertStatus(303);
        $row = $this->database->table('attendance_sessions')->sole();
        $response->assertRedirect($this->sessionUrl((int) $row->id));
        $this->assertSame([$hr, $this->staff['department'], 'completed', $this->utc('2026-10-31 08:00'), $this->utc('2026-10-31 16:00'), 'hr', null],
            [(int) $row->user_id, (int) $row->department_id, $row->status, $row->effective_start_at_utc, $row->effective_end_at_utc, $row->anchor_origin, $row->start_event_id]);
        $this->assertSame(1, (int) $this->database->table('attendance_adjustments')->value('eligible_attestation'));
        $this->assertSame(0, $this->database->table('attendance_events')->count());
        $this->httpRequest($this->sessionUrl((int) $row->id))->assertOk()->assertSee(__('attendance_hr_ui.origin_hr', [], 'en'))
            ->assertSee(__('attendance_hr_ui.history_attested', [], 'en'));
    }

    public function test_an_unknown_outcome_keeps_the_same_key_and_request_until_hr_checks_or_retries_it(): void
    {
        $started = $this->hrHttp();
        $this->tick(600);
        $id = $started['session']['id'];
        $url = $this->sessionUrl($id);
        $key = $this->keyFor($this->httpRequest($url)->getContent(), 'add-exit');
        $armed = true;
        $this->database->beforeExecuting(function (string $query, array $bindings) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`') && in_array('attendance.exit_added', $bindings, true)) {
                $armed = false;
                throw new RuntimeException('Injected failure SELECT secret');
            }
        });
        $this->httpRequest('/staff/attendance/hr/add-exit?lang=en', ['idempotency_key' => $key, 'session_id' => (string) $id, 'version' => '1',
            'end_at' => '2026-11-01T10:05:00', 'reason' => 'Forgot to clock out'])->assertRedirect($url.'#attendance-hr-actions');
        $this->assertFalse($armed);
        $page = $this->httpRequest($url)->assertOk()->assertSee(__('attendance_hr_ui.pending_title', [], 'en'))->assertSee('name="idempotency_key" value="'.$key.'"', false)
            ->assertSee(__('attendance_hr_ui.pending_first', [], 'en'))->assertDontSee(__('attendance_hr_ui.submit.add_exit', [], 'en'));
        $this->assertStringNotContainsString('Injected', $page->getContent());
        $this->assertMatchesRegularExpression('/'.preg_quote(__('attendance_ui.reference', ['reference' => ''], 'en'), '/').'[0-9a-f]{8}-[0-9a-f]{4}-/u', $page->getContent());
        $this->assertSame('open', $this->row($id)->status);

        // A different intent cannot replace the uncertain one; a check of a lost request is "not yet", never "failed".
        $this->httpRequest('/staff/attendance/hr/add-exit?lang=en', ['idempotency_key' => $this->key(), 'session_id' => (string) $id, 'version' => '1',
            'end_at' => '2026-11-01T10:06:00', 'reason' => 'Other']);
        $this->httpRequest('/staff/attendance/hr/pending?lang=en', ['idempotency_key' => $key, 'action' => 'check'])->assertRedirect($url.'#attendance-hr-actions');
        $this->httpRequest($url)->assertSee(__('attendance_ui.not_found_yet', [], 'en'))->assertSee(__('attendance_hr_ui.pending_title', [], 'en'));
        $this->httpRequest('/staff/attendance/hr/pending?lang=en', ['idempotency_key' => $this->key(), 'action' => 'retry']);
        $this->assertSame('open', $this->row($id)->status);

        $this->httpRequest('/staff/attendance/hr/pending?lang=en', ['idempotency_key' => $key, 'action' => 'retry'])->assertRedirect($url);
        $this->assertSame(['completed', $this->utc('2026-11-01 10:05')], [$this->row($id)->status, $this->row($id)->effective_end_at_utc]);
        $this->assertSame(1, $this->database->table('attendance_adjustments')->count());
        $this->assertSame(1, $this->database->table('attendance_events')->count());
        $this->httpRequest($url)->assertDontSee(__('attendance_hr_ui.pending_title', [], 'en'))->assertSee(__('attendance_hr_ui.done.add_exit', [], 'en'));
        $this->httpRequest('/staff/attendance/hr/pending?lang=en', ['idempotency_key' => $key, 'action' => 'check'])->assertRedirect(route('staff.attendance-hr.index', ['lang' => 'en']));
    }

    public function test_a_department_head_has_no_hr_screen_or_write(): void
    {
        $this->assertNoHrAccess('department_head');
    }

    public function test_an_employee_has_no_hr_screen_or_write(): void
    {
        $this->assertNoHrAccess('employee');
    }

    public function test_the_owner_has_no_hr_route_or_write(): void
    {
        $this->recorder();
        $this->moveTo('2026-11-01 10:00:00');
        $started = $this->clockIn();
        $this->signInHttp();
        foreach (['/staff/attendance/hr?lang=en' => null, '/staff/attendance/hr/void?lang=en' => ['idempotency_key' => $this->key(),
            'session_id' => (string) $started['session']['id'], 'version' => '1', 'confirm' => '1', 'reason' => 'Not allowed']] as $path => $data) {
            $this->httpRequest($path, $data)->assertRedirect(route('login', ['lang' => 'en']));
        }
        $this->assertSame(['open', 0], [$this->row($started['session']['id'])->status, $this->database->table('attendance_adjustments')->count()]);
        $this->assertFalse(collect(Route::getRoutes()->getRoutes())->contains(fn ($route): bool => str_starts_with((string) $route->getName(), 'owner.attendance-hr.')));
        $this->httpRequest('/owner/attendance/hr?lang=en')->assertNotFound();
    }

    private function assertNoHrAccess(string $role): void
    {
        $this->recorder($role);
        $this->moveTo('2026-11-01 10:00:00');
        $started = $this->clockIn();
        $this->staffHttp($this->staff['account_code']);
        $this->httpRequest('/staff/attendance/hr?lang=en')->assertForbidden()->assertSee(__('attendance_ui.denied', [], 'en'));
        $this->httpRequest('/staff/attendance/hr/session?lang=en&id='.$started['session']['id'])->assertForbidden();
        $this->withHeaders(['Accept' => 'application/json']);
        $this->httpRequest('/staff/attendance/hr/options?lang=en&q=Co')->assertForbidden();
        $this->withHeaders(['Accept' => 'text/html']);
        $this->httpRequest('/staff/attendance/hr/void?lang=en', ['idempotency_key' => $this->key(), 'session_id' => (string) $started['session']['id'],
            'version' => '1', 'confirm' => '1', 'reason' => 'Not allowed'])->assertForbidden();
        $this->httpRequest('/staff/attendance/hr/add-session?lang=en', ['idempotency_key' => $this->key(), 'user_id' => (string) $this->staff['id'],
            'department_id' => (string) $this->staff['department'], 'type' => 'regular', 'start_at' => '2026-10-31T08:00', 'attest' => '1', 'reason' => 'Not allowed'])->assertForbidden();
        $this->assertSame(['open', 1], [$this->row($started['session']['id'])->status, $this->database->table('attendance_sessions')->count()]);
        $this->assertSame(0, $this->database->table('attendance_adjustments')->count());
    }
}
