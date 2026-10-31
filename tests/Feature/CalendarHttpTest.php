<?php

namespace Tests\Feature;

use App\Calendar\CalendarEvents;
use App\Organization\Departments;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\CalendarTestCase;

/**
 * S-12-CAL3 over real routes, staff and Owner sessions, CSRF and MariaDB: the calendar screens only call the accepted
 * CalendarFeed/CalendarEvents/CalendarChanges commands, which recheck authority. Fixture events written through the Owner
 * service are marked as such; no command authority is mocked.
 */
class CalendarHttpTest extends CalendarTestCase
{
    private const TITLE = 'اجتماع <b>سري</b> & "خاص"';

    protected function setUp(): void
    {
        parent::setUp();
        if (! Route::has('staff.calendar.index')) {
            // Until routes/web.php requires the calendar routes inside its environment gate; never registered twice.
            Route::middleware('web')->group(base_path('routes/calendar.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
    }

    private function staffHttp(string $role): void
    {
        $this->activeStaff($role);
        if ($role !== 'employee') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم التقويم']);
        }
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    /** Fixture: an event published through the Owner's real command, not through the screen under test. */
    private function ownerEvent(array $overrides = [], string $key = 'o'): int
    {
        return app(CalendarEvents::class)->createForOwner($this->session, str_repeat($key, 32), $this->draft(['title' => self::TITLE] + $overrides))['id'];
    }

    private function jsonRequest(string $path): TestResponse
    {
        $this->withHeaders(['Accept' => 'application/json']);
        $response = $this->httpRequest($path);
        $this->withHeaders(['Accept' => 'text/html']);

        return $response;
    }

    private function formKey(string $path): string
    {
        $html = $this->httpRequest($path)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $match));

        return $match[1];
    }

    private function form(array $overrides = []): array
    {
        // A no-JS form posts both timing modes; the unused one must be dropped, not refused.
        return array_replace([
            'title' => self::TITLE, 'label' => 'business', 'all_day' => '0', 'start_date' => '2026-11-01', 'end_date' => '2026-11-01',
            'starts_at' => '2026-11-01T09:00', 'ends_at' => '2026-11-01T10:00', 'location' => '', 'url' => '', 'description' => '',
            'audience' => 'departments', 'department_ids' => [(string) $this->staff['department']],
        ], $overrides);
    }

    private function assertPrivate(TestResponse $response): void
    {
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $response->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_employee_reads_month_feed_and_detail_but_cannot_publish_or_manage(): void
    {
        $this->staffHttp('employee');
        $id = $this->ownerEvent();
        $page = $this->httpRequest('/staff/calendar?lang=ar&date=2026-11-14')->assertOk();
        $this->assertPrivate($page);
        $page->assertSee(self::TITLE)->assertDontSee('<b>سري</b>', false)->assertDontSee(route('staff.calendar.create', ['lang' => 'ar']), false)
            ->assertSee('ui/vuexy/calendar/fullcalendar.js', false)->assertDontSee('data-create-url', false);
        $feed = $this->jsonRequest('/staff/calendar/feed?lang=ar&from=2026-10-25&until=2026-12-06')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.starts_at', '2026-11-01T09:00:00')
            ->assertJsonPath('data.0.all_day', false)->assertJsonPath('data.0.title', self::TITLE);
        $this->assertPrivate($feed);
        $this->jsonRequest('/staff/calendar/feed?lang=ar&from=2026-10-01&until=2026-12-31')->assertStatus(422);
        $show = $this->httpRequest('/staff/calendar/'.$id.'?lang=ar')->assertOk()->assertSee(self::TITLE)->assertDontSee('name="reason"', false)
            ->assertDontSee(route('staff.calendar.edit', ['id' => $id, 'lang' => 'ar']), false);
        $this->assertPrivate($show);
        $this->httpRequest('/staff/calendar/'.$id.'/edit?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/calendar/create?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/calendar?lang=ar', $this->form(['idempotency_key' => str_repeat('e', 32)]))->assertStatus(303);
        $this->httpRequest('/staff/calendar/'.$id.'/cancel?lang=ar', ['idempotency_key' => str_repeat('f', 32), 'expected_version' => '1', 'reason' => 'x'])->assertForbidden();
        $this->jsonRequest('/staff/calendar/options?kind=users&lang=ar')->assertForbidden();
        $this->assertSame(1, $this->database->table('calendar_events')->count());
        $this->assertSame(['active', 1], [$this->database->table('calendar_events')->value('status'), (int) $this->database->table('calendar_events')->value('version')]);
    }

    public function test_hidden_and_missing_events_share_one_404_on_read_and_write(): void
    {
        $this->staffHttp('employee');
        $owner = (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
        $hidden = $this->ownerEvent(['audience' => 'users', 'department_ids' => [], 'user_ids' => [$owner]]);
        $missing = $this->httpRequest('/staff/calendar/'.($hidden + 1000).'?lang=ar')->assertNotFound();
        $response = $this->httpRequest('/staff/calendar/'.$hidden.'?lang=ar')->assertNotFound()->assertDontSee(self::TITLE);
        // The language switch repeats the requested URL, not event data; normalize that known input only.
        $this->assertSame(str_replace('/calendar/'.($hidden + 1000), '/calendar/'.$hidden, $missing->getContent()), $response->getContent());
        $this->httpRequest('/staff/calendar/'.$hidden.'/cancel?lang=ar', ['idempotency_key' => str_repeat('h', 32), 'expected_version' => '1'])->assertNotFound();
        $this->jsonRequest('/staff/calendar/feed?lang=ar&from=2026-10-25&until=2026-12-06')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_head_publishes_with_native_csrf_form_and_a_repeated_submission_replays_the_same_event(): void
    {
        $this->staffHttp('department_head');
        $key = $this->formKey('/staff/calendar/create?lang=ar&date=2026-11-01');
        $this->httpRequest('/staff/calendar?lang=ar', $this->form(['idempotency_key' => $key, '_token' => 'invalid']))->assertStatus(419);
        $this->assertSame(0, $this->database->table('calendar_events')->count());

        // A rejected submission keeps its input and the same attempt key, with a summary linked to the field.
        $this->httpRequest('/staff/calendar?lang=ar', $this->form(['idempotency_key' => $key, 'title' => '']))->assertRedirect(route('staff.calendar.create', ['lang' => 'ar']));
        $retry = $this->httpRequest('/staff/calendar/create?lang=ar')->assertOk()->assertSee('href="#calendar-title"', false)->assertSee('value="'.$key.'"', false);
        $this->assertSame(1, substr_count($retry->getContent(), 'data-error-summary'));

        $first = $this->httpRequest('/staff/calendar?lang=ar', $this->form(['idempotency_key' => $key]));
        $id = (int) $this->database->table('calendar_events')->value('id');
        $first->assertStatus(303)->assertRedirect(route('staff.calendar.show', ['id' => $id, 'lang' => 'ar']));
        $this->httpRequest('/staff/calendar?lang=ar', $this->form(['idempotency_key' => $key]))->assertRedirect(route('staff.calendar.show', ['id' => $id, 'lang' => 'ar']));
        $this->httpRequest('/staff/calendar/'.$id.'?lang=ar')->assertOk()->assertSee(__('calendar_ui.replayed', [], 'ar'))
            ->assertSee(route('staff.calendar.edit', ['id' => $id, 'lang' => 'ar']), false)->assertSee('name="reason"', false);
        $this->assertSame(1, $this->database->table('calendar_events')->count());
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'calendar_event.create')->count());
        $row = $this->database->table('calendar_events')->first();
        $this->assertSame([self::TITLE, 'department_head', $this->staff['department'], null], [$row->title, $row->creator_role, (int) $row->audience_department_id, $row->start_date]);

        // A head cannot widen to the company even by posting the field the form does not offer.
        $this->httpRequest('/staff/calendar?lang=ar', $this->form(['idempotency_key' => str_repeat('c', 32), 'audience' => 'company', 'department_ids' => []]))->assertStatus(303);
        $this->assertSame(1, $this->database->table('calendar_events')->count());
        $this->httpRequest('/staff/calendar/create?lang=en')->assertOk()->assertSee('href="#calendar-audience"', false)->assertDontSee('id="calendar-audience-company"', false);
    }

    public function test_stale_version_is_a_conflict_and_cancellation_stays_visible_history(): void
    {
        $this->staffHttp('department_head');
        $key = $this->formKey('/staff/calendar/create?lang=ar');
        $this->httpRequest('/staff/calendar?lang=ar', $this->form(['idempotency_key' => $key]))->assertStatus(303);
        $id = (int) $this->database->table('calendar_events')->value('id');
        $edit = $this->formKey('/staff/calendar/'.$id.'/edit?lang=ar');
        $this->httpRequest('/staff/calendar/'.$id.'?lang=ar', $this->form(['idempotency_key' => $edit, 'expected_version' => '1', 'title' => 'اجتماع معدل', 'all_day' => '1', 'end_date' => '2026-11-02']))
            ->assertRedirect(route('staff.calendar.show', ['id' => $id, 'lang' => 'ar']));
        $row = $this->database->table('calendar_events')->where('id', $id)->first();
        $this->assertSame([2, 1, '2026-11-01', '2026-11-02', null], [(int) $row->version, (int) $row->all_day, $row->start_date, $row->end_date, $row->starts_at_utc]);
        $this->jsonRequest('/staff/calendar/feed?lang=ar&from=2026-11-01&until=2026-11-03')->assertJsonPath('data.0.end_date', '2026-11-02')->assertJsonPath('data.0.starts_at', null);

        $this->httpRequest('/staff/calendar/'.$id.'?lang=ar', $this->form(['idempotency_key' => str_repeat('s', 32), 'expected_version' => '1', 'title' => 'قديم']))
            ->assertRedirect(route('staff.calendar.edit', ['id' => $id, 'lang' => 'ar']));
        $this->httpRequest('/staff/calendar/'.$id.'/edit?lang=ar')->assertOk()->assertSee(__('calendar_ui.conflict', [], 'ar'))->assertSee('name="expected_version" value="1"', false);
        $this->httpRequest('/staff/calendar/'.$id.'/edit?lang=ar')->assertOk()->assertSee('name="expected_version" value="2"', false);
        $this->assertSame('اجتماع معدل', $this->database->table('calendar_events')->where('id', $id)->value('title'));

        foreach (['reason', 'expected_version', 'idempotency_key'] as $field) {
            $invalid = array_replace(['idempotency_key' => str_repeat('z', 32), 'expected_version' => '2', 'reason' => 'تصحيح'], [$field => ['forged']]);
            $this->httpRequest('/staff/calendar/'.$id.'/cancel?lang=ar', $invalid)->assertStatus(303)->assertSessionHasErrors($field);
            $this->httpRequest('/staff/calendar/'.$id.'?lang=ar')->assertOk()->assertSee('data-error-summary', false);
            $this->assertSame('active', $this->database->table('calendar_events')->where('id', $id)->value('status'));
        }
        $this->httpRequest('/staff/calendar/'.$id.'/cancel?lang=ar', ['idempotency_key' => str_repeat('k', 32), 'expected_version' => '2', 'reason' => 'تأجيل <i>الاجتماع</i>'])
            ->assertRedirect(route('staff.calendar.show', ['id' => $id, 'lang' => 'ar']));
        $this->httpRequest('/staff/calendar/'.$id.'?lang=en')->assertOk()->assertSee(__('calendar_ui.status_cancelled', [], 'en'))
            ->assertSee('تأجيل &lt;i&gt;الاجتماع&lt;/i&gt;', false)->assertDontSee('name="reason"', false);
        $this->httpRequest('/staff/calendar/'.$id.'/edit?lang=ar')->assertRedirect(route('staff.calendar.show', ['id' => $id, 'lang' => 'ar']));
        $this->jsonRequest('/staff/calendar/feed?lang=ar&from=2026-11-01&until=2026-11-03')->assertJsonPath('total', 0);
        $this->assertSame(3, $this->database->table('calendar_event_revisions')->where('event_id', $id)->count());
    }

    public function test_owner_intervention_requires_a_human_reason_and_lists_recipients_by_name(): void
    {
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم التقويم']);
        $this->signInHttp();
        $id = $this->ownerEvent();
        $this->httpRequest('/owner/calendar?lang=en&date=2026-11-01')->assertOk()->assertSee(route('owner.calendar.create', ['lang' => 'en']), false);
        $this->httpRequest('/owner/calendar/'.$id.'?lang=en')->assertOk()->assertSee('Department · VISA')->assertSee('required', false);
        $edit = $this->formKey('/owner/calendar/'.$id.'/edit?lang=ar');
        $this->httpRequest('/owner/calendar/'.$id.'?lang=ar', $this->form(['idempotency_key' => $edit, 'expected_version' => '1', 'reason' => '  ']))
            ->assertRedirect(route('owner.calendar.edit', ['id' => $id, 'lang' => 'ar']));
        $this->assertSame(1, (int) $this->database->table('calendar_events')->where('id', $id)->value('version'));
        $this->httpRequest('/owner/calendar/'.$id.'?lang=ar', $this->form(['idempotency_key' => $edit, 'expected_version' => '1', 'reason' => 'تصحيح الوقت', 'audience' => 'company', 'department_ids' => [(string) $this->staff['department']]]))
            ->assertRedirect(route('owner.calendar.show', ['id' => $id, 'lang' => 'ar']));
        $this->assertSame(['company', 2], [$this->database->table('calendar_events')->where('id', $id)->value('audience'), (int) $this->database->table('calendar_events')->where('id', $id)->value('version')]);
        $this->assertSame('تصحيح الوقت', $this->database->table('calendar_event_revisions')->where('event_id', $id)->where('version', 2)->value('reason'));
    }

    public function test_choices_stay_inside_the_head_department_and_sessions_end_explicitly(): void
    {
        $this->staffHttp('department_head');
        $other = app(Departments::class)->createForOwner($this->session, ['code' => 'RES', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations', 'display_order' => 2]);
        // Fixture row written directly: an active second department the head must never be offered.
        $this->database->table('departments')->where('id', $other)->update(['status' => 'active']);
        $this->jsonRequest('/staff/calendar/options?kind=departments&lang=en')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->staff['department']);
        $this->jsonRequest('/staff/calendar/options?kind=departments&q=RES&lang=en')->assertOk()->assertJsonCount(0, 'data');
        $this->jsonRequest('/staff/calendar/options?kind=users&lang=en')->assertOk()->assertJsonPath('data.0.id', $this->staff['id'])->assertJsonPath('next_page', null);
        $this->jsonRequest('/staff/calendar/options?kind=secret&lang=en')->assertStatus(422);
        // A forged department identifier is refused by the command and never labelled on the form.
        $this->httpRequest('/staff/calendar?lang=en', $this->form(['idempotency_key' => str_repeat('d', 32), 'department_ids' => [(string) $other]]))->assertStatus(303);
        $this->httpRequest('/staff/calendar/create?lang=en')->assertOk()->assertDontSee('Reservations')->assertSee('#'.$other);
        $this->assertSame(0, $this->database->table('calendar_events')->count());

        // Fixture: the staff sessions end as an administrative status change would end them.
        $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->whereNull('revoked_at')
            ->update(['revoked_at' => DB::raw('UTC_TIMESTAMP(6)'), 'revocation_reason' => 'status_changed']);
        $this->httpRequest('/staff/calendar?lang=en')->assertRedirect(route('login', ['lang' => 'en']));
        $this->jsonRequest('/staff/calendar/feed?lang=en&from=2026-11-01&until=2026-11-02')->assertStatus(401)->assertJsonStructure(['message']);
    }
}
