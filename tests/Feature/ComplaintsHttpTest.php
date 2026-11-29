<?php

namespace Tests\Feature;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Reservations\GroundReminders;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffSetupTestCase;

/**
 * EMP-COMPLAINTS over real HTTP and MariaDB with synthetic accounts: an anonymous complaint reaches HR with no sender data in
 * any HR page or shared notification, audit or command row; an identified one shows only the signed-in account's own name;
 * the employee follows only their own; another employee, a department head and the Owner are refused; HR alone steps
 * through acknowledge, reply and close, and the employee sees the reply.
 */
class ComplaintsHttpTest extends StaffSetupTestCase
{
    private const SUBJECT = 'شكوى اصطناعية عن جدول المناوبات';

    private const BODY = "نص اصطناعي للاختبار\nسطر ثان";

    private array $accounts = [];

    private array $ids = [];

    private ?string $signedIn = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['employee_complaints', 'employee_complaint_submitters'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->ids['visa'] = $this->staff['department'];
        // A department name that appears nowhere else, so its absence from HR pages is meaningful.
        $this->database->table('departments')->where('id', $this->ids['visa'])->update(['name_ar' => 'وحدة-اصطناعية-سرية', 'name_en' => 'Synthetic Secret Unit']);
        $this->accounts['visa_head'] = ['id' => $this->staff['id'], 'account_code' => $this->staff['account_code']];
        $this->accounts['employee'] = $this->member('employee', 'complainant@example.test', $this->ids['visa']);
        $this->accounts['other_employee'] = $this->member('employee', 'colleague@example.test', $this->ids['visa']);
        $this->ids['hr'] = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد', 'name_en' => 'HR', 'display_order' => 6]);
        $this->accounts['hr'] = $this->member('hr', 'hr@example.test', $this->ids['hr']);
        app(Departments::class)->activateForOwner($this->session, $this->ids['hr'], ['reason' => 'تفعيل قسم الموارد']);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('employee_complaint_submitters')->delete();
            $this->database->table('employee_complaints')->delete();
        }
        parent::tearDown();
    }

    public function test_anonymous_complaint_reaches_hr_with_no_sender_data_anywhere(): void
    {
        $this->signIn('employee');
        $this->httpRequest('/staff/complaints?lang=ar')->assertOk()->assertSee(__('complaints.menu', [], 'ar'))
            ->assertSee('data-complaint-privacy-note', false)->assertSee('value="anonymous"', false);
        $shared = $this->sharedCounts();
        // No identity choice sent: the default is the hidden name.
        $reference = $this->submit([]);
        $row = $this->database->table('employee_complaints')->where('reference', $reference)->first();
        $this->assertSame(['anonymous', null, 'submitted'], [$row->identity_mode, $row->identified_user_id, $row->status]);
        $this->assertSame($this->accounts['employee']['id'], (int) $this->database->table('employee_complaint_submitters')->where('complaint_id', $row->id)->value('submitter_user_id'));
        // Nothing outside the two complaint tables ties the account to the complaint.
        $this->assertSame($shared, $this->sharedCounts());
        $this->assertSame(0, $this->database->table('audit_events')->where('subject_type', 'like', '%complaint%')->count());
        $this->assertSame(0, $this->database->table('command_attempts')->where('command_type', 'like', '%complaint%')->count());

        $this->signIn('hr');
        $sender = $this->senderTraces('employee');
        $list = $this->httpRequest('/staff/complaints/hr?lang=ar')->assertOk()->assertSee($reference)->assertSee(self::SUBJECT)
            ->assertSee(__('complaints.identities.anonymous', [], 'ar'));
        $detail = $this->httpRequest('/staff/complaints/hr/'.$reference.'?lang=ar')->assertOk()->assertSee(self::SUBJECT)->assertSee('سطر ثان')
            ->assertSee('data-complaint-sender="anonymous"', false)->assertSee(__('complaints.anonymous_submitter', [], 'ar'));
        foreach ([$list, $detail] as $page) {
            foreach ($sender as $trace) {
                $page->assertDontSee($trace, false);
            }
            // The submission date only, never its time.
            $page->assertSee(substr(GroundReminders::local($row->submitted_at), 0, 10))
                ->assertDontSee(GroundReminders::local($row->submitted_at));
        }
        // HR's inbox and the shared notification surfaces carry no complaint text.
        $this->httpRequest('/staff/notifications?lang=ar')->assertOk()->assertDontSee(self::SUBJECT);
        $this->assertStringNotContainsString(self::SUBJECT, $this->httpRequest('/staff/notifications/menu?lang=ar')->assertOk()->getContent());
        // The generic in-app notice for HR is a count on their home page.
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee('data-complaints-summary', false)
            ->assertSee(trans_choice('complaints.home_waiting', 1, ['count' => 1], 'ar'))->assertDontSee(self::SUBJECT);
    }

    public function test_identified_complaint_shows_only_the_signed_in_account_name(): void
    {
        $this->signIn('employee');
        $reference = $this->submit(['identity' => 'identified', 'name' => 'اسم منتحل', 'identified_user_id' => (string) $this->accounts['other_employee']['id']]);
        $this->assertSame(['identified', $this->accounts['employee']['id']],
            array_values(array_map(fn ($value) => is_numeric($value) ? (int) $value : $value, (array) $this->database->table('employee_complaints')
                ->where('reference', $reference)->first(['identity_mode', 'identified_user_id']))));

        $this->signIn('hr');
        $this->httpRequest('/staff/complaints/hr/'.$reference.'?lang=ar')->assertOk()->assertSee('data-complaint-sender="identified"', false)
            ->assertSee('عضو complainant@example.test')->assertDontSee('اسم منتحل')->assertDontSee('colleague@example.test');
    }

    public function test_employee_follows_only_their_own_and_everyone_else_is_refused(): void
    {
        $this->signIn('employee');
        $key = bin2hex(random_bytes(16));
        $reference = $this->submit([], $key);
        // A repeated submission of the same form is one complaint.
        $this->assertSame($reference, $this->submit([], $key));
        $this->assertSame(1, $this->database->table('employee_complaints')->count());
        $this->httpRequest('/staff/complaints?lang=ar')->assertOk()->assertSee($reference);
        $this->httpRequest('/staff/complaints/'.$reference.'?lang=ar')->assertOk()->assertSee(self::SUBJECT)->assertSee('data-complaint-no-reply', false);
        // The employee is not HR.
        $this->httpRequest('/staff/complaints/hr?lang=ar')->assertForbidden()->assertDontSee(self::SUBJECT);
        $this->httpRequest('/staff/complaints/hr/'.$reference.'?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/complaints/hr/'.$reference.'/close', ['lang' => 'ar'])->assertForbidden();

        // Another employee: not in the list, and the reference is unknown to them.
        $this->signIn('other_employee');
        $this->httpRequest('/staff/complaints?lang=ar')->assertOk()->assertDontSee($reference)->assertSee('data-complaints-empty', false);
        $this->httpRequest('/staff/complaints/'.$reference.'?lang=ar')->assertNotFound();

        // The department head has no view beyond their own submissions, and no HR menu.
        $this->signIn('visa_head');
        $this->httpRequest('/staff/complaints?lang=ar')->assertOk()->assertDontSee($reference)->assertDontSee(route('staff.complaints.hr.index', ['lang' => 'ar']), false);
        $this->httpRequest('/staff/complaints/'.$reference.'?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/complaints/hr?lang=ar')->assertForbidden()->assertDontSee(self::SUBJECT);
        $this->httpRequest('/staff/complaints/hr/'.$reference.'?lang=ar')->assertForbidden()->assertDontSee(self::SUBJECT);
        $this->httpRequest('/staff/complaints/hr/'.$reference.'/acknowledge', ['lang' => 'ar'])->assertForbidden();
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee('data-complaints-summary', false);

        // The Owner has no complaint area: staff routes need a staff session, and there is no Owner route.
        $this->signIn('owner');
        $this->httpRequest('/staff/complaints/hr?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/staff/complaints/'.$reference.'?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/owner/complaints?lang=ar')->assertNotFound();
        foreach (['/owner?lang=ar', '/owner/notifications?lang=ar', '/owner/workspace/audit?lang=ar', '/owner/workspace/hr?lang=ar'] as $path) {
            $response = $this->httpRequest($path);
            $this->assertLessThan(500, $response->getStatusCode(), $path);
            $this->assertStringNotContainsString(self::SUBJECT, (string) $response->getContent(), $path);
            $this->assertStringNotContainsString($reference, (string) $response->getContent(), $path);
        }
        $this->assertSame('submitted', $this->database->table('employee_complaints')->where('reference', $reference)->value('status'));
    }

    public function test_hr_steps_through_the_lifecycle_and_the_employee_sees_the_reply(): void
    {
        $this->signIn('employee');
        $reference = $this->submit([]);

        $this->signIn('hr');
        $step = fn (string $command, array $data = []) => $this->httpRequest('/staff/complaints/hr/'.$reference.'/'.$command, $data + ['lang' => 'ar']);
        $step('acknowledge')->assertRedirect(route('staff.complaints.hr.show', ['reference' => $reference, 'lang' => 'ar']))
            ->assertSessionHas('status', __('complaints.step_saved.acknowledge', [], 'ar'));
        $this->assertSame(['acknowledged', $this->accounts['hr']['id']], $this->state($reference, ['status', 'acknowledged_by_user_id']));
        $step('acknowledge')->assertSessionHas('status', __('complaints.step_already', [], 'ar'));
        $step('respond', ['reply' => '   '])->assertRedirect()->assertSessionHasErrors('reply');
        $this->assertSame('acknowledged', $this->state($reference, ['status'])[0]);
        $step('respond', ['reply' => "رد اصطناعي من الموارد\nسطر ثان"])->assertSessionHas('status', __('complaints.step_saved.respond', [], 'ar'));
        $this->assertSame(['responded', $this->accounts['hr']['id']], $this->state($reference, ['status', 'responded_by_user_id']));
        $this->httpRequest('/staff/complaints/hr/unknown/close', ['lang' => 'ar'])->assertNotFound();
        $this->httpRequest('/staff/complaints/hr/'.$reference.'/forward', ['lang' => 'ar'])->assertNotFound();

        $this->signIn('employee');
        $this->httpRequest('/staff/complaints/'.$reference.'?lang=ar')->assertOk()->assertSee('data-complaint-reply', false)
            ->assertSee('رد اصطناعي من الموارد')->assertSee('data-complaint-status="responded"', false)->assertDontSee('عضو hr@example.test');

        $this->signIn('hr');
        $step('close')->assertSessionHas('status', __('complaints.step_saved.close', [], 'ar'));
        $step('respond', ['reply' => 'رد آخر'])->assertSessionHas('status', __('complaints.step_already', [], 'ar'));
        $this->assertSame(['closed', 'رد اصطناعي من الموارد'."\n".'سطر ثان'], $this->state($reference, ['status', 'hr_reply']));
        $this->httpRequest('/staff/complaints/hr/'.$reference.'?lang=ar')->assertOk()->assertDontSee('name="reply"', false);
        $this->httpRequest('/staff/complaints/hr?lang=ar&status=closed')->assertOk()->assertSee($reference);
        $this->httpRequest('/staff/complaints/hr?lang=ar&status=submitted')->assertOk()->assertDontSee($reference);
    }

    private function submit(array $input, ?string $key = null): string
    {
        $response = $this->httpRequest('/staff/complaints', $input + ['lang' => 'ar', 'subject' => self::SUBJECT, 'body' => self::BODY,
            'idempotency_key' => $key ?? bin2hex(random_bytes(16))]);
        $response->assertStatus(303)->assertSessionHasNoErrors();
        $this->assertSame(1, preg_match('#/complaints/(CMP-[A-Z0-9]{10})#', $response->headers->get('Location'), $match));

        return $match[1];
    }

    /** Everything an HR page must not carry about the account: names, code, email, department and ids. */
    private function senderTraces(string $account): array
    {
        $user = $this->database->table('users')->where('id', $this->accounts[$account]['id'])->first(['display_name_ar', 'display_name_en', 'account_code', 'recovery_email']);

        return [$user->display_name_ar, $user->display_name_en, $user->account_code, $user->recovery_email, 'وحدة-اصطناعية-سرية', 'Synthetic Secret Unit',
            'data-user="'.$this->accounts[$account]['id'].'"', '127.0.0.1'];
    }

    /** Rows of the shared tables that would tie an account to a complaint if a submission wrote them. */
    private function sharedCounts(): array
    {
        return array_map(fn (string $table): int => $this->database->table($table)->count(),
            ['audit_events' => 'audit_events', 'command_attempts' => 'command_attempts', 'notification_events' => 'notification_events', 'user_notifications' => 'user_notifications']);
    }

    private function state(string $reference, array $columns): array
    {
        return array_map(fn ($value) => is_string($value) && ctype_digit($value) ? (int) $value : $value,
            array_values((array) $this->database->table('employee_complaints')->where('reference', $reference)->first($columns)));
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
            $area = $this->signedIn === 'owner' ? 'owner' : 'staff';
            // Unmatched routes do not load the session. Refresh the browser token before posting logout.
            $this->httpRequest('/login?lang=ar')->assertRedirect(route($area.'.home', ['lang' => 'ar']));
            $this->httpRequest('/'.$area.'/logout', ['lang' => 'ar'])->assertRedirect(route('login', ['lang' => 'ar']));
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
