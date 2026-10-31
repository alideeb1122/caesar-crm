<?php

namespace Tests\Feature;

use App\Calendar\CalendarAccess;
use App\Calendar\CalendarEvents;
use App\Calendar\CalendarFeed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CalendarTestCase;

class CalendarEventsTest extends CalendarTestCase
{
    public function test_create_and_exact_replay_keep_one_revision_audit_and_command_without_side_effects(): void
    {
        $this->publisher();
        $outboxBefore = $this->database->table('outbox_events')->count();
        $financeBefore = $this->database->table('finance_notifications')->count();
        $created = $this->createEvent();
        $replayed = $this->createEvent();
        $this->assertSame([$created['id'], 1, true], [$replayed['id'], $replayed['version'], $replayed['replayed']]);
        $this->assertFalse($created['replayed']);
        $row = app(CalendarFeed::class)->detailForStaff($this->staffSession, $created['id']);
        $this->assertSame(['2026-11-01 06:00:00.000000', '2026-11-01 07:00:00.000000'], [$row->starts_at_utc, $row->ends_at_utc]);
        $this->assertSame(1, $this->database->table('calendar_events')->count());
        $this->assertSame(1, $this->database->table('calendar_event_revisions')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'calendar_event.created')->count());
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'calendar_event.create')->count());
        $this->assertSame($outboxBefore, $this->database->table('outbox_events')->count());
        $this->assertSame($financeBefore, $this->database->table('finance_notifications')->count());
    }

    public function test_reused_key_with_different_payload_is_not_a_second_event(): void
    {
        $this->publisher();
        $this->createEvent();
        try {
            $this->createEvent(['title' => 'موعد مختلف']);
            $this->fail('The same command key cannot publish different content.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('idempotency_key', $error->errors());
        }
        $this->assertSame(1, $this->database->table('calendar_events')->count());
        $this->assertSame(1, $this->database->table('calendar_event_revisions')->count());
    }

    public static function deniedScopes(): array
    {
        return ['employee' => ['employee', 'own'], 'head company' => ['department_head', 'company'],
            'head other department' => ['department_head', 'other_department'], 'head other user' => ['department_head', 'owner_user']];
    }

    #[DataProvider('deniedScopes')]
    public function test_publish_never_escapes_current_role_and_department(string $role, string $target): void
    {
        $this->publisher($role);
        $overrides = match ($target) {
            'company' => ['audience' => 'company', 'department_ids' => []],
            'other_department' => ['department_ids' => [(int) $this->database->table('departments')->insertGetId([
                'code' => 'OTHER', 'name_ar' => 'آخر', 'name_en' => 'Other', 'display_order' => 0, 'status' => 'active',
                'created_at' => '2026-10-31 00:00:00', 'updated_at' => '2026-10-31 00:00:00',
            ])]],
            'owner_user' => ['audience' => 'users', 'department_ids' => [], 'user_ids' => [(int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id')]],
            default => [],
        };
        try {
            $this->createEvent($overrides);
            $this->fail('Forbidden publication must fail before creating anything.');
        } catch (AuthorizationException|ValidationException) {
            $this->assertSame(0, $this->database->table('calendar_events')->count());
            $this->assertSame(0, $this->database->table('command_attempts')->where('command_type', 'calendar_event.create')->count());
        }
    }

    public function test_owner_and_hr_can_publish_company_events_but_staff_cannot_use_owner_session_entry(): void
    {
        $this->publisher('hr');
        $draft = $this->draft(['audience' => 'company', 'department_ids' => []]);
        $hr = app(CalendarEvents::class)->createForStaff($this->staffSession, str_repeat('h', 32), $draft);
        $owner = app(CalendarEvents::class)->createForOwner($this->session, str_repeat('o', 32), $draft);
        $this->assertNotSame($hr['id'], $owner['id']);
        $this->assertSame(['hr', 'owner'], $this->database->table('calendar_events')->orderBy('id')->pluck('creator_role')->all());
        $this->assertSame([null, null], $this->database->table('calendar_events')->orderBy('id')->pluck('owner_department_id')->all());
        $this->assertSame(2, app(CalendarFeed::class)->forStaff($this->staffSession, ['from' => '2026-11-01', 'until' => '2026-11-02'])->total());
        $this->expectException(ValidationException::class);
        app(CalendarEvents::class)->createForOwner($this->staffSession, str_repeat('x', 32), $draft);
    }

    public function test_current_department_visibility_and_overlap_boundaries_apply_before_returning_content(): void
    {
        $this->publisher();
        $event = $this->createEvent();
        $feed = app(CalendarFeed::class);
        $this->assertSame(0, $feed->forStaff($this->staffSession, ['from' => '2026-10-31', 'until' => '2026-11-01'])->total());
        $this->assertSame([$event['id']], $feed->forStaff($this->staffSession, ['from' => '2026-11-01', 'until' => '2026-11-02'])->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(0, $feed->forStaff($this->staffSession, ['from' => '2026-11-02', 'until' => '2026-11-03'])->total());
        $this->assertSame(0, $feed->forStaff($this->staffSession, ['from' => '2026-11-01', 'until' => '2026-11-02', 'label' => 'occasion'])->total());
        $other = (object) ['id' => $this->staff['id'] + 100, 'role' => 'employee', 'department_id' => $this->staff['department'] + 100];
        // Real query projection, no fake session: direct detail reads still use the tested locked session entry above.
        $this->assertFalse(app(CalendarAccess::class)->visible($this->database->table('calendar_events'), $other)->where('id', $event['id'])->exists());
        $this->assertNull($feed->detailForStaff($this->staffSession, $event['id'] + 100));
    }

    public function test_audit_failure_rolls_back_event_targets_revision_and_replay_ledger_together(): void
    {
        $this->publisher();
        $this->database->unprepared("CREATE TRIGGER calendar_audit_failure_test BEFORE INSERT ON audit_events FOR EACH ROW BEGIN IF NEW.event_type = 'calendar_event.created' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'calendar_audit_failure_test'; END IF; END");
        try {
            try {
                $this->createEvent();
                $this->fail('An appointment without its audit record must not commit.');
            } catch (QueryException $error) {
                $this->assertSame(1644, (int) $error->errorInfo[1]);
            }
            foreach (['calendar_events', 'calendar_event_departments', 'calendar_event_users', 'calendar_event_revisions'] as $table) {
                $this->assertSame(0, $this->database->table($table)->count(), $table);
            }
            $this->assertSame(0, $this->database->table('command_attempts')->where('command_type', 'calendar_event.create')->count());
        } finally {
            $this->database->unprepared('DROP TRIGGER calendar_audit_failure_test');
        }
        $this->assertFalse($this->createEvent()['replayed']);
    }

    public function test_an_event_targeted_to_employee_is_visible_without_exposing_other_audience_identifiers(): void
    {
        $this->publisher('employee');
        $event = app(CalendarEvents::class)->createForOwner($this->session, str_repeat('p', 32), $this->draft([
            'audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->staff['id']],
        ]));
        $visible = app(CalendarFeed::class)->detailForStaff($this->staffSession, $event['id']);
        $this->assertSame('اجتماع القسم', $visible->title);
        $this->assertFalse(property_exists($visible, 'user_ids'));
        $this->assertFalse(property_exists($visible, 'department_ids'));
        $this->assertSame([$this->staff['id']], app(CalendarFeed::class)->detailForOwner($this->session, $event['id'])->user_ids);
    }
}
