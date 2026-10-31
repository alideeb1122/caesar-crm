<?php

namespace Tests\Feature;

use App\Calendar\CalendarChanges;
use Illuminate\Database\QueryException;
use Tests\Support\CalendarTestCase;

class CalendarNotificationsTest extends CalendarTestCase
{
    private int $sequence = 0;

    public function test_company_notice_reaches_each_eligible_user_once_in_their_locale_without_content(): void
    {
        $this->publisher('hr');
        $other = $this->department('OTHER');
        $closed = $this->department('CLOSED', 'inactive');
        $colleague = $this->user('employee', $this->staff['department']);
        $head = $this->user('department_head', $other, 'en');
        // Inactive department, HR role outside HR, no department, suspended account: none is an eligible calendar viewer.
        $this->user('employee', $closed);
        $this->user('hr', $other);
        $this->user('employee', null);
        $this->user('employee', $other, 'ar', 'suspended');
        $outboxBefore = $this->database->table('outbox_events')->count();
        $financeBefore = $this->database->table('finance_notifications')->count();
        $created = $this->createEvent(['audience' => 'company', 'department_ids' => []]);
        $revision = (int) $this->database->table('calendar_event_revisions')->where('event_id', $created['id'])->value('id');
        $event = $this->database->table('notification_events')->where('source_module', 'calendar')->sole();
        $this->assertSame(['calendar:'.$revision.':calendar_event', 'calendar_event', null, $revision, 'open', null],
            [$event->event_key, $event->kind, $event->department_id, (int) $event->calendar_event_revision_id, $event->state, $event->resolved_at]);
        $expected = [$this->ownerId(), $colleague, $head];
        sort($expected);
        $inbox = $this->inbox($revision, 'calendar_event');
        // The HR publisher is the actor (D-269) and is not notified about their own appointment.
        $this->assertSame($expected, array_keys($inbox));
        foreach ($inbox as $row) {
            $this->assertSame(['calendar_notices.created', '/', 'normal', null], [$row->title_key, $row->target_path, $row->priority, $row->read_at]);
        }
        $this->assertSame('A new appointment was published in your calendar scope.', $inbox[$head]->safe_summary);
        $this->assertSame('نُشر موعد جديد ضمن نطاقك في التقويم.', $inbox[$colleague]->safe_summary);
        $this->assertStringNotContainsString('اجتماع القسم', json_encode(array_values($inbox), JSON_UNESCAPED_UNICODE));
        $this->assertSame([$outboxBefore, $financeBefore], [$this->database->table('outbox_events')->count(), $this->database->table('finance_notifications')->count()]);
    }

    public function test_department_notice_goes_to_current_members_only_never_to_the_owner_automatically(): void
    {
        $this->publisher();
        $member = $this->user('employee', $this->staff['department'], 'en');
        $this->user('employee', $this->department('OTHER'));
        $created = $this->createEvent();
        $this->assertSame([$member], array_keys($this->inbox($this->revision($created['id'], 1), 'calendar_event')));
        // The Owner monitors every event but is not a recipient of a departmental one, so cancelling notifies the members only.
        $this->cancel($created['id'], 'c', 1, 'إلغاء بقرار الإدارة', true);
        $inbox = $this->inbox($this->revision($created['id'], 2), 'calendar_event');
        $this->assertSame([$this->staff['id'], $member], array_keys($inbox));
        $this->assertSame(['calendar_notices.cancelled', 'An appointment in your calendar scope was cancelled.'], [$inbox[$member]->title_key, $inbox[$member]->safe_summary]);
        $this->assertSame(0, $this->database->table('user_notifications')->where('recipient_user_id', $this->ownerId())->count());
        $this->assertStringNotContainsString('إلغاء بقرار الإدارة', json_encode(array_values($inbox), JSON_UNESCAPED_UNICODE));
    }

    public function test_selected_users_are_limited_by_the_current_boundary_without_creator_or_moved_user_notices(): void
    {
        $this->publisher();
        $stays = $this->user('employee', $this->staff['department']);
        $moves = $this->user('employee', $this->staff['department']);
        $audience = ['audience' => 'users', 'department_ids' => [], 'user_ids' => [$stays, $moves]];
        $created = $this->createEvent($audience);
        $this->assertSame([$stays, $moves], array_keys($this->inbox($this->revision($created['id'], 1), 'calendar_event')));
        $this->database->table('users')->where('id', $moves)->update(['current_department_id' => $this->department('OTHER')]);
        $this->update($created['id'], $audience + ['title' => 'تصحيح العنوان'], 'o', 1, 'تصحيح', true);
        // The head-bounded event no longer reaches the moved user; the head is its creator, not a selected recipient.
        $revision = $this->revision($created['id'], 2);
        $this->assertSame([$stays], array_keys($this->inbox($revision, 'calendar_event')));
        $this->assertSame([], $this->inbox($revision, 'calendar_scope_removed'));
        $this->assertSame(0, $this->database->table('user_notifications')->whereIn('recipient_user_id', [$this->staff['id'], $this->ownerId()])->count());
    }

    public function test_owner_retarget_tells_removed_recipients_only_that_it_left_their_scope(): void
    {
        $this->publisher();
        $member = $this->user('employee', $this->staff['department'], 'en');
        $other = $this->department('OTHER');
        $newcomer = $this->user('employee', $other);
        $created = $this->createEvent();
        $this->update($created['id'], ['title' => 'عنوان جديد سري', 'department_ids' => [$other]], 'o', 1, 'نقل لقسم آخر', true);
        $revision = $this->revision($created['id'], 2);
        $this->assertSame([$newcomer], array_keys($this->inbox($revision, 'calendar_event')));
        $removed = $this->inbox($revision, 'calendar_scope_removed');
        $this->assertSame([$this->staff['id'], $member], array_keys($removed));
        $this->assertSame('calendar:'.$revision.':calendar_scope_removed',
            $this->database->table('notification_events')->where('calendar_event_revision_id', $revision)->where('kind', 'calendar_scope_removed')->value('event_key'));
        $this->assertSame(['لم يعد الموعد ضمن نطاقك', 'The appointment is no longer within your scope'],
            [$removed[$this->staff['id']]->safe_summary, $removed[$member]->safe_summary]);
        foreach ($removed as $row) {
            $this->assertSame(['calendar_notices.scope_removed', '/', 'normal', null], [$row->title_key, $row->target_path, $row->priority, $row->read_at]);
        }
        $all = json_encode($this->database->table('user_notifications')->get(), JSON_UNESCAPED_UNICODE);
        foreach (['عنوان جديد سري', 'اجتماع القسم', 'نقل لقسم آخر', '/calendar'] as $content) {
            $this->assertStringNotContainsString($content, $all);
        }
    }

    public function test_publisher_narrowing_also_sends_only_the_generic_removal_notice(): void
    {
        $this->publisher();
        $kept = $this->user('employee', $this->staff['department']);
        $dropped = $this->user('employee', $this->staff['department']);
        $created = $this->createEvent();
        $this->update($created['id'], ['audience' => 'users', 'department_ids' => [], 'user_ids' => [$kept]]);
        $revision = $this->revision($created['id'], 2);
        $this->assertSame([$kept], array_keys($this->inbox($revision, 'calendar_event')));
        $this->assertSame([$dropped], array_keys($this->inbox($revision, 'calendar_scope_removed')));
        $this->assertSame('لم يعد الموعد ضمن نطاقك', $this->inbox($revision, 'calendar_scope_removed')[$dropped]->safe_summary);
    }

    public function test_actor_never_receives_a_notice_about_their_own_create_update_or_cancel(): void
    {
        $this->publisher();
        $member = $this->user('employee', $this->staff['department']);
        $audience = ['audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->staff['id'], $member]];
        $created = $this->createEvent($audience);
        $this->update($created['id'], $audience + ['title' => 'تعديل']);
        $this->cancel($created['id'], 'c', 2);
        foreach ([1 => 'created', 2 => 'updated', 3 => 'cancelled'] as $version => $notice) {
            $inbox = $this->inbox($this->revision($created['id'], $version), 'calendar_event');
            $this->assertSame([$member], array_keys($inbox));
            $this->assertSame('calendar_notices.'.$notice, $inbox[$member]->title_key);
        }
        $this->assertSame(0, $this->database->table('user_notifications')->where('recipient_user_id', $this->staff['id'])->count());
        $this->assertSame(3, $this->database->table('user_notifications')->where('recipient_user_id', $member)->count());
    }

    public function test_no_shared_event_is_written_when_nobody_but_the_actor_is_in_the_audience(): void
    {
        $this->publisher();
        $created = $this->createEvent();
        $this->cancel($created['id']);
        $this->assertSame(0, $this->database->table('notification_events')->where('source_module', 'calendar')->count());
        $this->assertSame(2, $this->database->table('calendar_event_revisions')->count());
    }

    public function test_replays_return_the_original_result_without_a_second_notice(): void
    {
        $this->publisher();
        $this->user('employee', $this->staff['department']);
        $created = $this->createEvent();
        $updated = $this->update($created['id'], ['title' => 'تعديل'], 'u');
        $cancelled = $this->cancel($created['id'], 'c', 2);
        $replays = [$this->createEvent(), $this->update($created['id'], ['title' => 'تعديل'], 'u'), $this->cancel($created['id'], 'c', 2)];
        $this->assertSame([true, true, true], array_column($replays, 'replayed'));
        $this->assertSame([$updated['revision_id'], $cancelled['revision_id']], [$replays[1]['revision_id'], $replays[2]['revision_id']]);
        $this->assertSame(3, $this->database->table('notification_events')->where('source_module', 'calendar')->count());
        $this->assertSame(3, $this->database->table('user_notifications')->count());
    }

    public function test_inbox_or_audit_failure_rolls_back_the_command_event_revision_audit_and_notices_together(): void
    {
        $this->publisher();
        $this->user('employee', $this->staff['department']);
        $created = $this->createEvent();
        $this->database->unprepared("CREATE TRIGGER calendar_notice_failure_test BEFORE INSERT ON user_notifications FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'calendar_notice_failure_test'; END");
        try {
            foreach ([fn () => $this->createEvent([], '2'), fn () => $this->update($created['id'], ['title' => 'تعديل']), fn () => $this->cancel($created['id'])] as $command) {
                try {
                    $command();
                    $this->fail('A command whose notices fail must not commit.');
                } catch (QueryException $error) {
                    $this->assertSame(1644, (int) $error->errorInfo[1]);
                }
            }
        } finally {
            $this->database->unprepared('DROP TRIGGER calendar_notice_failure_test');
        }
        $this->database->unprepared("CREATE TRIGGER calendar_notice_audit_failure_test BEFORE INSERT ON audit_events FOR EACH ROW BEGIN IF NEW.event_type = 'calendar_event.created' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'calendar_notice_audit_failure_test'; END IF; END");
        try {
            $this->createEvent([], '3');
            $this->fail('A creation without its audit record must not commit.');
        } catch (QueryException $error) {
            $this->assertSame(1644, (int) $error->errorInfo[1]);
        } finally {
            $this->database->unprepared('DROP TRIGGER calendar_notice_audit_failure_test');
        }
        $this->assertSame([1, 1, 'active'], [$this->database->table('calendar_events')->count(), (int) $this->database->table('calendar_events')->value('version'), $this->database->table('calendar_events')->value('status')]);
        $this->assertSame(1, $this->database->table('calendar_event_revisions')->count());
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'like', 'calendar_event.%')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'like', 'calendar_event.%')->count());
        $this->assertSame([1, 1], [$this->database->table('notification_events')->where('source_module', 'calendar')->count(), $this->database->table('user_notifications')->count()]);
        $this->assertFalse($this->cancel($created['id'])['replayed']);
    }

    /** @return array<int, object> calendar inbox rows of one revision and kind, keyed by recipient in ID order */
    private function inbox(int $revision, string $kind): array
    {
        return $this->database->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
            ->where('e.calendar_event_revision_id', $revision)->where('e.kind', $kind)->orderBy('n.recipient_user_id')
            ->get(['n.recipient_user_id', 'n.title_key', 'n.safe_summary', 'n.target_path', 'n.priority', 'n.read_at'])
            ->keyBy(fn (object $row): int => (int) $row->recipient_user_id)->all();
    }

    private function revision(int $event, int $version): int
    {
        return (int) $this->database->table('calendar_event_revisions')->where('event_id', $event)->where('version', $version)->value('id');
    }

    private function department(string $code, string $status = 'active'): int
    {
        return (int) $this->database->table('departments')->insertGetId([
            'code' => $code, 'name_ar' => 'قسم', 'name_en' => 'Department', 'display_order' => 0, 'status' => $status,
            'created_at' => '2026-10-31 00:00:00', 'updated_at' => '2026-10-31 00:00:00',
        ]);
    }

    /** A plain recipient row; it never signs in, it only has to be selected or skipped by the recipient rules. */
    private function user(string $role, ?int $department, string $locale = 'ar', string $status = 'active'): int
    {
        $this->database->table('roles')->insertOrIgnore([
            'key' => $role, 'name_ar' => 'دور', 'name_en' => 'Role', 'is_system' => 1, 'created_at' => '2026-10-31 00:00:00', 'updated_at' => '2026-10-31 00:00:00',
        ]);

        return (int) $this->database->table('users')->insertGetId([
            'account_code' => 'CALN'.++$this->sequence, 'display_name_ar' => 'مستلم', 'display_name_en' => 'Recipient', 'must_change_password' => 0,
            'current_department_id' => $department, 'current_role_id' => $this->database->table('roles')->where('key', $role)->value('id'),
            'preferred_locale' => $locale, 'status' => $status, 'created_at' => '2026-10-31 00:00:00', 'updated_at' => '2026-10-31 00:00:00',
        ]);
    }

    private function ownerId(): int
    {
        return (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
    }

    private function update(int $id, array $overrides = [], string $key = 'u', int $version = 1, ?string $reason = null, bool $owner = false): array
    {
        return $this->change('update', $id, ['idempotency_key' => str_repeat($key, 32), 'expected_version' => $version,
            'event' => $this->draft($overrides)] + ($reason === null ? [] : ['reason' => $reason]), $owner);
    }

    private function cancel(int $id, string $key = 'c', int $version = 1, ?string $reason = null, bool $owner = false): array
    {
        return $this->change('cancel', $id, ['idempotency_key' => str_repeat($key, 32), 'expected_version' => $version]
            + ($reason === null ? [] : ['reason' => $reason]), $owner);
    }

    private function change(string $method, int $id, array $command, bool $owner): array
    {
        return $owner
            ? app(CalendarChanges::class)->{$method.'ForOwner'}($this->session, $id, $command)
            : app(CalendarChanges::class)->{$method.'ForStaff'}($this->staffSession, $id, $command);
    }
}
