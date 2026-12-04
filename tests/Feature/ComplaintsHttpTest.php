<?php

namespace Tests\Feature;

use App\Complaints\EmployeeComplaints;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Reservations\GroundReminders;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\StaffSetupTestCase;

/**
 * Employee complaints over real HTTP and MariaDB with synthetic accounts and files. An anonymous complaint reaches HR and
 * the Owner with no sender data in any page, download, header or shared notification, audit or command row; an identified
 * one shows only the signed-in account's own name; the employee follows only their own through their authenticated page;
 * HR takes ownership, asks for clarification, keeps internal notes the employee never sees and closes with an outcome the
 * employee sees; the Owner reads everything at once and every mutation path refuses them (D-283); a complaint from before
 * the rework keeps its history and can still be handled.
 */
class ComplaintsHttpTest extends StaffSetupTestCase
{
    private const SUBJECT = 'شكوى اصطناعية عن جدول المناوبات';

    private const BODY = "نص اصطناعي للاختبار\nسطر ثان";

    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    private array $accounts = [];

    private array $ids = [];

    private ?string $signedIn = null;

    private string $files;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['employee_complaints', 'employee_complaint_submitters', 'employee_complaint_messages', 'employee_complaint_attachments'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-complaints-'.bin2hex(random_bytes(8));
        mkdir($this->files, 0700, true);
        config()->set('filesystems.disks.complaint_attachments.root', $this->files);
        Storage::forgetDisk(EmployeeComplaints::DISK);
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->ids['visa'] = $this->staff['department'];
        // A department name that appears nowhere else, so its absence from HR and Owner pages is meaningful.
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
            $this->database->table('employee_complaint_messages')->delete();
            $this->database->table('employee_complaint_attachments')->delete();
            $this->database->table('employee_complaint_submitters')->delete();
            $this->database->table('employee_complaints')->delete();
        }
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    public function test_anonymous_complaint_reaches_hr_and_the_owner_with_no_sender_data_anywhere(): void
    {
        $this->signIn('employee');
        $this->httpRequest('/staff/complaints?lang=ar')->assertOk()->assertSee(__('complaints.menu', [], 'ar'))
            ->assertSee('data-complaint-privacy-note', false)->assertSee('value="anonymous"', false)->assertSee('name="category"', false);
        $shared = $this->sharedCounts();
        // No identity choice sent: the default is the hidden name. The file's own name carries the sender's name on purpose.
        $reference = $this->submit(['category' => 'schedule', 'attachment' => UploadedFile::fake()->createWithContent('عضو complainant@example.test.pdf', self::PDF)]);
        $row = $this->database->table('employee_complaints')->where('reference', $reference)->first();
        $this->assertSame(['anonymous', null, 'submitted', 'schedule'], [$row->identity_mode, $row->identified_user_id, $row->status, $row->category]);
        $this->assertSame($this->accounts['employee']['id'], (int) $this->database->table('employee_complaint_submitters')->where('complaint_id', $row->id)->value('submitter_user_id'));
        $file = $this->database->table('employee_complaint_attachments')->where('complaint_id', $row->id)->sole();
        $this->assertSame(['application/pdf', strlen(self::PDF), hash('sha256', self::PDF)], [$file->mime_type, (int) $file->size_bytes, $file->sha256]);
        $this->assertSame([$file->storage_key], array_values(array_diff(scandir($this->files), ['.', '..'])), 'One private copy under a server key.');
        // Nothing outside the complaint tables ties the account to the complaint.
        $this->assertSame($shared, $this->sharedCounts());
        $this->assertSame(0, $this->database->table('audit_events')->where('subject_type', 'like', '%complaint%')->count());
        $this->assertSame(0, $this->database->table('command_attempts')->where('command_type', 'like', '%complaint%')->count());
        // The employee follows it on their own page, with their own copy of the file.
        $this->httpRequest('/staff/complaints/'.$reference.'?lang=ar')->assertOk()->assertSee(self::SUBJECT)->assertSee('data-complaint-attachment', false);
        $this->assertSame(self::PDF, $this->download('/staff/complaints/'.$reference.'/attachment?lang=ar', $reference));

        $this->signIn('hr');
        $sender = $this->senderTraces('employee');
        $pages = [
            $this->httpRequest('/staff/complaints/hr?lang=ar')->assertOk()->assertSee($reference)->assertSee(self::SUBJECT)
                ->assertSee(__('complaints.identities.anonymous', [], 'ar'))->assertSee(__('complaints.categories.schedule', [], 'ar')),
            $this->httpRequest('/staff/complaints/hr/'.$reference.'?lang=ar')->assertOk()->assertSee(self::SUBJECT)->assertSee('سطر ثان')
                ->assertSee('data-complaint-sender="anonymous"', false)->assertSee(__('complaints.anonymous_submitter', [], 'ar')),
            $this->httpRequest('/staff/complaints/hr/'.$reference.'?lang=en')->assertOk(),
        ];
        $this->assertSame(self::PDF, $this->download('/staff/complaints/hr/'.$reference.'/attachment?lang=ar', $reference, $sender));
        // HR's inbox and the shared notification surfaces carry no complaint text; the home notice is a count.
        $this->httpRequest('/staff/notifications?lang=ar')->assertOk()->assertDontSee(self::SUBJECT);
        $this->assertStringNotContainsString(self::SUBJECT, $this->httpRequest('/staff/notifications/menu?lang=ar')->assertOk()->getContent());
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee('data-complaints-summary', false)
            ->assertSee(trans_choice('complaints.home_waiting', 1, ['count' => 1], 'ar'))->assertDontSee(self::SUBJECT);

        // The Owner sees it as soon as it is submitted, as anonymous, read-only.
        $this->signIn('owner');
        $pages[] = $this->httpRequest('/owner/hr/complaints?lang=ar')->assertOk()->assertSee($reference)->assertSee(self::SUBJECT)
            ->assertSee('data-complaint-status="submitted"', false);
        $pages[] = $this->httpRequest('/owner/hr/complaints/'.$reference.'?lang=ar')->assertOk()->assertSee('data-complaint-read-only', false)
            ->assertSee('data-complaint-sender="anonymous"', false)->assertSee(__('complaints.unassigned', [], 'ar'));
        $this->assertSame(self::PDF, $this->download('/owner/hr/complaints/'.$reference.'/attachment?lang=ar', $reference, $sender));
        foreach ($pages as $page) {
            $this->assertRedacted($page, $sender);
            // The submission date only, never its time.
            $page->assertDontSee(GroundReminders::local($row->submitted_at));
        }
        $pages[1]->assertSee(substr(GroundReminders::local($row->submitted_at), 0, 10));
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
        $this->signIn('owner');
        $this->httpRequest('/owner/hr/complaints/'.$reference.'?lang=ar')->assertOk()->assertSee('عضو complainant@example.test')->assertDontSee('colleague@example.test');
    }

    public function test_employee_follows_only_their_own_and_every_other_reader_or_writer_is_refused(): void
    {
        $this->signIn('employee');
        $key = bin2hex(random_bytes(16));
        $reference = $this->submit(['attachment' => UploadedFile::fake()->createWithContent('a.pdf', self::PDF)], $key);
        // A repeated submission of the same form is one complaint and one stored file.
        $this->assertSame($reference, $this->submit(['attachment' => UploadedFile::fake()->createWithContent('a.pdf', self::PDF)], $key));
        $this->assertSame(1, $this->database->table('employee_complaints')->count());
        $this->assertCount(1, array_diff(scandir($this->files), ['.', '..']));
        $this->httpRequest('/staff/complaints?lang=ar')->assertOk()->assertSee($reference);
        $this->httpRequest('/staff/complaints/'.$reference.'?lang=ar')->assertOk()->assertSee(self::SUBJECT)->assertSee('data-complaint-no-reply', false)
            ->assertDontSee('data-complaint-reply-form', false);
        // Replying is possible only while HR asks.
        $this->httpRequest('/staff/complaints/'.$reference.'/reply', ['lang' => 'ar', 'message' => 'رد مبكر'])->assertSessionHas('status', __('complaints.step_already', [], 'ar'));
        // The employee is not HR.
        $this->httpRequest('/staff/complaints/hr?lang=ar')->assertForbidden()->assertDontSee(self::SUBJECT);
        $this->httpRequest('/staff/complaints/hr/'.$reference.'?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/complaints/hr/'.$reference.'/attachment?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/complaints/hr/'.$reference.'/close', ['lang' => 'ar', 'outcome' => 'إغلاق ذاتي'])->assertForbidden();

        // Another employee: not in the list, and the reference and its file are unknown to them.
        $this->signIn('other_employee');
        $this->httpRequest('/staff/complaints?lang=ar')->assertOk()->assertDontSee($reference)->assertSee('data-complaints-empty', false);
        $this->httpRequest('/staff/complaints/'.$reference.'?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/complaints/'.$reference.'/attachment?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/complaints/'.$reference.'/reply', ['lang' => 'ar', 'message' => 'تدخل'])->assertNotFound();

        // The department head has no view beyond their own submissions, and no HR or Owner area.
        $this->signIn('visa_head');
        $this->httpRequest('/staff/complaints?lang=ar')->assertOk()->assertDontSee($reference)->assertDontSee(route('staff.complaints.hr.index', ['lang' => 'ar']), false);
        $this->httpRequest('/staff/complaints/'.$reference.'?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/complaints/hr?lang=ar')->assertForbidden()->assertDontSee(self::SUBJECT);
        $this->httpRequest('/staff/complaints/hr/'.$reference.'?lang=ar')->assertForbidden()->assertDontSee(self::SUBJECT);
        $this->httpRequest('/staff/complaints/hr/'.$reference.'/take', ['lang' => 'ar'])->assertForbidden();
        $this->httpRequest('/owner/hr/complaints?lang=ar')->assertRedirect();
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee('data-complaints-summary', false);

        // The Owner reads, and every mutation path refuses them: staff commands need a staff session, Owner paths are GET only.
        $this->signIn('owner');
        $this->httpRequest('/owner/hr/complaints/'.$reference.'?lang=ar')->assertOk()->assertSee(self::SUBJECT);
        foreach (['take' => [], 'clarify' => ['message' => 'سؤال'], 'note' => ['message' => 'ملاحظة'], 'close' => ['outcome' => 'إغلاق']] as $command => $input) {
            $this->httpRequest('/owner/hr/complaints/'.$reference.'?lang=ar')->assertOk();
            $this->httpRequest('/staff/complaints/hr/'.$reference.'/'.$command, $input + ['lang' => 'ar'])->assertRedirect(route('login', ['lang' => 'ar']));
            // No Owner command route exists at all.
            $this->httpRequest('/owner/hr/complaints/'.$reference.'/'.$command, $input + ['lang' => 'ar'])->assertNotFound();
        }
        $this->assertSame(405, $this->httpRequest('/owner/hr/complaints/'.$reference, ['lang' => 'ar', 'status' => 'closed'])->getStatusCode());
        $this->httpRequest('/owner/hr/complaints/'.$reference.'?lang=ar')->assertOk();
        $this->httpRequest('/staff/complaints/'.$reference.'/reply', ['lang' => 'ar', 'message' => 'رد'])->assertRedirect(route('login', ['lang' => 'ar']));
        $this->httpRequest('/staff/complaints/hr/'.$reference.'?lang=ar')->assertRedirect(route('login', ['lang' => 'ar']));
        $this->assertSame(['submitted', null, null], $this->state($reference, ['status', 'assignee_user_id', 'outcome']));
        $this->assertSame(0, $this->database->table('employee_complaint_messages')->count());
    }

    public function test_hr_takes_asks_notes_and_closes_and_the_employee_sees_only_what_is_meant_for_them(): void
    {
        $this->signIn('employee');
        $reference = $this->submit([]);

        $this->signIn('hr');
        $step = fn (string $command, array $data = []) => $this->httpRequest('/staff/complaints/hr/'.$reference.'/'.$command, $data + ['lang' => 'ar']);
        $step('take')->assertRedirect(route('staff.complaints.hr.show', ['reference' => $reference, 'lang' => 'ar']))
            ->assertSessionHas('status', __('complaints.step_saved.take', [], 'ar'));
        $this->assertSame(['acknowledged', $this->accounts['hr']['id'], $this->accounts['hr']['id']], $this->state($reference, ['status', 'assignee_user_id', 'acknowledged_by_user_id']));
        $step('take')->assertSessionHas('status', __('complaints.step_already', [], 'ar'));
        $step('clarify', ['message' => '   '])->assertRedirect()->assertSessionHasErrors('message');
        $step('clarify', ['message' => "متى بدأ ذلك؟\nومن كان حاضراً؟"])->assertSessionHas('status', __('complaints.step_saved.clarify', [], 'ar'));
        $step('note', ['message' => 'ملاحظة داخلية سرية للموارد'])->assertSessionHas('status', __('complaints.step_saved.note', [], 'ar'));
        $this->assertSame('clarification', $this->state($reference, ['status'])[0]);
        $this->httpRequest('/staff/complaints/hr/unknown/close', ['lang' => 'ar', 'outcome' => 'x'])->assertNotFound();
        $this->httpRequest('/staff/complaints/hr/'.$reference.'/forward', ['lang' => 'ar'])->assertNotFound();
        $this->httpRequest('/staff/complaints/hr/'.$reference.'/respond', ['lang' => 'ar', 'reply' => 'رد'])->assertNotFound();

        $this->signIn('employee');
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee('data-complaints-awaiting-me', false);
        $this->httpRequest('/staff/complaints/'.$reference.'?lang=ar')->assertOk()->assertSee('data-complaint-status="clarification"', false)
            ->assertSee('متى بدأ ذلك؟')->assertSee('data-complaint-reply-form', false)->assertDontSee('ملاحظة داخلية سرية للموارد')
            ->assertDontSee('عضو hr@example.test');
        $this->httpRequest('/staff/complaints/'.$reference.'/reply', ['lang' => 'ar', 'message' => 'بدأ الأسبوع الماضي'])
            ->assertRedirect(route('staff.complaints.show', ['reference' => $reference, 'lang' => 'ar']))->assertSessionHas('status', __('complaints.reply_saved', [], 'ar'));
        $this->assertNull($this->database->table('employee_complaint_messages')->where('kind', 'employee_reply')->value('author_user_id'));
        $this->assertSame('acknowledged', $this->state($reference, ['status'])[0]);

        $this->signIn('hr');
        $this->httpRequest('/staff/complaints/hr?lang=ar')->assertOk()->assertSee('data-complaint-replied', false);
        $this->httpRequest('/staff/complaints/hr/'.$reference.'?lang=ar')->assertOk()->assertSee('بدأ الأسبوع الماضي')->assertSee('ملاحظة داخلية سرية للموارد');
        $step('close', ['outcome' => ' '])->assertSessionHasErrors('outcome');
        $step('close', ['outcome' => "عُدّل جدول المناوبات\nابتداءً من الشهر القادم"])->assertSessionHas('status', __('complaints.step_saved.close', [], 'ar'));
        $step('clarify', ['message' => 'سؤال متأخر'])->assertSessionHas('status', __('complaints.step_already', [], 'ar'));
        $step('note', ['message' => 'ملاحظة بعد الإغلاق'])->assertSessionHas('status', __('complaints.step_saved.note', [], 'ar'));
        $this->assertSame(['closed', "عُدّل جدول المناوبات\nابتداءً من الشهر القادم"], $this->state($reference, ['status', 'outcome']));
        $this->httpRequest('/staff/complaints/hr/'.$reference.'?lang=ar')->assertOk()->assertDontSee('name="outcome"', false);

        $this->signIn('employee');
        $this->httpRequest('/staff/complaints/'.$reference.'?lang=ar')->assertOk()->assertSee('data-complaint-outcome-text', false)
            ->assertSee('عُدّل جدول المناوبات')->assertDontSee('ملاحظة بعد الإغلاق')->assertDontSee('ملاحظة داخلية سرية للموارد');

        // The Owner sees the reviewer, the whole trail and the outcome, and changes nothing.
        $this->signIn('owner');
        $this->httpRequest('/owner/hr/complaints/'.$reference.'?lang=ar')->assertOk()->assertSee('عضو hr@example.test')->assertSee('ملاحظة داخلية سرية للموارد')
            ->assertSee('عُدّل جدول المناوبات')->assertSee('data-complaint-status="closed"', false)->assertDontSee('name="outcome"', false);
        $this->httpRequest('/owner/hr/complaints?lang=ar&status=closed')->assertOk()->assertSee($reference);
        $this->httpRequest('/owner/hr/complaints?lang=ar&status=submitted')->assertOk()->assertDontSee($reference);
    }

    public function test_a_complaint_from_before_the_rework_keeps_its_history_and_can_be_closed(): void
    {
        // Written exactly as the first slice stored an answered complaint: no category, reviewer, outcome or thread.
        $now = $this->database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $id = (int) $this->database->table('employee_complaints')->insertGetId(['reference' => 'CMP-LEGACY2345', 'identity_mode' => 'anonymous', 'identified_user_id' => null,
            'subject' => 'شكوى قديمة', 'body' => 'نص قديم', 'status' => 'responded', 'submitted_at' => $now, 'acknowledged_at' => $now,
            'acknowledged_by_user_id' => $this->accounts['hr']['id'], 'hr_reply' => 'رد قديم من الموارد', 'responded_at' => $now,
            'responded_by_user_id' => $this->accounts['hr']['id'], 'updated_at' => $now]);
        $this->database->table('employee_complaint_submitters')->insert(['complaint_id' => $id, 'submitter_user_id' => $this->accounts['employee']['id'],
            'idempotency_key' => bin2hex(random_bytes(16))]);

        $this->signIn('employee');
        $this->httpRequest('/staff/complaints/CMP-LEGACY2345?lang=ar')->assertOk()->assertSee('رد قديم من الموارد')->assertSee(__('complaints.category_legacy', [], 'ar'));
        $this->signIn('hr');
        $this->httpRequest('/staff/complaints/hr?lang=ar')->assertOk()->assertSee('CMP-LEGACY2345')->assertSee(__('complaints.category_legacy', [], 'ar'))
            ->assertSee('عضو hr@example.test');
        $this->httpRequest('/staff/complaints/hr/CMP-LEGACY2345/clarify', ['lang' => 'ar', 'message' => 'هل ما زالت المشكلة قائمة؟'])
            ->assertSessionHas('status', __('complaints.step_saved.clarify', [], 'ar'));
        $this->signIn('employee');
        $this->httpRequest('/staff/complaints/CMP-LEGACY2345/reply', ['lang' => 'ar', 'message' => 'نعم'])->assertSessionHas('status', __('complaints.reply_saved', [], 'ar'));
        $this->signIn('hr');
        $this->httpRequest('/staff/complaints/hr/CMP-LEGACY2345/close', ['lang' => 'ar', 'outcome' => 'أُغلقت بعد المتابعة'])
            ->assertSessionHas('status', __('complaints.step_saved.close', [], 'ar'));
        $this->assertSame(['closed', 'رد قديم من الموارد', null], $this->state('CMP-LEGACY2345', ['status', 'hr_reply', 'category']));
        $this->signIn('owner');
        $this->httpRequest('/owner/hr/complaints/CMP-LEGACY2345?lang=ar')->assertOk()->assertSee('رد قديم من الموارد')->assertSee('أُغلقت بعد المتابعة');
    }

    public function test_a_refused_attachment_stores_nothing(): void
    {
        $this->signIn('employee');
        foreach ([UploadedFile::fake()->createWithContent('fake.pdf', 'not a pdf at all'), UploadedFile::fake()->createWithContent('sheet.docx', 'PK'),
            UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf')] as $file) {
            $this->httpRequest('/staff/complaints', ['lang' => 'ar', 'category' => 'other', 'subject' => self::SUBJECT, 'body' => self::BODY,
                'idempotency_key' => bin2hex(random_bytes(16)), 'attachment' => $file])->assertStatus(303)->assertSessionHasErrors('attachment');
        }
        $this->httpRequest('/staff/complaints', ['lang' => 'ar', 'subject' => self::SUBJECT, 'body' => self::BODY, 'idempotency_key' => bin2hex(random_bytes(16))])
            ->assertStatus(303)->assertSessionHasErrors('category');
        $this->assertSame(0, $this->database->table('employee_complaints')->count());
        $this->assertSame([], array_values(array_diff(scandir($this->files), ['.', '..'])));
    }

    private function submit(array $input, ?string $key = null): string
    {
        $response = $this->httpRequest('/staff/complaints', $input + ['lang' => 'ar', 'category' => 'conduct', 'subject' => self::SUBJECT, 'body' => self::BODY,
            'idempotency_key' => $key ?? bin2hex(random_bytes(16))]);
        $response->assertStatus(303)->assertSessionHasNoErrors();
        $this->assertSame(1, preg_match('#/complaints/(CMP-[A-Z0-9]{10})#', $response->headers->get('Location'), $match));

        return $match[1];
    }

    /** The file's bytes, after proving it is a private attachment named after the reference alone, with no sender trace. */
    private function download(string $path, string $reference, array $traces = []): string
    {
        $response = $this->httpRequest($path)->assertOk();
        $this->assertSame('attachment; filename='.$reference.'-attachment.pdf', $response->headers->get('Content-Disposition'));
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        foreach ($traces as $trace) {
            $this->assertStringNotContainsString($trace, (string) $response->headers, $path);
        }

        return $response->streamedContent();
    }

    /** No sender trace in the body or the headers of a reader's response. */
    private function assertRedacted(TestResponse $page, array $traces): void
    {
        foreach ($traces as $trace) {
            $page->assertDontSee($trace, false);
            $this->assertStringNotContainsString($trace, (string) $page->headers);
        }
    }

    /** Everything an HR or Owner page must not carry about the account: names, code, email, department, ids and the file name. */
    private function senderTraces(string $account): array
    {
        $user = $this->database->table('users')->where('id', $this->accounts[$account]['id'])->first(['display_name_ar', 'display_name_en', 'account_code', 'recovery_email']);

        return [$user->display_name_ar, $user->display_name_en, $user->account_code, $user->recovery_email, 'وحدة-اصطناعية-سرية', 'Synthetic Secret Unit',
            'data-user="'.$this->accounts[$account]['id'].'"', '127.0.0.1', 'complainant'];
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
