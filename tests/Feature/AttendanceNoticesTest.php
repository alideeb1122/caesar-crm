<?php

namespace Tests\Feature;

use App\Attendance\AttendanceCorrections;
use App\Attendance\AttendanceNotices;
use RuntimeException;
use Tests\Support\AttendanceTestCase;

/** D-278: real clock and HR commands produce the notices inside their own transaction; direct calls prove the primitive's replay. */
class AttendanceNoticesTest extends AttendanceTestCase
{
    private const REASON = 'تصحيح موثّق بناء على سجل العمل';

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $events = $this->database->table('notification_events')->where('source_module', 'attendance')->pluck('id');
            $this->database->table('user_notifications')->whereIn('notification_event_id', $events)->delete();
            $this->database->table('notification_events')->whereIn('id', $events)->delete();
        }
        parent::tearDown();
    }

    public function test_a_real_correction_notifies_only_its_subject_once_per_source_and_direct_replay_adds_nothing(): void
    {
        [$adjustmentId, $autoEventId] = $this->correctOverdue($this->openSession());
        $events = $this->database->table('notification_events')->where('source_module', 'attendance')->orderBy('id')
            ->get(['id', 'event_key', 'kind', 'department_id', 'attendance_user_id', 'attendance_adjustment_id', 'attendance_event_id', 'attendance_event_type', 'attendance_event_source', 'state']);
        $this->assertSame([
            ['attendance:attendance_adjusted:'.$adjustmentId, 'attendance_adjusted', $this->staff['department'], $this->staff['id'], $adjustmentId, null, null, null, 'open'],
            ['attendance:attendance_auto_closed:'.$autoEventId, 'attendance_auto_closed', $this->staff['department'], $this->staff['id'], null, $autoEventId, 'clock_out', 'server_auto', 'open'],
        ], $events->map(fn (object $row): array => array_slice(array_map(fn ($value) => is_numeric($value) ? (int) $value : $value, array_values((array) $row)), 1))->all());
        [$adjusted, $closed] = $events->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $this->assertSame($adjusted, $this->produce(fn (AttendanceNotices $notices, string $now): int => $notices->adjusted($adjustmentId, $now)));
        $this->assertSame($closed, $this->produce(fn (AttendanceNotices $notices, string $now): int => $notices->autoClosed($autoEventId, $now)));
        $this->assertSame(2, $this->database->table('notification_events')->where('source_module', 'attendance')->count());
        $inbox = $this->database->table('user_notifications')->whereIn('notification_event_id', [$adjusted, $closed])->orderBy('id')
            ->get(['notification_event_id', 'recipient_user_id', 'title_key', 'safe_summary', 'target_path', 'priority', 'read_at']);
        $this->assertSame([
            [$adjusted, $this->staff['id'], 'attendance_notices.adjusted', __('attendance_notices.adjusted_summary', [], 'ar'), '/staff/attendance', 'normal', null],
            [$closed, $this->staff['id'], 'attendance_notices.auto_closed', __('attendance_notices.auto_closed_summary', [], 'ar'), '/staff/attendance', 'normal', null],
        ], $inbox->map(fn (object $row): array => [(int) $row->notification_event_id, (int) $row->recipient_user_id, $row->title_key, $row->safe_summary,
            $row->target_path, $row->priority, $row->read_at])->all());
        $this->assertStringNotContainsString(self::REASON, $inbox->implode('safe_summary', ' '));
        $this->assertFalse($this->database->table('user_notifications')->where('recipient_user_id', $this->actors['hr']['id'])->exists());
    }

    public function test_a_subject_suspended_before_the_correction_keeps_a_durable_row_for_each_notice(): void
    {
        $started = $this->openSession();
        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
        $this->correctOverdue($started);
        $events = $this->database->table('notification_events')->where('source_module', 'attendance')->pluck('id');
        $this->assertCount(2, $events);
        $this->assertSame(2, $this->database->table('user_notifications')->whereIn('notification_event_id', $events)->where('recipient_user_id', $this->staff['id'])->count());
    }

    public function test_a_historical_subject_now_owner_gets_the_shared_events_but_no_personal_row(): void
    {
        $started = $this->openSession();
        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_role_id' => $this->database->table('roles')->where('key', 'owner')->value('id')]);
        $this->correctOverdue($started);
        $events = $this->database->table('notification_events')->where('source_module', 'attendance')->pluck('kind', 'id');
        $this->assertSame(['attendance_adjusted', 'attendance_auto_closed'], $events->values()->sort()->values()->all());
        $this->assertFalse($this->database->table('user_notifications')->whereIn('notification_event_id', $events->keys())->exists());
    }

    public function test_the_primitive_requires_the_callers_transaction_and_refuses_malformed_or_colliding_sources(): void
    {
        [$adjustmentId, $autoEventId] = $this->correctOverdue($this->openSession());
        $approvalId = $this->approve();
        $clockIn = (int) $this->database->table('attendance_events')->where('source', 'employee')->value('id');
        $this->refusedNotice('Attendance notices require the caller\'s locked user transaction.', fn () => app(AttendanceNotices::class)->adjusted($adjustmentId, '2026-11-01 08:00:00'));
        $this->refusedNotice('Attendance notice source adjustment does not exist.', fn () => $this->produce(fn (AttendanceNotices $notices, string $now): int => $notices->adjusted(PHP_INT_MAX, $now)));
        $this->refusedNotice('Attendance notice source is not an automatic clock out.', fn () => $this->produce(fn (AttendanceNotices $notices, string $now): int => $notices->autoClosed($clockIn, $now)));
        $this->refusedNotice('Attendance notice source is not an automatic clock out.', fn () => $this->produce(fn (AttendanceNotices $notices, string $now): int => $notices->autoClosed(PHP_INT_MAX, $now)));
        $this->assertSame(3, $this->database->table('notification_events')->where('source_module', 'attendance')->count());

        // Isolation for the primitive only: the correction's fresh notice is removed so its key can be taken by the approval's event.
        $fresh = (int) $this->database->table('notification_events')->where('attendance_adjustment_id', $adjustmentId)->value('id');
        $this->database->table('user_notifications')->where('notification_event_id', $fresh)->delete();
        $this->database->table('notification_events')->where('id', $fresh)->delete();
        $this->database->table('notification_events')->where('attendance_adjustment_id', $approvalId)->update(['event_key' => 'attendance:attendance_adjusted:'.$adjustmentId]);
        $this->refusedNotice('Attendance notice key already belongs to a different source.', fn () => $this->produce(fn (AttendanceNotices $notices, string $now): int => $notices->adjusted($adjustmentId, $now)));
        $this->assertSame(2, $this->database->table('notification_events')->where('source_module', 'attendance')->count());
        $this->assertFalse($this->database->table('notification_events')->where('attendance_adjustment_id', $adjustmentId)->exists());
    }

    public function test_an_inbox_failure_inside_a_real_correction_rolls_back_everything_and_the_retry_notifies_once(): void
    {
        $started = $this->openSession();
        $tables = fn (): array => [
            (array) $this->database->table('attendance_sessions')->where('id', $started['session']['id'])->sole(),
            $this->database->table('attendance_adjustments')->count(), $this->database->table('attendance_session_anchors')->count(),
            $this->database->table('attendance_events')->count(), $this->database->table('audit_events')->count(),
            $this->database->table('command_attempts')->where('command_type', 'like', 'attendance.%')->count(),
            $this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count(),
        ];
        $before = $tables();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `user_notifications`')) {
                $armed = false;
                throw new RuntimeException('Injected attendance inbox failure');
            }
        });
        $key = $this->key();
        $this->refusedNotice('Injected attendance inbox failure', fn () => $this->correctOverdue($started, $key));
        $this->assertFalse($armed);
        $this->assertSame($before, $tables());

        $this->correctOverdue($started, $key);
        $this->assertSame(2, $this->database->table('notification_events')->where('source_module', 'attendance')->count());
        $replayed = app(AttendanceCorrections::class)->correctTime($this->actors['hr']['session'], $key, $this->overdue($started));
        $this->assertTrue($replayed['replayed']);
        $this->assertSame(2, $this->database->table('notification_events')->where('source_module', 'attendance')->count());
        $this->assertSame(2, $this->database->table('user_notifications')->where('recipient_user_id', $this->staff['id'])->count());
    }

    /** An open employee session, with an HR account to correct it. */
    private function openSession(): array
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-11-01 10:00:00');

        return $this->clockIn();
    }

    /** A real start correction far enough back that the same command auto closes it: [adjustment ID, server_auto event ID]. */
    private function correctOverdue(array $started, ?string $key = null): array
    {
        $changed = app(AttendanceCorrections::class)->correctTime($this->actors['hr']['session'], $key ?? $this->key(), $this->overdue($started));
        $this->assertSame('pending_review', $changed['session']['status']);

        return [$changed['adjustment']['id'], (int) $this->database->table('attendance_sessions')->where('id', $started['session']['id'])->value('end_event_id')];
    }

    private function overdue(array $started): array
    {
        return ['session_id' => $started['session']['id'], 'version' => $started['session']['version'], 'reason' => self::REASON,
            'start_at_utc' => $this->utc('2026-10-31 09:00')];
    }

    /** A second real adjustment of the pending session (its actual exit); returns the adjustment ID. */
    private function approve(): int
    {
        $session = $this->database->table('attendance_sessions')->where('user_id', $this->staff['id'])->sole();

        return app(AttendanceCorrections::class)->approveAutoClose($this->actors['hr']['session'], $this->key(), [
            'session_id' => $session->id, 'version' => $session->version, 'actual_end_at_utc' => $this->utc('2026-10-31 17:00'),
            'reason' => 'تأكيد وقت الخروج الفعلي بعد المراجعة',
        ])['adjustment']['id'];
    }

    /** The caller's contract for a direct call: one transaction holding the subject's user row lock, with server time. */
    private function produce(callable $produce): int
    {
        return $this->database->transaction(function () use ($produce): int {
            $this->database->table('users')->where('id', $this->staff['id'])->lockForUpdate()->first(['id']);

            return $produce(app(AttendanceNotices::class), $this->database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now);
        });
    }

    private function refusedNotice(string $message, callable $action): void
    {
        try {
            $action();
            $this->fail('The attendance notice must be refused.');
        } catch (RuntimeException $error) {
            $this->assertSame($message, $error->getMessage());
        }
    }
}
