<?php

namespace Tests\Feature;

use App\DepartmentFiles\DepartmentFileIntake;
use App\DepartmentFiles\DepartmentFileScanner;
use App\DepartmentFiles\DepartmentFileScans;
use App\DepartmentFiles\OnlyOfficeJwt;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\StaffSetupTestCase;
use ZipArchive;

/**
 * FIN-WORKSPACE slice 3 over real HTTP and MariaDB: Finance administrative files with a synthetic scanner and a faked
 * ONLYOFFICE Document Server. Proves own-file scope in lists, direct opens, downloads, editor sessions and callbacks, the
 * head's read-only team view, the Owner's grouped read-only view, and scan-before-access. No real scanner or editor is used.
 */
class DepartmentFilesHttpTest extends StaffSetupTestCase
{
    private const SECRET = 'a-synthetic-onlyoffice-secret-for-tests-only-1234';

    private const SERVER = 'https://docs.example.test';

    private array $accounts = [];

    private array $ids = [];

    private ?string $signedIn = null;

    public static ?string $verdict = 'clean';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['department_file_edit_sessions', 'department_file_versions', 'department_files', 'department_file_folders'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is required for office files.');
        }
        Storage::fake(DepartmentFileIntake::DISK);
        self::$verdict = 'clean';
        $this->app->instance(DepartmentFileScanner::class, new class implements DepartmentFileScanner
        {
            public function scan(string $path): ?string
            {
                return DepartmentFilesHttpTest::$verdict;
            }
        });
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->accounts['visa_head'] = ['id' => $this->staff['id'], 'account_code' => $this->staff['account_code']];
        $this->accounts['visa_employee'] = $this->member('employee', 'visa-employee@example.test', $this->staff['department']);
        $this->ids['finance'] = app(Departments::class)->createForOwner($this->session, ['code' => 'FINANCE', 'name_ar' => 'المالية', 'name_en' => 'Finance', 'display_order' => 5]);
        $this->accounts['head'] = $this->member('department_head', 'finance-head@example.test', $this->ids['finance']);
        app(Departments::class)->activateForOwner($this->session, $this->ids['finance'], ['reason' => 'تفعيل قسم المالية']);
        $this->accounts['ahmad'] = $this->member('employee', 'ahmad@example.test', $this->ids['finance']);
        $this->accounts['sara'] = $this->member('employee', 'sara@example.test', $this->ids['finance']);
        $this->ids['hr'] = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد', 'name_en' => 'HR', 'display_order' => 6]);
        $this->accounts['hr'] = $this->member('hr', 'hr@example.test', $this->ids['hr']);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            // Versions and editor sessions reference each other; the rows are synthetic and removed together.
            $this->database->statement('SET FOREIGN_KEY_CHECKS = 0');
            foreach (['department_file_edit_sessions', 'department_file_versions', 'department_files', 'department_file_folders'] as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->statement('SET FOREIGN_KEY_CHECKS = 1');
            $this->database->table('audit_events')->where('event_type', 'like', 'department_file.%')->delete();
        }
        parent::tearDown();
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
            $this->signInHttp();

            return;
        }
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->accounts[$account]['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function pdf(string $name = 'statement.pdf', string $marker = 'one'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'dfh-');
        file_put_contents($path, "%PDF-1.4\n% $marker\n%%EOF\n");

        return new UploadedFile($path, $name, 'application/pdf', UPLOAD_ERR_OK, true);
    }

    private function folder(string $name, ?int $parent = null): int
    {
        $this->httpRequest('/staff/finance/files/folders', ['name' => $name, 'lang' => 'ar'] + ($parent === null ? [] : ['parent_id' => (string) $parent]))->assertStatus(303);

        return (int) $this->database->table('department_file_folders')->where('name', $name)->value('id');
    }

    private function upload(int $folder, string $title, ?UploadedFile $file = null): int
    {
        $this->httpRequest('/staff/finance/files', ['folder_id' => (string) $folder, 'title' => $title, 'lang' => 'ar', 'file' => $file ?? $this->pdf()])->assertStatus(303);

        return (int) $this->database->table('department_files')->where('title', $title)->value('id');
    }

    private function versionId(int $file, int $number): int
    {
        return (int) $this->database->table('department_file_versions')->where('department_file_id', $file)->where('version_number', $number)->value('id');
    }

    public function test_employees_keep_their_own_files_head_reads_the_team_and_scan_gates_every_download(): void
    {
        $this->signIn('ahmad');
        $folderName = 'كشوف أحمد الخاصة';
        $reports = $this->folder($folderName);
        $november = $this->folder('نوفمبر', $reports);
        $this->httpRequest('/staff/finance/files/folders', ['name' => 'عميق', 'parent_id' => (string) $november, 'lang' => 'ar'])->assertStatus(303)->assertSessionHasErrors('parent_id');
        $this->httpRequest('/staff/finance/files/folders', ['name' => $folderName, 'lang' => 'ar'])->assertStatus(303)->assertSessionHasErrors('name');
        $file = $this->upload($november, 'كشف الصندوق');
        $this->httpRequest('/staff/finance/files', ['folder_id' => (string) $november, 'lang' => 'ar',
            'file' => UploadedFile::fake()->create('tool.exe', 4, 'application/octet-stream')])->assertStatus(303)->assertSessionHasErrors('file');
        $v1 = $this->versionId($file, 1);
        $this->assertSame(['pending_scan', null], [(string) $this->database->table('department_file_versions')->where('id', $v1)->value('scan_status'),
            $this->database->table('department_files')->where('id', $file)->value('current_version_id')]);
        $this->httpRequest("/staff/finance/files/$file/versions/$v1?lang=ar")->assertNotFound();

        $this->assertSame(['available' => 1, 'rejected' => 0, 'pending' => 0], app(DepartmentFileScans::class)->run(10));
        $this->assertSame($v1, (int) $this->database->table('department_files')->where('id', $file)->value('current_version_id'));
        $download = $this->httpRequest("/staff/finance/files/$file/versions/$v1?lang=ar")->assertOk();
        $download->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));

        // A new version waits for its scan; an infected one is rejected and the current clean version stays.
        $this->httpRequest("/staff/finance/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf('v2.pdf', 'two')])->assertStatus(303);
        self::$verdict = 'infected';
        $this->assertSame(['available' => 0, 'rejected' => 1, 'pending' => 0], app(DepartmentFileScans::class)->run(10));
        $this->assertSame($v1, (int) $this->database->table('department_files')->where('id', $file)->value('current_version_id'));
        $this->httpRequest('/staff/finance/files/'.$file.'/versions/'.$this->versionId($file, 2).'?lang=ar')->assertNotFound();
        $this->httpRequest("/staff/finance/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf('v3.pdf', 'three')])->assertStatus(303);
        self::$verdict = null;
        $this->assertSame(['available' => 0, 'rejected' => 0, 'pending' => 1], app(DepartmentFileScans::class)->run(10), 'No verdict keeps it pending.');

        // Another employee sees nothing of Ahmad's, directly or by ID.
        $this->signIn('sara');
        $this->httpRequest('/staff/finance/files?lang=ar')->assertOk()->assertDontSee('كشف الصندوق')->assertDontSee($folderName);
        $this->httpRequest("/staff/finance/files/$file?lang=ar")->assertNotFound();
        $this->httpRequest("/staff/finance/files/$file/versions/$v1?lang=ar")->assertNotFound();
        $this->httpRequest("/staff/finance/files?lang=ar&folder=$november")->assertNotFound();
        $this->httpRequest('/staff/finance/files', ['folder_id' => (string) $november, 'title' => 'دخيل', 'lang' => 'ar', 'file' => $this->pdf()])->assertStatus(303)->assertSessionHasErrors('folder_id');
        $this->assertGreaterThanOrEqual(400, $this->httpRequest("/staff/finance/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf()])->getStatusCode());
        $this->assertSame(3, $this->database->table('department_file_versions')->where('department_file_id', $file)->count());

        // The head reads and downloads team files but never adds a version to them.
        $this->signIn('head');
        $this->httpRequest('/staff/finance/files?lang=ar')->assertOk()->assertSee('كشف الصندوق');
        $this->httpRequest("/staff/finance/files/$file?lang=ar")->assertOk()->assertSee(__('department_files.read_only'))
            ->assertDontSee('action="'.route('staff.finance-files.versions.store', ['id' => $file]).'"', false);
        $this->httpRequest("/staff/finance/files/$file/versions/$v1?lang=ar")->assertOk();
        $this->httpRequest("/staff/finance/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf()])->assertForbidden();
        $this->httpRequest('/staff/finance/files/folders', ['name' => 'داخل مجلد أحمد', 'parent_id' => (string) $reports, 'lang' => 'ar'])->assertSessionHasErrors('parent_id');
        $this->assertSame(3, $this->database->table('department_file_versions')->where('department_file_id', $file)->count());
        $this->assertSame(
            [$this->accounts['ahmad']['id'], $this->accounts['head']['id']],
            $this->database->table('audit_events')->where('event_type', 'department_file.downloaded')->where('subject_id', $file)
                ->orderBy('id')->pluck('actor_user_id')->map(fn ($id): int => (int) $id)->all()
        );
    }

    public function test_other_departments_hr_and_transferred_accounts_get_nothing_while_the_owner_reads_by_department(): void
    {
        $this->signIn('ahmad');
        $file = $this->upload($this->folder('ملفاتي'), 'تسوية');
        app(DepartmentFileScans::class)->run(10);
        $v1 = $this->versionId($file, 1);
        foreach (['visa_head', 'visa_employee', 'hr'] as $account) {
            $this->signIn($account);
            $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee(route('staff.finance-files.index', ['lang' => 'ar']), false);
            $this->httpRequest('/staff/finance/files?lang=ar')->assertForbidden();
            $this->httpRequest("/staff/finance/files/$file?lang=ar")->assertForbidden();
            $this->httpRequest("/staff/finance/files/$file/versions/$v1?lang=ar")->assertNotFound();
        }
        $this->signIn('owner');
        $this->httpRequest('/owner/department-files?lang=ar')->assertOk()->assertSee('تسوية')->assertSee('المالية');
        $this->httpRequest("/owner/department-files/$file?lang=ar")->assertOk()->assertSee(__('department_files.audit_events.department_file.created'))
            ->assertSee(__('department_files.audit_events.department_file.version_scanned'));
        $this->httpRequest("/owner/department-files/$file/versions/$v1?lang=ar")->assertOk();
        $this->httpRequest('/owner/workspace/files?lang=ar')->assertRedirect(route('owner.department-files.index', ['lang' => 'ar']));
        $this->httpRequest('/staff/finance/files?lang=ar')->assertRedirect();

        // Moving Ahmad out of Finance ends his access at once; the file stays in Finance for the head.
        $this->database->table('users')->where('id', $this->accounts['ahmad']['id'])->update(['current_department_id' => $this->staff['department']]);
        $this->signIn('ahmad');
        $this->httpRequest("/staff/finance/files/$file?lang=ar")->assertForbidden();
        $this->signIn('head');
        $this->httpRequest("/staff/finance/files/$file?lang=ar")->assertOk()->assertSee('تسوية');
    }

    public function test_onlyoffice_session_document_and_callback_are_signed_scoped_and_save_once(): void
    {
        config()->set('department_files.onlyoffice', ['enabled' => true, 'server_url' => self::SERVER, 'jwt_secret' => self::SECRET, 'session_minutes' => 60]);
        $this->signIn('ahmad');
        $folder = $this->folder('مستندات');
        $this->httpRequest('/staff/finance/files/blank', ['folder_id' => (string) $folder, 'title' => 'ميزانية', 'kind' => 'xlsx', 'lang' => 'ar'])->assertStatus(303);
        $file = (int) $this->database->table('department_files')->where('title', 'ميزانية')->value('id');
        $this->httpRequest("/staff/finance/files/$file/edit?lang=ar")->assertForbidden();
        app(DepartmentFileScans::class)->run(10);
        $page = $this->httpRequest("/staff/finance/files/$file/edit?lang=ar")->assertOk()->assertSee(self::SERVER.'/web-apps/apps/api/documents/api.js', false);
        $this->httpRequest("/staff/finance/files/$file/edit?lang=ar")->assertOk();
        $this->assertSame(1, $this->database->table('department_file_edit_sessions')->where('department_file_id', $file)->count(), 'Reopening joins the active session.');
        $edit = $this->database->table('department_file_edit_sessions')->where('department_file_id', $file)->first();
        $this->assertStringContainsString($edit->document_key, $page->getContent());
        $this->assertStringNotContainsString(self::SECRET, $page->getContent());

        $document = URL::temporarySignedRoute('department-files.onlyoffice.document', now()->addMinutes(10), ['session' => $edit->id]);
        $callback = URL::temporarySignedRoute('department-files.onlyoffice.callback', now()->addMinutes(10), ['session' => $edit->id]);
        $bearer = ['Authorization' => 'Bearer '.OnlyOfficeJwt::encode(['payload' => ['url' => $document]], self::SECRET)];
        $this->get($document)->assertNotFound();
        $this->withHeaders($bearer)->get(route('department-files.onlyoffice.document', ['session' => $edit->id]))->assertForbidden();
        $this->withHeaders($bearer)->get($document)->assertOk();
        $this->postJson($callback, ['key' => $edit->document_key, 'status' => 2, 'url' => self::SERVER.'/cache/out.xlsx'])->assertForbidden()->assertJson(['error' => 1]);
        $this->postJson($callback, ['token' => OnlyOfficeJwt::encode(['key' => str_repeat('0', 40), 'status' => 2, 'url' => self::SERVER.'/x'], self::SECRET)])->assertJson(['error' => 1]);

        // The other employee cannot open Ahmad's editor; the head neither.
        foreach (['sara', 'head'] as $account) {
            $this->signIn($account);
            $this->assertContains($this->httpRequest("/staff/finance/files/$file/edit?lang=ar")->getStatusCode(), [403, 404]);
        }
        $this->assertSame(1, $this->database->table('department_file_edit_sessions')->count());

        $edited = app(DepartmentFileIntake::class)->blank(DepartmentFileIntake::XLSX);
        Http::fake([self::SERVER.'/*' => Http::response(file_get_contents($edited), 200), '*' => Http::response('nope', 500)]);
        @unlink($edited);
        $save = ['token' => OnlyOfficeJwt::encode(['key' => $edit->document_key, 'status' => 2, 'url' => self::SERVER.'/cache/out.xlsx'], self::SECRET)];
        $this->postJson($callback, $save)->assertOk()->assertExactJson(['error' => 0]);
        $this->postJson($callback, $save)->assertOk()->assertExactJson(['error' => 0]);
        $versions = $this->database->table('department_file_versions')->where('department_file_id', $file)->orderBy('version_number')->get(['version_number', 'source', 'scan_status', 'edit_session_id']);
        $this->assertSame([[1, 'blank', 'available', null], [2, 'onlyoffice', 'pending_scan', (int) $edit->id]],
            $versions->map(fn (object $row): array => [(int) $row->version_number, $row->source, $row->scan_status, $row->edit_session_id === null ? null : (int) $row->edit_session_id])->all());
        $this->assertSame('saved', $this->database->table('department_file_edit_sessions')->where('id', $edit->id)->value('state'));

        // A new session whose callback names another host is refused without a version.
        app(DepartmentFileScans::class)->run(10);
        $this->signIn('ahmad');
        $this->httpRequest("/staff/finance/files/$file/edit?lang=ar")->assertOk();
        $second = $this->database->table('department_file_edit_sessions')->where('department_file_id', $file)->where('state', 'active')->first();
        $this->postJson(URL::temporarySignedRoute('department-files.onlyoffice.callback', now()->addMinutes(10), ['session' => $second->id]),
            ['token' => OnlyOfficeJwt::encode(['key' => $second->document_key, 'status' => 2, 'url' => 'https://evil.example.test/out.xlsx'], self::SECRET)])->assertExactJson(['error' => 0]);
        $this->assertSame(['failed', 'editor_result_refused'], [(string) $this->database->table('department_file_edit_sessions')->where('id', $second->id)->value('state'),
            (string) $this->database->table('department_file_edit_sessions')->where('id', $second->id)->value('safe_error_code')]);
        $this->assertSame(2, $this->database->table('department_file_versions')->where('department_file_id', $file)->count());
    }
}
