<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\AttendanceTestCase;

/**
 * S12-ATT1c over real routes, staff and Owner logins, CSRF and MariaDB: the screens only call AttendanceClock, AttendanceReads
 * and AttendanceScreens, which recheck authority. Other people's sessions are recorded through the real clock command of
 * their own login; nothing in the domain is mocked.
 */
class AttendanceHttpTest extends AttendanceTestCase
{
    private const NAME = 'Ali <b>bold</b> & "quoted"';

    protected function setUp(): void
    {
        parent::setUp();
        // routes/web.php must require routes/attendance.php inside its environment gate; the test never registers it itself.
        $this->assertTrue(Route::has('staff.attendance.index') && Route::has('owner.attendance.index'), 'routes/attendance.php is not registered by routes/web.php.');
    }

    private function staffHttp(string $role): void
    {
        $this->recorder($role);
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function jsonRequest(string $path, ?array $data = null): TestResponse
    {
        $this->withHeaders(['Accept' => 'application/json']);
        $response = $this->httpRequest($path, $data);
        $this->withHeaders(['Accept' => 'text/html']);

        return $response;
    }

    private function formKey(string $html): string
    {
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([A-Za-z0-9-]{16,64})"/', $html, $match));

        return $match[1];
    }

    private function back(): string
    {
        return route('staff.attendance.index', ['lang' => 'ar']).'#attendance-clock';
    }

    private function assertPrivate(TestResponse $response): void
    {
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $response->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_employee_clocks_in_and_out_with_native_prg_csrf_replay_strict_input_and_expected_version(): void
    {
        $this->staffHttp('employee');
        $page = $this->httpRequest('/staff/attendance?lang=ar')->assertOk()->assertSee(__('attendance_ui.start_regular', [], 'ar'))
            ->assertDontSee(__('attendance_ui.start_overtime', [], 'ar'))->assertDontSee(__('attendance_ui.end_session', [], 'ar'));
        $this->assertPrivate($page);
        $key = $this->formKey($page->getContent());

        $this->httpRequest('/staff/attendance/clock-in?lang=ar', ['idempotency_key' => $key, 'type' => 'regular', '_token' => 'invalid'])->assertStatus(419);
        $this->httpRequest('/staff/attendance/clock-in?lang=ar', ['idempotency_key' => $key, 'type' => ['regular']])->assertRedirect($this->back());
        $this->assertSame(0, $this->database->table('attendance_sessions')->count());
        $this->httpRequest('/staff/attendance?lang=ar')->assertOk()->assertSee(__('attendance.input_invalid', [], 'ar'));

        // An unexpected failure is an unknown outcome: the panel keeps the same attempt key, so submitting again is a replay.
        // One-shot fault on the attendance audit row only (not any other insert), inside the command's transaction.
        $armed = true;
        $this->database->beforeExecuting(function (string $query, array $bindings) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`') && in_array('attendance.clocked_in', $bindings, true)) {
                $armed = false;
                throw new RuntimeException('Injected failure SELECT secret');
            }
        });
        $this->httpRequest('/staff/attendance/clock-in?lang=ar', ['idempotency_key' => $key, 'type' => 'regular'])->assertRedirect($this->back());
        $this->assertFalse($armed);
        $unknown = $this->httpRequest('/staff/attendance?lang=ar')->assertOk()->assertSee(__('attendance_ui.outcome_unknown_native', [], 'ar'))
            ->assertSee('name="idempotency_key" value="'.$key.'"', false);
        $this->assertStringNotContainsString('Injected', $unknown->getContent());
        // The reader gets an opaque reference to quote, never the failure text.
        $this->assertMatchesRegularExpression('/'.preg_quote(__('attendance_ui.reference', ['reference' => ''], 'ar'), '/').'[0-9a-f]{8}-[0-9a-f]{4}-/u', $unknown->getContent());
        $this->assertSame(0, $this->database->table('attendance_sessions')->count());

        $this->httpRequest('/staff/attendance/clock-in?lang=ar', ['idempotency_key' => $key, 'type' => 'regular'])->assertStatus(303)->assertRedirect($this->back());
        $this->httpRequest('/staff/attendance/clock-in?lang=ar', ['idempotency_key' => $key, 'type' => 'regular'])->assertRedirect($this->back());
        $this->assertSame(1, $this->database->table('attendance_sessions')->count());
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'attendance.clock_in')->count());
        $open = $this->httpRequest('/staff/attendance?lang=ar')->assertOk()->assertSee(__('attendance_ui.replayed', [], 'ar'))
            ->assertSee(__('attendance_ui.end_session', [], 'ar'))->assertDontSee(__('attendance_ui.start_regular', [], 'ar'));
        $session = $this->database->table('attendance_sessions')->first();
        $open->assertSee('name="session_id" value="'.$session->id.'"', false)->assertSee('name="version" value="1"', false)
            ->assertSee('datetime="'.str_replace(' ', 'T', substr($session->opened_at_utc, 0, 19)).'Z"', false);
        $out = $this->formKey($open->getContent());

        $this->tick(30);
        foreach ([['session_id' => [(string) $session->id], 'version' => '1'], ['session_id' => (string) $session->id, 'version' => '1.0'], ['session_id' => (string) $session->id, 'version' => '2']] as $bad) {
            $this->httpRequest('/staff/attendance/clock-out?lang=ar', $bad + ['idempotency_key' => $out, 'type' => 'regular'])->assertRedirect($this->back());
        }
        $this->httpRequest('/staff/attendance?lang=ar')->assertSee(__('attendance.session_stale', [], 'ar'));
        $this->assertSame(['open', 1], [$this->database->table('attendance_sessions')->value('status'), (int) $this->database->table('attendance_sessions')->value('version')]);

        $this->httpRequest('/staff/attendance/clock-out?lang=ar', ['idempotency_key' => $out, 'type' => 'regular', 'session_id' => (string) $session->id, 'version' => '1'])->assertRedirect($this->back());
        $this->assertSame(['completed', 2], [$this->database->table('attendance_sessions')->value('status'), (int) $this->database->table('attendance_sessions')->value('version')]);
        // An old tab still showing version 1 cannot close the next session.
        $this->tick(30);
        $this->clockIn();
        $this->httpRequest('/staff/attendance/clock-out?lang=ar', ['idempotency_key' => bin2hex(random_bytes(16)), 'type' => 'regular', 'session_id' => (string) $session->id, 'version' => '1'])->assertRedirect($this->back());
        $this->assertSame(1, $this->database->table('attendance_sessions')->where('status', 'open')->count());
        $this->httpRequest('/staff/attendance?lang=en')->assertOk()->assertSee(__('attendance_ui.end_session', [], 'en'))->assertSee('lang="ar"', false)
            ->assertSee(__('attendance_ui.statuses.completed', [], 'en'));
    }

    public function test_json_commands_return_frozen_results_definite_refusals_and_attempt_lookups(): void
    {
        $this->staffHttp('employee');
        $key = $this->formKey($this->httpRequest('/staff/attendance?lang=en')->getContent());
        $this->jsonRequest('/staff/attendance/attempt?lang=en&command=clock_in&key='.$key)->assertOk()->assertExactJson(['outcome' => null]);
        $this->jsonRequest('/staff/attendance/attempt?lang=en&command=delete&key='.$key)->assertStatus(422);
        $this->jsonRequest('/staff/attendance/clock-in?lang=en', ['idempotency_key' => $key, 'type' => 'regular', '_token' => 'stale'])->assertStatus(419);

        $first = $this->jsonRequest('/staff/attendance/clock-in?lang=en', ['idempotency_key' => $key, 'type' => 'regular'])->assertOk()
            ->assertJsonPath('replayed', false)->assertJsonPath('event.event_type', 'clock_in')->assertJsonPath('session.status', 'open')->assertJsonPath('session.version', 1);
        $this->assertPrivate($first);
        $this->jsonRequest('/staff/attendance/attempt?lang=en&command=clock_in&key='.$key)->assertOk()
            ->assertJsonPath('outcome.event.id', $first->json('event.id'))->assertJsonPath('outcome.replayed', true);
        $this->jsonRequest('/staff/attendance/clock-in?lang=en', ['idempotency_key' => $key, 'type' => 'regular'])->assertOk()->assertJsonPath('replayed', true);
        $this->jsonRequest('/staff/attendance/clock-in?lang=en', ['idempotency_key' => $key, 'type' => 'overtime'])->assertStatus(422)
            ->assertJsonPath('refused', true)->assertJsonPath('message', __('attendance.idempotency_conflict', [], 'en'));
        $this->jsonRequest('/staff/attendance/clock-in?lang=en', ['idempotency_key' => bin2hex(random_bytes(16)), 'type' => 'regular'])->assertStatus(422)
            ->assertJsonPath('message', __('attendance.already_open', [], 'en'));
        $this->jsonRequest('/staff/attendance/clock-out?lang=en', ['idempotency_key' => 'short', 'session_id' => '1', 'version' => '1', 'type' => 'regular'])->assertStatus(422);
        $this->assertSame(1, $this->database->table('attendance_events')->count());
    }

    public function test_hr_observes_everyone_but_never_records_and_picks_a_person_before_a_day(): void
    {
        $this->staffHttp('hr');
        // An employee inside the HR department records through its own real login.
        $this->member('worker', 'employee', $this->staff['department']);
        $this->database->table('users')->where('id', $this->actors['worker']['id'])->update(['display_name_en' => self::NAME]);
        $this->clockIn('regular', 'worker');
        $code = $this->actors['worker']['code'];

        $list = $this->httpRequest('/staff/attendance?lang=en')->assertOk()->assertSee($code)->assertSee(self::NAME)->assertDontSee('<b>bold</b>', false)
            ->assertDontSee('data-attendance-clock', false)->assertDontSee(route('staff.attendance.clock-in', ['lang' => 'en']), false);
        $this->assertStringNotContainsString(__('attendance_ui.empty', [], 'en'), $list->getContent());
        $this->httpRequest('/staff/attendance/clock-in?lang=en', ['idempotency_key' => bin2hex(random_bytes(16)), 'type' => 'regular'])->assertForbidden();
        $this->jsonRequest('/staff/attendance/clock-in?lang=en', ['idempotency_key' => bin2hex(random_bytes(16)), 'type' => 'regular'])->assertForbidden();
        $this->httpRequest('/staff/attendance/day?lang=en')->assertOk()->assertSee(__('attendance_ui.pick_person', [], 'en'))->assertDontSee(__('attendance_ui.regular_total', [], 'en'));
        $this->httpRequest('/staff/attendance/day?lang=en&user='.$this->actors['worker']['id'].'&work_date=2026-09-30')->assertOk()
            ->assertSee(__('attendance_ui.regular_total', [], 'en'))->assertSee(__('attendance_ui.deficit_open', [], 'en'));
        // No-JS: a native search and inline radio choices, not a second dropdown; the combobox reads the scoped options.
        $this->httpRequest('/staff/attendance?lang=en&q='.urlencode($code))->assertOk()->assertSee('type="radio" name="user" value="'.$this->actors['worker']['id'].'"', false)
            ->assertSee('role="combobox"', false)->assertDontSee('<select', false);
        $this->jsonRequest('/staff/attendance/options?lang=en&q='.urlencode($code))->assertOk()
            ->assertExactJson(['items' => [['id' => $this->actors['worker']['id'], 'label' => 'Ali <b>bold</b> & "quoted" · '.$code]]]);
        $this->jsonRequest('/staff/attendance/options?lang=en&q=A')->assertStatus(422);
        $this->jsonRequest('/staff/attendance/options?lang=en&q[]=Al')->assertStatus(422);
        $this->jsonRequest('/staff/attendance/options?lang=en&q=zz-no-match')->assertOk()->assertExactJson(['items' => []]);
        $this->assertSame(1, $this->database->table('attendance_sessions')->count());
    }

    public function test_owner_reads_in_the_owner_shell_and_has_no_command_route(): void
    {
        $this->recorder();
        $this->clockIn();
        $code = $this->staff['account_code'];
        $this->signInHttp();
        $owner = $this->httpRequest('/owner/attendance?lang=en')->assertOk()->assertSee($code)->assertDontSee('data-attendance-clock', false);
        $this->assertPrivate($owner);
        $this->httpRequest('/owner/attendance/day?lang=ar')->assertOk()->assertSee(__('attendance_ui.pick_person', [], 'ar'));
        $this->jsonRequest('/owner/attendance/options?lang=en&q='.urlencode($code))->assertOk()->assertJsonPath('items.0.id', $this->staff['id']);
        $this->assertContains($this->httpRequest('/owner/attendance/clock-in?lang=en', ['idempotency_key' => bin2hex(random_bytes(16)), 'type' => 'regular'])->getStatusCode(), [404, 405]);
        $this->assertSame(1, $this->database->table('attendance_sessions')->count());
    }

    public function test_head_personal_history_and_department_report_stay_separate_and_unknown_requirements_are_not_zero(): void
    {
        $this->staffHttp('department_head');
        $this->member('mate', 'employee', $this->staff['department']);
        $this->member('outsider', 'employee', $this->department('OTHER'));
        $this->clockIn('regular', 'mate');
        $this->clockIn('regular', 'outsider');
        $this->clockIn();
        [$mate, $outsider] = [$this->actors['mate'], $this->actors['outsider']];

        $mine = $this->httpRequest('/staff/attendance?lang=en')->assertOk()->assertSee(__('attendance_ui.history.mine', [], 'en'));
        $this->assertSame(1, substr_count($mine->getContent(), '<tr>') - 1);
        $mine->assertDontSee($mate['code'])->assertDontSee($outsider['code']);
        $team = $this->httpRequest('/staff/attendance?lang=en&view=team')->assertOk()->assertSee($mate['code'])->assertSee($this->staff['account_code'])->assertDontSee($outsider['code']);
        $this->assertSame(2, substr_count($team->getContent(), '<tr>') - 1);
        $this->httpRequest('/staff/attendance?lang=en&view=team&user='.$this->staff['id'])->assertOk()
            ->assertSee(__('attendance_ui.history.mine', [], 'en'))->assertDontSee($mate['code'])
            ->assertDontSee('data-attendance-person', false);
        // A person outside the department is neither listed nor named, even when asked for directly.
        $this->httpRequest('/staff/attendance?lang=en&view=team&user='.$outsider['id'])->assertOk()->assertSee(__('attendance_ui.empty', [], 'en'))->assertDontSee($outsider['code']);
        $this->httpRequest('/staff/attendance?lang=en&view=team&q=')->assertSee('name="user" value="'.$mate['id'].'"', false)
            ->assertDontSee('name="user" value="'.$outsider['id'].'"', false);
        $this->jsonRequest('/staff/attendance/options?lang=en&q='.urlencode($mate['code']))->assertOk()->assertJsonPath('items.0.id', $mate['id']);
        $this->jsonRequest('/staff/attendance/options?lang=en&q='.urlencode($outsider['code']))->assertOk()->assertExactJson(['items' => []]);
        // The personal view has no chooser: the head's own history never becomes a person-filtered report.
        $this->httpRequest('/staff/attendance?lang=en')->assertDontSee('data-attendance-person', false);

        // Department-only view of a member: the requirement is undetermined, never an invented 8 h shortfall or zero.
        $teamDay = $this->httpRequest('/staff/attendance/day?lang=en&view=team&work_date=2026-09-30&user='.$mate['id'])->assertOk()
            ->assertSee(__('attendance_ui.undetermined_help', [], 'en'));
        $this->assertStringNotContainsString('8 h 00 min', $teamDay->getContent());
        $this->httpRequest('/staff/attendance/day?lang=en&work_date=2026-09-30')->assertOk()->assertSee('8 h 00 min')->assertSee(__('attendance_ui.deficit_open', [], 'en'))
            ->assertDontSee(__('attendance_ui.undetermined_help', [], 'en'));
        // An empty personal day is undetermined, not zero, because historical eligibility is not modelled.
        $this->httpRequest('/staff/attendance/day?lang=ar&work_date=2026-09-01')->assertOk()->assertSee(__('attendance_ui.undetermined_help', [], 'ar'))
            ->assertSee(__('attendance_ui.empty_day', [], 'ar'));
        $this->httpRequest('/staff/attendance/day?lang=en&view=team')->assertOk()->assertSee(__('attendance_ui.pick_person', [], 'en'));
    }

    public function test_an_overdue_session_shows_its_pending_automatic_closure_and_a_refused_close_shows_fresh_state(): void
    {
        $this->staffHttp('employee');
        $started = $this->clockIn();
        $this->moveTo('2026-10-02 07:00');
        // moveTo ends every login, including the HTTP one: the same account signs in again over HTTP at the new time.
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $page = $this->httpRequest('/staff/attendance?lang=ar')->assertOk()->assertSee(__('attendance_ui.overdue', [], 'ar'))
            ->assertSee('name="session_id" value="'.$started['session']['id'].'"', false);
        $this->assertSame('open', $this->database->table('attendance_sessions')->value('status'), 'a read never closes it');
        $this->httpRequest('/staff/attendance/clock-out?lang=ar', ['idempotency_key' => $this->formKey($page->getContent()), 'type' => 'regular',
            'session_id' => (string) $started['session']['id'], 'version' => '1'])->assertRedirect($this->back());
        $this->assertSame('pending_review', $this->database->table('attendance_sessions')->value('status'));
        $this->httpRequest('/staff/attendance?lang=ar')->assertOk()->assertSee(__('attendance.session_auto_closed', [], 'ar'))
            ->assertSee(__('attendance_ui.start_regular', [], 'ar'))->assertDontSee(__('attendance_ui.end_session', [], 'ar'))
            ->assertSee(__('attendance_ui.statuses.pending_review', [], 'ar'));
    }

    public function test_failed_auxiliary_names_or_choices_are_visibly_unavailable_not_empty_matches(): void
    {
        $this->staffHttp('hr');
        $this->member('worker', 'employee', $this->department('SALES'));
        $this->clockIn('regular', 'worker');
        $fault = 'choices';
        $hits = 0;
        $this->database->beforeExecuting(function (string $query) use (&$fault, &$hits): void {
            $choices = str_contains($query, 'from `users`') && str_contains($query, 'order by `account_code`');
            $names = str_contains($query, 'from `users` where `id` in (') && ! $choices;
            if (($fault === 'choices' && $choices) || ($fault === 'names' && $names)) {
                $hits++;
                throw new RuntimeException('Injected auxiliary lookup failure');
            }
        });
        foreach (['choices', 'names'] as $failure) {
            $fault = $failure;
            $hits = 0;
            foreach (['/staff/attendance?lang=en', '/staff/attendance/day?lang=en&work_date=2026-09-30&user='.$this->actors['worker']['id']] as $path) {
                $this->httpRequest($path)->assertStatus(503)->assertSee(__('attendance_ui.unavailable', [], 'en'))
                    ->assertDontSee(__('attendance_ui.no_matches', [], 'en'))->assertDontSee('data-attendance-person', false)
                    ->assertDontSee('Injected auxiliary', false);
            }
            $this->assertSame(2, $hits, 'both list and day must exercise the actual '.$failure.' query');
        }
        $fault = '';
        $this->httpRequest('/staff/attendance?lang=en')->assertOk()->assertSee($this->actors['worker']['code']);
    }

    public function test_invalid_filters_are_field_errors_and_a_failed_read_is_unavailable_not_empty(): void
    {
        $this->staffHttp('employee');
        $this->httpRequest('/staff/attendance?lang=en&from=2026-01-01&to=2026-03-01')->assertStatus(422)
            ->assertSee(__('attendance.range_invalid', [], 'en'))->assertSee('value="2026-01-01"', false)->assertDontSee(__('attendance_ui.empty', [], 'en'));
        $this->httpRequest('/staff/attendance?lang=en&from[]=2026-01-01')->assertStatus(422)->assertSee(__('attendance_ui.date_invalid', [], 'en'));
        $this->httpRequest('/staff/attendance?lang=en&page=1001')->assertStatus(422)->assertSee(__('attendance_ui.page_invalid', [], 'en'));
        $this->httpRequest('/staff/attendance?lang=en&from=2026-02-30')->assertStatus(422)->assertSee('href="#attendance-from"', false);
        $this->httpRequest('/staff/attendance/day?lang=en&work_date=30/09/2026')->assertStatus(422)->assertSee('value="30/09/2026"', false);
        // The employee scope ignores a person filter instead of widening it.
        $this->httpRequest('/staff/attendance?lang=en&user=1')->assertOk()->assertDontSee('id="attendance-user"', false)->assertDontSee('data-attendance-person', false);
        $this->jsonRequest('/staff/attendance/options?lang=en&q=Staff')->assertForbidden();

        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_contains($query, 'from `attendance_sessions`')) {
                throw new RuntimeException('Injected read failure SELECT secret');
            }
        });
        $failed = $this->httpRequest('/staff/attendance?lang=en')->assertStatus(503)->assertSee(__('attendance_ui.unavailable', [], 'en'))
            ->assertDontSee(__('attendance_ui.empty', [], 'en'))->assertDontSee(__('attendance_ui.start_regular', [], 'en'));
        $this->assertStringNotContainsString('Injected', $failed->getContent());
        $this->assertMatchesRegularExpression('/'.preg_quote(__('attendance_ui.reference', ['reference' => ''], 'en'), '/').'[0-9a-f]{8}-[0-9a-f]{4}-/', $failed->getContent());
        $this->httpRequest('/staff/attendance/day?lang=en')->assertStatus(503)->assertDontSee('0 h 00 min');
        $armed = false;
        $this->httpRequest('/staff/attendance?lang=en')->assertOk()->assertSee(__('attendance_ui.empty', [], 'en'));
    }
}
