<?php

namespace Tests\Feature;

use App\Attendance\AttendanceCorrections;
use App\Calendar\CalendarEvents;
use App\Notifications\AttendanceInbox;
use App\Notifications\CalendarInbox;
use App\Notifications\NotificationCenter;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\AttendanceTestCase;

/** Real attendance producers, authenticated inbox reads and CSRF requests on MariaDB. */
class AttendanceInboxTest extends AttendanceTestCase
{
    private const REASON = 'PRIVATE HR reason <script>never-display-this</script>';

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $calendar = $this->database->table('notification_events')->where('source_module', 'calendar')->select('id');
            $this->database->table('user_notifications')->whereIn('notification_event_id', $calendar)->delete();
            $this->database->table('notification_events')->where('source_module', 'calendar')->delete();
            foreach (['calendar_event_revisions', 'calendar_event_users', 'calendar_event_departments', 'calendar_events'] as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->table('command_attempts')->where('command_type', 'like', 'calendar_event.%')->delete();
        }
        parent::tearDown();
    }

    private function prepare(string $role = 'employee'): void
    {
        $this->recorder($role);
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-11-01 10:00');
    }

    private function addPeriod(?int $userId = null): void
    {
        app(AttendanceCorrections::class)->addSession($this->actors['hr']['session'], $this->key(), [
            'user_id' => $userId ?? $this->staff['id'], 'department_id' => $this->staff['department'], 'type' => 'regular',
            'start_at_utc' => $this->utc('2026-10-31 08:00'), 'end_at_utc' => $this->utc('2026-10-31 16:00'),
            'eligible_attestation' => true, 'reason' => self::REASON,
        ]);
    }

    private function calendarFor(int $userId): void
    {
        // D-269 excludes the actor from their own notice; HR publishes so even an Owner recipient is distinct.
        app(CalendarEvents::class)->createForStaff($this->actors['hr']['session'], $this->key(), [
            'title' => 'Actual calendar event', 'label' => 'business', 'audience' => 'users', 'department_ids' => [],
            'user_ids' => [$userId], 'all_day' => '0', 'starts_at' => '2026-11-01T12:00', 'ends_at' => '2026-11-01T13:00',
        ]);
    }

    private function filters(array $changes = []): array
    {
        return $changes + ['type' => 'attendance', 'status' => null, 'page' => 1];
    }

    private function noticeFor(int $userId): object
    {
        return $this->database->table('user_notifications')->where('recipient_user_id', $userId)->sole();
    }

    private function staffHttp(): void
    {
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    public function test_listing_is_personal_and_read_marks_neither_follow_nor_resolve_any_shared_event(): void
    {
        $this->prepare();
        $this->member('other', 'employee', $this->staff['department']);
        $this->addPeriod();
        $this->addPeriod($this->actors['other']['id']);
        $own = $this->noticeFor($this->staff['id']);
        $foreign = $this->noticeFor($this->actors['other']['id']);
        $inbox = app(AttendanceInbox::class);
        $center = app(NotificationCenter::class);
        $page = $center->page($this->staffSession, $this->filters());
        $this->assertSame((int) $own->id, $page->sole()->id);
        $this->assertSame('attendance', $page->sole()->type);
        $this->assertSame('staff.attendance.day', $page->sole()->open[0]);
        $this->assertNull($page->sole()->details);
        $this->assertSame(1, $inbox->unread($this->staffSession));
        $this->assertSame(0, $inbox->unread($this->actors['hr']['session']), 'HR is not broadcast a subject notice.');
        $this->assertNull($this->noticeFor($this->staff['id'])->read_at, 'Listing is read-only.');
        $this->assertSame('not_found', $center->follow($this->staffSession, (int) $own->id));
        $this->assertNull($this->noticeFor($this->staff['id'])->read_at);
        $this->assertSame('not_found', $inbox->read($this->staffSession, (int) $foreign->id));
        $this->assertSame('attendance_read', $center->read($this->staffSession, (int) $own->id));
        $firstRead = $this->noticeFor($this->staff['id'])->read_at;
        $this->assertNotNull($firstRead);
        $this->assertSame('already', $inbox->read($this->staffSession, (int) $own->id));
        $this->assertSame('attendance_already', $center->read($this->staffSession, (int) $own->id));
        $this->assertSame($firstRead, $this->noticeFor($this->staff['id'])->read_at);
        $this->assertNull($this->noticeFor($this->actors['other']['id'])->read_at);
        $this->assertSame(0, $center->page($this->staffSession, $this->filters(['status' => 'open']))->total());
        $this->assertSame(1, $center->page($this->staffSession, $this->filters(['status' => 'done']))->total());
        $this->assertSame(['open'], $this->database->table('notification_events')->where('source_module', 'attendance')->distinct()->pluck('state')->all());
        $this->assertSame(0, $this->database->table('user_notifications')->whereNotNull('acknowledged_at')->count());
        $this->assertStringNotContainsString(self::REASON, $own->safe_summary);
    }

    public function test_current_permission_loss_hides_the_day_link_but_retains_the_generic_personal_notice_and_read_mark(): void
    {
        $this->prepare('department_head');
        $this->addPeriod();
        $center = app(NotificationCenter::class);
        $before = $center->page($this->staffSession, $this->filters())->sole();
        $this->assertNotNull($before->open);
        // A prepared head may still sign in to an inactive department, but cannot read attendance there.
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        $after = $center->page($this->staffSession, $this->filters())->sole();
        $this->assertSame($before->summary, $after->summary);
        $this->assertNull($after->open);
        $this->assertNull($after->details);
        $this->assertSame(1, app(AttendanceInbox::class)->unread($this->staffSession));
        $this->assertSame('read', app(AttendanceInbox::class)->read($this->staffSession, $after->id));
        $this->assertSame(0, app(AttendanceInbox::class)->unread($this->staffSession));
    }

    public function test_staff_summary_combines_real_calendar_and_attendance_without_cross_reading_their_marks(): void
    {
        $this->prepare();
        $this->addPeriod();
        $this->calendarFor($this->staff['id']);
        $center = app(NotificationCenter::class);
        $this->assertSame(['unread_calendar' => 1, 'unread_attendance' => 1, 'unread_total' => 2, 'unread_announcements' => 0, 'latest_announcement' => null], $center->summary($this->staffSession));
        $calendar = $center->page($this->staffSession, $this->filters(['type' => 'calendar']))->sole();
        $attendance = $center->page($this->staffSession, $this->filters())->sole();
        $this->assertSame('read', $center->read($this->staffSession, $calendar->id));
        $this->assertSame(['unread_calendar' => 0, 'unread_attendance' => 1, 'unread_total' => 1, 'unread_announcements' => 0, 'latest_announcement' => null], $center->summary($this->staffSession));
        $this->assertSame('not_found', app(CalendarInbox::class)->readForStaff($this->staffSession, $attendance->id));
        $this->assertSame('attendance_read', $center->read($this->staffSession, $attendance->id));
        $this->assertSame(['unread_calendar' => 0, 'unread_attendance' => 0, 'unread_total' => 0, 'unread_announcements' => 0, 'latest_announcement' => null], $center->summary($this->staffSession));
    }

    public function test_http_lists_both_attendance_kinds_and_requires_csrf_and_ownership_before_reducing_the_badge(): void
    {
        $this->prepare();
        $this->member('other', 'employee', $this->staff['department']);
        $this->addPeriod($this->actors['other']['id']);
        $foreign = $this->noticeFor($this->actors['other']['id']);
        $started = $this->clockIn();
        app(AttendanceCorrections::class)->correctTime($this->actors['hr']['session'], $this->key(), [
            'session_id' => $started['session']['id'], 'version' => 1, 'start_at_utc' => $this->utc('2026-10-31 09:00'), 'reason' => self::REASON,
        ]);
        $this->assertSame(2, $this->database->table('user_notifications')->where('recipient_user_id', $this->staff['id'])->count());
        $ownId = (int) $this->database->table('user_notifications')->where('recipient_user_id', $this->staff['id'])->min('id');
        $this->staffHttp();
        $page = $this->httpRequest('/staff/notifications?lang=en&type=attendance')->assertOk()
            ->assertSee(__('attendance_notices.adjusted', [], 'en'))->assertSee(__('attendance_notices.auto_closed', [], 'en'))
            ->assertSee(route('staff.attendance.day', ['user' => $this->staff['id'], 'work_date' => '2026-10-31', 'lang' => 'en']))
            ->assertDontSee(self::REASON)->assertDontSee('<script>never-display-this</script>', false);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $page->assertHeader('Referrer-Policy', 'no-referrer');
        $this->httpRequest('/staff/notifications/summary')->assertOk()->assertExactJson(['unread_calendar' => 0, 'unread_attendance' => 2, 'unread_total' => 2, 'unread_announcements' => 0, 'latest_announcement' => null, 'finance_attention' => null, 'visa_returned' => 0, 'complaints' => 0]);
        $this->httpRequest('/staff/notifications/'.$ownId.'/read', ['_token' => 'invalid'])->assertStatus(419);
        $this->httpRequest('/staff/notifications/'.$foreign->id.'/read', [])->assertNotFound();
        $this->httpRequest('/staff/notifications/'.$ownId.'/follow', [])->assertNotFound();
        $this->assertSame(0, $this->database->table('user_notifications')->whereNotNull('read_at')->count());
        $this->httpRequest('/staff/notifications/'.$ownId.'/read?lang=en', ['type' => 'attendance'])->assertStatus(303);
        $firstRead = $this->database->table('user_notifications')->where('id', $ownId)->value('read_at');
        $this->httpRequest('/staff/notifications/'.$ownId.'/read?lang=en', ['type' => 'attendance'])->assertStatus(303);
        $this->assertSame($firstRead, $this->database->table('user_notifications')->where('id', $ownId)->value('read_at'));
        $this->httpRequest('/staff/notifications/summary')->assertOk()->assertExactJson(['unread_calendar' => 0, 'unread_attendance' => 1, 'unread_total' => 1, 'unread_announcements' => 0, 'latest_announcement' => null, 'finance_attention' => null, 'visa_returned' => 0, 'complaints' => 0]);
        $this->assertNull($this->noticeFor($this->actors['other']['id'])->read_at);

        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && str_contains($query, 'from `attendance_adjustments`')) {
                $armed = false;
                throw new RuntimeException('Injected SQL SELECT confidential_column');
            }
        });
        $this->httpRequest('/staff/notifications?lang=en&type=attendance')->assertStatus(503)
            ->assertSee(__('notifications.unavailable', [], 'en'))->assertDontSee('Injected SQL', false)->assertDontSee('confidential_column', false)
            ->assertDontSee('data-notification-empty', false);
        $this->assertFalse($armed, 'The read failure must reach the actual attendance lookup.');
    }

    public function test_read_all_marks_own_calendar_and_attendance_once_and_preserves_other_recipients(): void
    {
        $this->prepare();
        $this->addPeriod();
        $this->calendarFor($this->staff['id']);
        $this->member('other', 'employee', $this->staff['department']);
        $this->addPeriod($this->actors['other']['id']);
        $center = app(NotificationCenter::class);
        $foreign = $this->database->table('user_notifications')->where('recipient_user_id', $this->actors['other']['id'])->get()->toJson();

        $this->assertSame(2, $center->readAll($this->staffSession));
        $firstReads = $this->database->table('user_notifications')->where('recipient_user_id', $this->staff['id'])->orderBy('id')->pluck('read_at')->all();
        $this->assertCount(2, array_filter($firstReads));
        $this->assertSame(0, $center->readAll($this->staffSession));
        $this->assertSame($firstReads, $this->database->table('user_notifications')->where('recipient_user_id', $this->staff['id'])->orderBy('id')->pluck('read_at')->all());
        $this->assertSame($foreign, $this->database->table('user_notifications')->where('recipient_user_id', $this->actors['other']['id'])->get()->toJson());
        $this->assertSame(0, $this->database->table('notification_events')->where('state', '<>', 'open')->count());
    }

    public function test_owner_keeps_a_calendar_only_inbox_and_cannot_mark_staff_attendance_read(): void
    {
        $this->prepare();
        $ownerId = (int) $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id');
        $this->addPeriod();
        $staffNotice = $this->noticeFor($this->staff['id']);
        $this->addPeriod($ownerId);
        $this->assertSame(1, $this->database->table('notification_events')->where('attendance_user_id', $ownerId)->count());
        $this->assertSame(0, $this->database->table('user_notifications')->where('recipient_user_id', $ownerId)->count());
        $this->calendarFor($ownerId);
        $this->assertSame(1, app(CalendarInbox::class)->pageForOwner($this->session, $this->filters(['type' => null]))->total());
        $this->signInHttp();
        $this->httpRequest('/owner/notifications?lang=en')->assertOk()->assertDontSee('data-notification-type="attendance"', false);
        $this->httpRequest('/owner/notifications/summary')->assertOk()->assertExactJson(['unread_calendar' => 1, 'argo_followups' => 0]);
        $this->httpRequest('/owner/notifications/'.$staffNotice->id.'/read', [])->assertNotFound();
        $this->httpRequest('/staff/notifications/'.$staffNotice->id.'/read', [])->assertRedirect();
        $this->assertNull($this->noticeFor($this->staff['id'])->read_at);
        try {
            app(AttendanceInbox::class)->read($this->session, (int) $staffNotice->id);
            $this->fail('The Owner login is not a staff attendance inbox session.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('login', $error->errors());
        }
    }
}
