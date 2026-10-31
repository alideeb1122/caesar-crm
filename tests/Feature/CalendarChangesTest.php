<?php

namespace Tests\Feature;

use App\Calendar\CalendarChanges;
use App\Calendar\CalendarEvents;
use App\Calendar\CalendarFeed;
use App\Identity\StaffLogin;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CalendarTestCase;

class CalendarChangesTest extends CalendarTestCase
{
    public static function creators(): array
    {
        return ['department head' => ['department_head', []], 'hr' => ['hr', ['audience' => 'company', 'department_ids' => []]]];
    }

    #[DataProvider('creators')]
    public function test_creator_update_appends_revision_and_keeps_previous_content_without_side_effects(string $role, array $audience): void
    {
        $this->publisher($role);
        $outboxBefore = $this->database->table('outbox_events')->count();
        $created = $this->createEvent($audience);
        $before = $this->database->table('calendar_events')->where('id', $created['id'])->first();
        $updated = $this->update($created['id'], $audience + ['title' => 'اجتماع معدل', 'label' => 'administrative']);
        $this->assertSame([$created['id'], 2, false], [$updated['id'], $updated['version'], $updated['replayed']]);
        $row = $this->database->table('calendar_events')->where('id', $created['id'])->first();
        $this->assertSame(['اجتماع معدل', 'administrative', 'active', 2], [$row->title, $row->label, $row->status, (int) $row->version]);
        $this->assertSame([$before->creator_user_id, $before->creator_role, $before->owner_department_id, $before->creation_command_id],
            [$row->creator_user_id, $row->creator_role, $row->owner_department_id, $row->creation_command_id]);
        $revisions = $this->database->table('calendar_event_revisions')->where('event_id', $created['id'])->orderBy('version')->get();
        $this->assertSame('اجتماع القسم', json_decode($revisions[0]->snapshot_json, true)['title']);
        $this->assertSame(['updated', 'publisher_updated', $updated['revision_id']], [$revisions[1]->action, $revisions[1]->reason, (int) $revisions[1]->id]);
        $this->assertSame('اجتماع معدل', json_decode($revisions[1]->snapshot_json, true)['title']);
        $audit = $this->database->table('audit_events')->where('event_type', 'calendar_event.updated')->sole();
        $this->assertSame('publisher_updated', $audit->reason);
        $boundary = $role === 'department_head' ? $this->staff['department'] : null;
        $this->assertSame($boundary, $row->audience_department_id === null ? null : (int) $row->audience_department_id);
        $this->assertSame(['version' => 1, 'audience' => $before->audience, 'label' => 'business', 'audience_department_id' => $boundary], json_decode($audit->before_json, true));
        $this->assertSame(['version' => 2, 'audience' => $before->audience, 'label' => 'administrative', 'audience_department_id' => $boundary, 'reason_source' => 'system'],
            json_decode($audit->after_json, true));
        $command = $this->database->table('command_attempts')->where('command_type', 'calendar_event.update')->sole();
        $this->assertSame(['event:'.$created['id'], 'calendar_event_revision', $updated['revision_id']], [$command->scope_key, $command->result_kind, (int) $command->result_id]);
        $this->assertSame($outboxBefore, $this->database->table('outbox_events')->count());
    }

    public function test_cancellation_is_marked_history_that_keeps_content_and_can_never_be_changed_again(): void
    {
        $this->publisher();
        $created = $this->createEvent();
        $cancelled = $this->cancel($created['id'], 'c', 1, 'تأجيل الاجتماع');
        $row = $this->database->table('calendar_events')->where('id', $created['id'])->first();
        $this->assertSame(['cancelled', 2, $this->staff['id'], 'تأجيل الاجتماع', 'اجتماع القسم'],
            [$row->status, (int) $row->version, (int) $row->cancelled_by_user_id, $row->cancel_reason, $row->title]);
        $this->assertSame($row->updated_at, $row->cancelled_at);
        $this->assertSame([$this->staff['department']], $this->database->table('calendar_event_departments')->where('event_id', $created['id'])->pluck('department_id')->map(fn ($id): int => (int) $id)->all());
        $snapshots = $this->database->table('calendar_event_revisions')->where('event_id', $created['id'])->orderBy('version')->pluck('snapshot_json');
        $this->assertSame(json_decode($snapshots[0], true), json_decode($snapshots[1], true));
        $this->assertSame((int) $row->audience_department_id, $this->staff['department']);
        $this->assertSame(['version' => 2, 'audience' => 'departments', 'label' => 'business', 'audience_department_id' => $this->staff['department'], 'reason_source' => 'human'],
            json_decode($this->database->table('audit_events')->where('event_type', 'calendar_event.cancelled')->sole()->after_json, true));
        $this->assertSame(0, app(CalendarFeed::class)->forStaff($this->staffSession, ['from' => '2026-11-01', 'until' => '2026-11-02'])->total());
        foreach ([fn () => $this->update($created['id'], [], 'v', 2), fn () => $this->cancel($created['id'], 'w', 2)] as $change) {
            try {
                $change();
                $this->fail('A cancelled appointment cannot change.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('event', $error->errors());
            }
        }
        $this->assertSame(2, $this->database->table('calendar_event_revisions')->count());
        $this->assertSame($cancelled['revision_id'], (int) $this->database->table('calendar_event_revisions')->where('version', 2)->value('id'));
    }

    public function test_stale_expected_version_is_a_conflict_without_writing(): void
    {
        $this->publisher();
        $created = $this->createEvent();
        $this->update($created['id'], ['title' => 'أول تعديل']);
        try {
            $this->update($created['id'], ['title' => 'تعديل قديم'], 's', '1');
            $this->fail('A stale version must not overwrite a newer one.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('expected_version', $error->errors());
        }
        $this->assertSame('أول تعديل', $this->database->table('calendar_events')->value('title'));
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'calendar_event.update')->count());
    }

    public function test_same_key_replay_returns_the_original_revision_after_later_update_and_cancel(): void
    {
        $this->publisher();
        $created = $this->createEvent();
        $first = $this->update($created['id'], ['title' => 'أول تعديل'], 'a');
        $this->update($created['id'], ['title' => 'ثاني تعديل'], 'b', 2);
        $cancel = $this->cancel($created['id'], 'c', 3);
        $replays = [$this->update($created['id'], ['title' => 'أول تعديل'], 'a'), $this->cancel($created['id'], 'c', 3)];
        $this->assertSame([$created['id'], $first['revision_id'], 2, true], [$replays[0]['id'], $replays[0]['revision_id'], $replays[0]['version'], $replays[0]['replayed']]);
        $this->assertSame([$cancel['revision_id'], 4, true], [$replays[1]['revision_id'], $replays[1]['version'], $replays[1]['replayed']]);
        $this->assertSame(4, $this->database->table('calendar_event_revisions')->count());
        $this->assertSame('ثاني تعديل', $this->database->table('calendar_events')->value('title'));
        try {
            $this->update($created['id'], ['title' => 'محتوى مختلف'], 'a');
            $this->fail('The same key cannot carry different content.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('idempotency_key', $error->errors());
        }
        $this->assertSame(4, $this->database->table('calendar_event_revisions')->count());
    }

    public static function invalidCommands(): array
    {
        $event = ['title' => 'x', 'label' => 'business', 'audience' => 'company', 'all_day' => '1', 'start_date' => '2026-11-01', 'end_date' => '2026-11-01'];

        return [
            'unknown field' => ['update', ['creator_user_id' => 1], 'creator_user_id'],
            'event on cancel' => ['cancel', ['event' => $event], 'event'],
            'missing event' => ['update', ['event' => null], 'event'],
            'short key' => ['cancel', ['idempotency_key' => 'short'], 'idempotency_key'],
            'zero version' => ['cancel', ['expected_version' => 0], 'expected_version'],
            'padded version' => ['cancel', ['expected_version' => '01'], 'expected_version'],
            'float version' => ['cancel', ['expected_version' => 1.0], 'expected_version'],
            'overflowing int version' => ['cancel', ['expected_version' => PHP_INT_MAX], 'expected_version'],
            'overflowing string version' => ['cancel', ['expected_version' => (string) PHP_INT_MAX], 'expected_version'],
            'bidi reason' => ['cancel', ['reason' => "سبب\u{202E}"], 'reason'],
            'long reason' => ['cancel', ['reason' => str_repeat('س', 1001)], 'reason'],
            'array reason' => ['cancel', ['reason' => ['سبب']], 'reason'],
        ];
    }

    #[DataProvider('invalidCommands')]
    public function test_invalid_commands_are_refused_before_any_write(string $method, array $overrides, string $field): void
    {
        $this->publisher();
        $created = $this->createEvent();
        $command = array_replace(['idempotency_key' => str_repeat('k', 32), 'expected_version' => 1] + ($method === 'update' ? ['event' => $this->draft()] : []), $overrides);
        try {
            app(CalendarChanges::class)->{$method.'ForStaff'}($this->staffSession, $created['id'], $command);
            $this->fail('An invalid command must be refused.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
        }
        $this->assertSame(1, (int) $this->database->table('calendar_events')->value('version'));
        $this->assertSame(0, $this->database->table('command_attempts')->whereIn('command_type', ['calendar_event.update', 'calendar_event.cancel'])->count());
    }

    public static function blankOwnerReasons(): array
    {
        return ['missing' => [null], 'empty' => [''], 'spaces' => ["  \u{00A0} "]];
    }

    #[DataProvider('blankOwnerReasons')]
    public function test_owner_intervention_requires_a_human_reason_even_for_own_events(?string $reason): void
    {
        $this->publisher();
        $own = app(CalendarEvents::class)->createForOwner($this->session, str_repeat('o', 32), $this->draft());
        try {
            $this->cancel($own['id'], 'r', 1, $reason, true);
            $this->fail('The Owner must state a reason.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('reason', $error->errors());
        }
        $this->assertSame('active', $this->database->table('calendar_events')->value('status'));
    }

    /** D-266 superseded the earlier unwritten refusal of an Owner company retarget here; see the retarget cases below. */
    public function test_owner_content_correction_within_the_department_keeps_readable_reason_and_head_management(): void
    {
        $this->publisher();
        $created = $this->createEvent();
        $changed = $this->update($created['id'], ['title' => 'تصحيح الإدارة'], 'o', 1, '  تصحيح عنوان خاطئ ', true);
        $row = $this->database->table('calendar_events')->where('id', $created['id'])->first();
        $this->assertSame(['تصحيح الإدارة', $this->staff['id'], 'department_head', $this->staff['department']],
            [$row->title, (int) $row->creator_user_id, $row->creator_role, (int) $row->owner_department_id]);
        $revision = $this->database->table('calendar_event_revisions')->where('id', $changed['revision_id'])->first();
        $owner = (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
        $this->assertSame([$owner, 'تصحيح عنوان خاطئ'], [(int) $revision->actor_user_id, $revision->reason]);
        $audit = $this->database->table('audit_events')->where('event_type', 'calendar_event.updated')->sole();
        $this->assertSame([$owner, 'تصحيح عنوان خاطئ', 'human'], [(int) $audit->actor_user_id, $audit->reason, json_decode($audit->after_json, true)['reason_source']]);
        // The creator keeps managing the corrected event at its new version.
        $this->assertSame($this->staff['department'], (int) $this->database->table('calendar_events')->value('audience_department_id'));
        $this->assertSame(3, $this->cancel($created['id'], 'p', 2)['version']);
    }

    public static function ownerRetargets(): array
    {
        return ['company' => ['company'], 'other department' => ['other_department'], 'user outside the department' => ['outside_user']];
    }

    #[DataProvider('ownerRetargets')]
    public function test_owner_retarget_broadens_a_head_event_without_rewriting_its_origin_or_keeping_head_control(string $target): void
    {
        $this->publisher();
        $created = $this->createEvent();
        $other = $this->otherDepartment();
        $this->update($created['id'], ['title' => 'تعديل الرئيس'], 'n');
        $this->update($created['id'], match ($target) {
            'company' => ['audience' => 'company', 'department_ids' => []],
            'other_department' => ['department_ids' => [$other]],
            default => ['audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->ownerId()]],
        }, 'o', 2, 'توسيع بقرار الإدارة', true);
        $row = $this->database->table('calendar_events')->where('id', $created['id'])->first();
        $this->assertSame([3, $this->staff['id'], 'department_head', $this->staff['department'], null],
            [(int) $row->version, (int) $row->creator_user_id, $row->creator_role, (int) $row->owner_department_id, $row->audience_department_id]);
        $audit = $this->database->table('audit_events')->where('event_type', 'calendar_event.updated')->where('actor_user_id', $this->ownerId())->sole();
        $this->assertSame([$this->staff['department'], null, 'توسيع بقرار الإدارة'],
            [json_decode($audit->before_json, true)['audience_department_id'], json_decode($audit->after_json, true)['audience_department_id'], $audit->reason]);
        // D-266 changes the audience, not just edit permission: an excluded former publisher cannot read the new content.
        $visible = app(CalendarFeed::class)->detailForStaff($this->staffSession, $created['id']);
        $target === 'company' ? $this->assertNotNull($visible) : $this->assertNull($visible);
        if ($visible !== null) {
            $this->assertObjectNotHasProperty('department_ids', $visible);
            $this->assertObjectNotHasProperty('user_ids', $visible);
        }
        // The original head neither keeps control nor regains it by replaying the earlier narrow update.
        foreach ([fn () => $this->update($created['id'], ['title' => 'تعديل الرئيس'], 'n'), fn () => $this->cancel($created['id'], 'h', 3)] as $change) {
            try {
                $change();
                $this->fail('An Owner-expanded event is outside head management.');
            } catch (AuthorizationException|ValidationException $error) {
                $this->assertInstanceOf($target === 'company' ? AuthorizationException::class : ValidationException::class, $error);
                $this->assertSame(3, (int) $this->database->table('calendar_events')->value('version'));
            }
        }
        if ($target === 'other_department') {
            // A real head of the new target department reads it through its current session, without managing it.
            $this->transferStaff($other);
            $this->assertSame(1, app(CalendarFeed::class)->forStaff($this->staffSession, ['from' => '2026-11-01', 'until' => '2026-11-02'])->total());
            $visible = app(CalendarFeed::class)->detailForStaff($this->staffSession, $created['id']);
            $this->assertNotNull($visible);
            $this->assertObjectNotHasProperty('department_ids', $visible);
            $this->assertObjectNotHasProperty('user_ids', $visible);
            $this->expectException(AuthorizationException::class);
            $this->update($created['id'], ['department_ids' => [$other]], 't', 3);
        }
        // Returning the audience to the creation department restores the boundary and head management.
        $this->update($created['id'], ['title' => 'عودة للقسم'], 'r', 3, 'إعادة للقسم', true);
        $this->assertSame($this->staff['department'], (int) $this->database->table('calendar_events')->value('audience_department_id'));
        $this->assertSame(5, $this->cancel($created['id'], 'p', 4)['version']);
    }

    public function test_owner_content_edit_keeps_the_head_boundary_for_a_recipient_who_moved(): void
    {
        $this->publisher();
        $audience = ['audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->staff['id']]];
        $created = $this->createEvent($audience);
        $this->transferStaff($this->otherDepartment());
        $this->update($created['id'], $audience + ['title' => 'تصحيح العنوان'], 'o', 1, 'تصحيح عنوان', true);
        $row = $this->database->table('calendar_events')->where('id', $created['id'])->first();
        $this->assertSame(['تصحيح العنوان', 2, $this->staff['department']], [$row->title, (int) $row->version, (int) $row->audience_department_id]);
        $this->assertNull(app(CalendarFeed::class)->detailForStaff($this->staffSession, $created['id']));
        $this->expectException(ValidationException::class);
        $this->cancel($created['id'], 'c', 2);
    }

    public static function foreignEvents(): array
    {
        return [
            'employee recipient' => ['employee', 'employee_user', AuthorizationException::class],
            'head on owner department event' => ['department_head', 'department', AuthorizationException::class],
            'head on hidden owner event' => ['department_head', 'owner_user', ValidationException::class],
            'missing event' => ['department_head', 'missing', ValidationException::class],
        ];
    }

    /** @param class-string<\Throwable> $expected */
    #[DataProvider('foreignEvents')]
    public function test_staff_cannot_manage_events_of_another_creator_or_learn_hidden_ones(string $role, string $target, string $expected): void
    {
        $this->publisher($role);
        $owner = (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
        $event = app(CalendarEvents::class)->createForOwner($this->session, str_repeat('o', 32), $this->draft(match ($target) {
            'employee_user' => ['audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->staff['id']]],
            'owner_user', 'missing' => ['audience' => 'users', 'department_ids' => [], 'user_ids' => [$owner]],
            default => [],
        }));
        $id = $target === 'missing' ? $event['id'] + 1000 : $event['id'];
        foreach ([fn () => $this->update($id, [], 'u'), fn () => $this->cancel($id, 'c')] as $change) {
            try {
                $change();
                $this->fail('Another creator\'s event must stay out of reach.');
            } catch (AuthorizationException|ValidationException $error) {
                $this->assertInstanceOf($expected, $error);
                if ($error instanceof ValidationException) {
                    $this->assertSame([__('calendar.not_found')], $error->errors()['event']);
                }
            }
        }
        $this->assertSame([1, 'active'], [(int) $this->database->table('calendar_events')->value('version'), $this->database->table('calendar_events')->value('status')]);
        $this->assertSame(0, $this->database->table('command_attempts')->whereIn('command_type', ['calendar_event.update', 'calendar_event.cancel'])->count());
    }

    public static function lostRights(): array
    {
        return ['demoted to employee' => ['demoted'], 'transferred department' => ['transferred'], 'escalated audience' => ['escalated']];
    }

    #[DataProvider('lostRights')]
    public function test_a_head_never_regains_control_through_demotion_transfer_or_a_wider_audience(string $change): void
    {
        $this->publisher();
        $created = $this->createEvent();
        $other = $this->otherDepartment();
        if ($change === 'demoted') {
            // Roles are created on demand; this isolated head fixture has not created an employee role yet.
            $this->database->table('roles')->insertOrIgnore([
                'key' => 'employee', 'name_ar' => 'موظف', 'name_en' => 'Employee', 'is_system' => 1,
                'created_at' => '2026-10-31 00:00:00', 'updated_at' => '2026-10-31 00:00:00',
            ]);
        }
        if ($change !== 'escalated') {
            $this->database->table('users')->where('id', $this->staff['id'])->update($change === 'demoted'
                ? ['current_role_id' => $this->database->table('roles')->where('key', 'employee')->value('id')]
                : ['current_department_id' => $other]);
            $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        }
        foreach ([['department_ids' => [$other]], ['audience' => 'company', 'department_ids' => []], []] as $overrides) {
            if ($change === 'escalated' && $overrides === []) {
                continue;
            }
            try {
                $this->update($created['id'], $overrides, 'g');
                $this->fail('Lost or wider rights must not manage the event.');
            } catch (AuthorizationException|ValidationException $error) {
                $this->assertInstanceOf($change === 'transferred' ? ValidationException::class : AuthorizationException::class, $error);
            }
        }
        $this->assertSame(1, (int) $this->database->table('calendar_events')->value('version'));
        $this->assertSame(0, $this->database->table('calendar_event_departments')->where('department_id', $other)->count());
    }

    public function test_audit_failure_rolls_back_the_change_revision_audience_and_replay_ledger(): void
    {
        $this->publisher();
        $created = $this->createEvent();
        $this->database->unprepared("CREATE TRIGGER calendar_change_audit_failure_test BEFORE INSERT ON audit_events FOR EACH ROW BEGIN IF NEW.event_type IN ('calendar_event.updated', 'calendar_event.cancelled') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'calendar_change_audit_failure_test'; END IF; END");
        try {
            foreach ([fn () => $this->update($created['id'], ['audience' => 'users', 'department_ids' => [], 'user_ids' => [$this->staff['id']]]), fn () => $this->cancel($created['id'], 'c')] as $change) {
                try {
                    $change();
                    $this->fail('A change without its audit record must not commit.');
                } catch (QueryException $error) {
                    $this->assertSame(1644, (int) $error->errorInfo[1]);
                }
            }
            $row = $this->database->table('calendar_events')->where('id', $created['id'])->first();
            $this->assertSame(['active', 1, 'departments'], [$row->status, (int) $row->version, $row->audience]);
            $this->assertSame(1, $this->database->table('calendar_event_departments')->count());
            $this->assertSame(0, $this->database->table('calendar_event_users')->count());
            $this->assertSame(1, $this->database->table('calendar_event_revisions')->count());
            $this->assertSame(0, $this->database->table('command_attempts')->whereIn('command_type', ['calendar_event.update', 'calendar_event.cancel'])->count());
        } finally {
            $this->database->unprepared('DROP TRIGGER calendar_change_audit_failure_test');
        }
        $this->assertFalse($this->cancel($created['id'], 'c')['replayed']);
    }

    private function otherDepartment(): int
    {
        return (int) $this->database->table('departments')->insertGetId([
            'code' => 'OTHER', 'name_ar' => 'آخر', 'name_en' => 'Other', 'display_order' => 0, 'status' => 'active',
            'created_at' => '2026-10-31 00:00:00', 'updated_at' => '2026-10-31 00:00:00',
        ]);
    }

    /** A real transfer: the old session no longer matches the account, so the head signs in again as current identity. */
    private function transferStaff(int $department): void
    {
        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_department_id' => $department]);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
    }

    private function ownerId(): int
    {
        return (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
    }

    private function update(int $id, array $overrides = [], string $key = 'u', int|string $version = 1, ?string $reason = null, bool $owner = false): array
    {
        return $this->change('update', $id, ['idempotency_key' => str_repeat($key, 32), 'expected_version' => $version,
            'event' => $this->draft($overrides)] + ($reason === null ? [] : ['reason' => $reason]), $owner);
    }

    private function cancel(int $id, string $key = 'c', int|string $version = 1, ?string $reason = null, bool $owner = false): array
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
