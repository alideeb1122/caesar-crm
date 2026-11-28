<?php

namespace Tests\Feature;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffSetupTestCase;

/**
 * ADMIN-ANNOUNCEMENTS over real HTTP and MariaDB with synthetic accounts: each publisher's approved scope (Owner company or one
 * department, HR company only, a head their own department only, an employee nothing), one notice per recipient, the
 * difference between reading the notice (alone or with read-all) and actually opening the announcement, and a withdrawal
 * that hides the announcement from its recipients (list, detail, old notice link) while its administrative record keeps the
 * actor, time and reason.
 */
class AnnouncementsHttpTest extends StaffSetupTestCase
{
    private array $accounts = [];

    private array $ids = [];

    private ?string $signedIn = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['announcements', 'announcement_recipients'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->ids['visa'] = $this->staff['department'];
        $this->accounts['visa_head'] = ['id' => $this->staff['id'], 'account_code' => $this->staff['account_code']];
        $this->accounts['visa_employee'] = $this->member('employee', 'visa-employee@example.test', $this->ids['visa']);
        $this->ids['finance'] = app(Departments::class)->createForOwner($this->session, ['code' => 'FINANCE', 'name_ar' => 'المالية', 'name_en' => 'Finance', 'display_order' => 5]);
        $this->accounts['finance_head'] = $this->member('department_head', 'finance-head@example.test', $this->ids['finance']);
        app(Departments::class)->activateForOwner($this->session, $this->ids['finance'], ['reason' => 'تفعيل قسم المالية']);
        $this->accounts['finance_employee'] = $this->member('employee', 'finance-employee@example.test', $this->ids['finance']);
        $this->ids['hr'] = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد', 'name_en' => 'HR', 'display_order' => 6]);
        $this->accounts['hr'] = $this->member('hr', 'hr@example.test', $this->ids['hr']);
        app(Departments::class)->activateForOwner($this->session, $this->ids['hr'], ['reason' => 'تفعيل قسم الموارد']);
        $this->accounts['hr_employee'] = $this->member('employee', 'hr-employee@example.test', $this->ids['hr']);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $events = $this->database->table('notification_events')->where('source_module', 'announcements')->pluck('id');
            $this->database->table('user_notifications')->whereIn('notification_event_id', $events)->delete();
            $this->database->table('notification_events')->whereIn('id', $events)->delete();
            $this->database->table('announcement_recipients')->delete();
            $this->database->table('announcements')->delete();
            $this->database->table('command_attempts')->where('command_type', 'announcement.publish')->delete();
        }
        parent::tearDown();
    }

    public function test_each_publisher_reaches_only_its_approved_audience_once(): void
    {
        // A head's submitted company audience and foreign department are ignored: their own department only, themselves excluded.
        $this->signIn('visa_head');
        $this->httpRequest('/staff/announcements?lang=ar&view=published')->assertOk()
            ->assertSee(__('announcements.audience_own_department', [], 'ar'))->assertDontSee('name="department_id"', false);
        $key = bin2hex(random_bytes(16));
        $head = $this->publish(['audience' => 'company', 'department_id' => (string) $this->ids['finance']], $key);
        $this->assertSame(['department', $this->ids['visa'], 'department_head'], $this->row($head, ['audience', 'audience_department_id', 'creator_role']));
        $this->assertSame([$this->accounts['visa_employee']['id']], $this->recipients($head));
        // A repeated submission of the same form is one announcement and one notice per recipient.
        $this->assertSame($head, $this->publish(['audience' => 'company', 'department_id' => (string) $this->ids['finance']], $key));
        $this->assertSame(1, $this->database->table('announcements')->count());
        $this->assertSame(1, $this->notices($head, 'announcement_published'));

        // HR: always the whole company, never itself, never the Owner.
        $this->signIn('hr');
        $hr = $this->publish(['audience' => 'department', 'department_id' => (string) $this->ids['finance']]);
        $this->assertSame(['company', null, 'hr'], $this->row($hr, ['audience', 'audience_department_id', 'creator_role']));
        $expected = [$this->accounts['visa_head']['id'], $this->accounts['visa_employee']['id'], $this->accounts['finance_head']['id'],
            $this->accounts['finance_employee']['id'], $this->accounts['hr_employee']['id']];
        sort($expected);
        $this->assertSame($expected, $this->recipients($hr));
        $this->assertSame(5, $this->notices($hr, 'announcement_published'));

        // The Owner: one chosen active department, or the company; an unknown department saves nothing.
        $this->signIn('owner');
        $this->httpRequest('/owner/announcements?lang=ar')->assertOk()->assertSee('name="department_id"', false);
        $owner = $this->publish(['audience' => 'department', 'department_id' => (string) $this->ids['finance']], null, 'owner');
        $this->assertSame(['department', $this->ids['finance'], 'owner', null], $this->row($owner, ['audience', 'audience_department_id', 'creator_role', 'creator_department_id']));
        $this->assertSame([$this->accounts['finance_head']['id'], $this->accounts['finance_employee']['id']], $this->recipients($owner));
        $this->httpRequest('/owner/announcements', ['lang' => 'ar', 'title' => 'x', 'body' => 'y', 'audience' => 'department', 'department_id' => '999999',
            'idempotency_key' => bin2hex(random_bytes(16))])->assertRedirect()->assertSessionHasErrors('department_id');
        $this->assertSame(3, $this->database->table('announcements')->count());
        $this->assertSame(0, $this->database->table('announcement_recipients')->whereIn('recipient_user_id', $this->ownerIds())->count());
    }

    public function test_employee_reads_only_and_cannot_publish_or_manage(): void
    {
        $this->signIn('visa_head');
        $id = $this->publish([]);
        $this->signIn('visa_employee');
        $this->httpRequest('/staff/announcements?lang=ar&view=published')->assertOk()
            ->assertDontSee('name="idempotency_key"', false)->assertSee(route('staff.announcements.show', ['id' => $id, 'lang' => 'ar']), false);
        $this->httpRequest('/staff/announcements', ['lang' => 'ar', 'title' => 'x', 'body' => 'y', 'idempotency_key' => bin2hex(random_bytes(16))])->assertForbidden();
        $this->httpRequest('/staff/announcements/'.$id.'/manage?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/announcements/'.$id.'/withdraw', ['lang' => 'ar', 'reason' => 'محاولة'])->assertNotFound();
        $this->assertSame(1, $this->database->table('announcements')->count());
        $this->assertSame('active', $this->row($id, ['status'])[0]);

        // A head of another department neither reads nor manages it.
        $this->signIn('finance_head');
        $this->httpRequest('/staff/announcements/'.$id.'?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/announcements/'.$id.'/manage?lang=ar')->assertNotFound();
    }

    public function test_reading_the_notice_or_read_all_is_not_opening_and_opening_is_recorded_once(): void
    {
        $this->signIn('visa_head');
        $id = $this->publish(['title' => 'تعميم الدوام الجديد']);
        $employee = $this->accounts['visa_employee']['id'];

        $this->signIn('visa_employee');
        $notice = (int) $this->database->table('user_notifications')->where('recipient_user_id', $employee)->value('id');
        $this->httpRequest('/staff/notifications/summary')->assertOk()
            ->assertJson(['unread_total' => 1, 'unread_announcements' => 1, 'latest_announcement' => $notice]);
        $this->httpRequest('/staff/announcements?lang=ar')->assertOk()->assertSee('data-nav-attention="announcements"', false);
        $this->assertSame(1, $this->httpRequest('/staff/notifications/summary')->assertOk()->json('unread_announcements'), 'Listing reads nothing.');
        $this->httpRequest('/staff/notifications?lang=ar')->assertOk()->assertSee('تعميم الدوام الجديد')
            ->assertSee(route('staff.announcements.show', ['id' => $id, 'lang' => 'ar']), false);
        $this->httpRequest('/staff/notifications/read-all', ['lang' => 'ar'])->assertOk()->assertJson(['marked' => 1]);
        $this->httpRequest('/staff/notifications/summary')->assertOk()
            ->assertJson(['unread_total' => 0, 'unread_announcements' => 0, 'latest_announcement' => null]);
        $this->assertNull($this->opened($id, $employee), 'Reading every notice never opens the announcement.');
        $this->httpRequest('/staff/announcements?lang=ar')->assertOk()->assertSee('data-announcement-new', false);

        $this->signIn('visa_head');
        $this->httpRequest('/staff/announcements/'.$id.'/manage?lang=ar')->assertOk()->assertSee('0 / 1');

        $this->signIn('visa_employee');
        $this->httpRequest('/staff/announcements/'.$id.'?lang=ar')->assertOk()->assertSee('تعميم الدوام الجديد');
        $first = $this->opened($id, $employee);
        $this->assertNotNull($first);
        $this->clock(1790800300);
        $this->httpRequest('/staff/announcements/'.$id.'?lang=ar')->assertOk();
        $this->assertSame($first, $this->opened($id, $employee), 'Opening again keeps the first opening.');
        $this->httpRequest('/staff/announcements?lang=ar')->assertOk()->assertDontSee('data-announcement-new', false);

        $this->signIn('visa_head');
        $this->httpRequest('/staff/announcements/'.$id.'/manage?lang=ar')->assertOk()->assertSee('1 / 1');
    }

    public function test_opening_also_reads_the_notice_without_another_notice(): void
    {
        $this->signIn('visa_head');
        $id = $this->publish([]);
        $this->signIn('visa_employee');
        $this->httpRequest('/staff/announcements/'.$id.'?lang=ar')->assertOk();
        $this->assertSame(0, $this->httpRequest('/staff/notifications/summary')->assertOk()->json('unread_total'));
        $this->assertSame(1, $this->database->table('user_notifications')->where('recipient_user_id', $this->accounts['visa_employee']['id'])->count());
    }

    public function test_withdrawal_hides_it_from_recipients_and_keeps_the_administrative_record(): void
    {
        $this->signIn('visa_head');
        $id = $this->publish(['title' => 'تعميم سيُسحب']);
        $employee = $this->accounts['visa_employee']['id'];

        // Only its manager may withdraw: not HR, not another head; a reason is required.
        foreach (['hr', 'finance_head'] as $account) {
            $this->signIn($account);
            $this->httpRequest('/staff/announcements/'.$id.'/withdraw', ['lang' => 'ar', 'reason' => 'ليس لي'])->assertNotFound();
        }
        $this->signIn('visa_head');
        $this->httpRequest('/staff/announcements/'.$id.'/withdraw', ['lang' => 'ar', 'reason' => '   '])->assertRedirect()->assertSessionHasErrors('reason');
        $this->assertSame('active', $this->row($id, ['status'])[0]);
        $this->httpRequest('/staff/announcements/'.$id.'/withdraw', ['lang' => 'ar', 'reason' => 'صدر بالخطأ'])
            ->assertRedirect(route('staff.announcements.manage', ['id' => $id, 'lang' => 'ar']));
        $this->assertSame(['withdrawn', $this->accounts['visa_head']['id'], 'department_head', 'صدر بالخطأ'],
            $this->row($id, ['status', 'withdrawn_by_user_id', 'withdrawn_by_role', 'withdrawal_reason']));
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'announcement.withdrawn')->where('subject_id', $id)->where('reason', 'صدر بالخطأ')->count());
        $this->assertSame(1, $this->notices($id, 'announcement_withdrawn'));
        // Repeating it changes nothing and sends no second notice.
        $this->httpRequest('/staff/announcements/'.$id.'/withdraw', ['lang' => 'ar', 'reason' => 'مرة أخرى'])->assertRedirect()
            ->assertSessionHas('status', __('announcements.already_withdrawn', [], 'ar'));
        $this->assertSame(1, $this->notices($id, 'announcement_withdrawn'));
        $this->assertSame('صدر بالخطأ', $this->row($id, ['withdrawal_reason'])[0]);
        $this->httpRequest('/staff/announcements/'.$id.'/manage?lang=ar')->assertOk()->assertSee('صدر بالخطأ')
            ->assertSee('data-announcement-withdrawal', false)->assertDontSee('name="reason"', false);

        // Gone for the recipient: list, detail by old link and the old notice's link; the withdrawal notice is there.
        $this->signIn('visa_employee');
        $this->httpRequest('/staff/announcements?lang=ar')->assertOk()->assertDontSee('تعميم سيُسحب')->assertSee('data-announcements-empty', false);
        $this->httpRequest('/staff/announcements/'.$id.'?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/notifications?lang=ar')->assertOk()->assertDontSee('تعميم سيُسحب')
            ->assertDontSee(route('staff.announcements.show', ['id' => $id, 'lang' => 'ar']), false)
            ->assertSee(__('announcements.notice_withdrawn_summary', [], 'ar'));
        $this->assertNull($this->opened($id, $employee));
        // The bell counts both unread notices; the Announcements badge and its sound cue skip a withdrawn announcement.
        $this->httpRequest('/staff/notifications/summary')->assertOk()
            ->assertJson(['unread_total' => 2, 'unread_announcements' => 0, 'latest_announcement' => null]);

        // The row and its recipients stay; the Owner sees the same record.
        $this->assertSame(1, $this->database->table('announcements')->where('id', $id)->count());
        $this->assertSame(1, $this->database->table('announcement_recipients')->where('announcement_id', $id)->count());
        $this->signIn('owner');
        $this->httpRequest('/owner/announcements?lang=ar')->assertOk()->assertSee('تعميم سيُسحب')->assertSee('data-announcement-status="withdrawn"', false);
        $this->httpRequest('/owner/announcements/'.$id.'?lang=ar')->assertOk()->assertSee('صدر بالخطأ');
    }

    public function test_owner_manages_every_announcement_and_hr_only_its_own(): void
    {
        $this->signIn('visa_head');
        $head = $this->publish(['title' => 'تعميم رئيس الفيزا']);
        $this->signIn('hr');
        $this->httpRequest('/staff/announcements?lang=ar&view=published')->assertOk()->assertDontSee('تعميم رئيس الفيزا');
        $this->httpRequest('/staff/announcements/'.$head.'/manage?lang=ar')->assertNotFound();
        $hr = $this->publish(['title' => 'تعميم الموارد']);
        $this->httpRequest('/staff/announcements/'.$hr.'/manage?lang=ar')->assertOk();

        $this->signIn('owner');
        $this->httpRequest('/owner/workspace/announcements?lang=ar')->assertRedirect(route('owner.announcements.index', ['lang' => 'ar']));
        $this->httpRequest('/owner/announcements?lang=ar')->assertOk()->assertSee('تعميم رئيس الفيزا')->assertSee('تعميم الموارد');
        $this->httpRequest('/owner/announcements/'.$head.'/withdraw', ['lang' => 'ar', 'reason' => 'سحب إداري'])
            ->assertRedirect(route('owner.announcements.manage', ['id' => $head, 'lang' => 'ar']));
        $this->assertSame(['withdrawn', 'owner'], $this->row($head, ['status', 'withdrawn_by_role']));
        $this->assertSame('active', $this->row($hr, ['status'])[0]);
    }

    private function publish(array $input, ?string $key = null, string $area = 'staff'): int
    {
        $response = $this->httpRequest('/'.$area.'/announcements', $input + ['lang' => 'ar', 'title' => 'تعميم تجريبي', 'body' => "سطر أول\nسطر ثان",
            'idempotency_key' => $key ?? bin2hex(random_bytes(16))]);
        $response->assertStatus(303)->assertSessionHasNoErrors();
        $this->assertSame(1, preg_match('#/announcements/([0-9]+)#', $response->headers->get('Location'), $match));

        return (int) $match[1];
    }

    private function row(int $id, array $columns): array
    {
        return array_map(fn ($value) => is_string($value) && ctype_digit($value) ? (int) $value : $value,
            array_values((array) $this->database->table('announcements')->where('id', $id)->first($columns)));
    }

    private function recipients(int $id): array
    {
        return $this->database->table('announcement_recipients')->where('announcement_id', $id)->orderBy('recipient_user_id')
            ->pluck('recipient_user_id')->map(fn ($value): int => (int) $value)->all();
    }

    private function notices(int $id, string $kind): int
    {
        return $this->database->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
            ->where('e.announcement_id', $id)->where('e.kind', $kind)->count();
    }

    private function opened(int $id, int $userId): ?string
    {
        return $this->database->table('announcement_recipients')->where('announcement_id', $id)->where('recipient_user_id', $userId)->value('opened_at');
    }

    private function ownerIds(): array
    {
        return $this->database->table('users')->join('roles', 'roles.id', '=', 'users.current_role_id')->where('roles.key', 'owner')->pluck('users.id')->all();
    }

    private function member(string $role, string $email, int $department): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'عضو '.$email, 'display_name_en' => 'Member '.$email, 'recovery_email' => $email,
            'department_id' => $department, 'role' => $role, 'preferred_locale' => 'ar',
        ]);
        $id = (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id');
        $session = $this->store();
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], $handoff['temporary_password']);
        app(StaffFirstLogin::class)->changePassword($session, $handoff['temporary_password'], self::PASSWORD);
        $this->database->table('users')->where('id', $id)->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($session);

        return ['id' => $id, 'account_code' => $handoff['account_code']];
    }

    private function signIn(string $account): void
    {
        $this->enableHttp();
        if ($this->signedIn !== null) {
            $this->httpRequest($this->signedIn === 'owner' ? '/owner/logout' : '/staff/logout', []);
        }
        $this->signedIn = $account;
        if ($account === 'owner') {
            $this->httpRequest('/login')->assertOk();
            $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password, 'remember' => '0'])
                ->assertRedirect(route('owner.home', ['lang' => 'ar']));

            return;
        }
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->accounts[$account]['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }
}
