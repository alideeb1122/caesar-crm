<?php

namespace Tests\Feature;

use App\DepartmentFiles\DepartmentFileIntake;
use App\DepartmentFiles\DepartmentFileScanner;
use App\DepartmentFiles\DepartmentFileScans;
use App\DepartmentFiles\OnlyOfficeEditor;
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
use Illuminate\Testing\TestResponse;
use Tests\Support\StaffSetupTestCase;
use ZipArchive;

/**
 * FIN-WORKSPACE slice 3, FIN-ADMIN-FILES and DEPARTMENT-FILES-EXPANSION over real HTTP and MariaDB: the administrative files of
 * Finance, Visa, Reservations and HR employees (and the Visa, Reservations and Finance heads), with a synthetic scanner
 * and a faked ONLYOFFICE Document Server. Proves own-file scope in lists, direct opens, downloads, editor sessions and
 * callbacks, the head's read-only team view, the Owner's grouped read-only view, scan-before-access by default, the Staging
 * unscanned exception (D-282), both token header conventions, retryable and refused saves, and stale-save protection. No
 * real scanner or editor is used.
 */
class DepartmentFilesHttpTest extends StaffSetupTestCase
{
    private const SECRET = 'a-synthetic-onlyoffice-secret-for-tests-only-1234';

    private const SERVER = 'https://docs.example.test';

    private const STAGE = 'stage.example.test';

    private array $accounts = [];

    private array $ids = [];

    private ?string $signedIn = null;

    private bool $staging = false;

    /** Queued Document Server replies for the edited-file fetch, consumed in order. */
    private array $replies = [];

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
        if ($this->staging) {
            $this->stagingHttp();
        }
        if ($this->signedIn !== null) {
            $this->httpRequest($this->signedIn === 'owner' ? '/owner/logout' : '/staff/logout', []);
        }
        $this->signedIn = $account;
        if ($account === 'owner') {
            // signInHttp() would reset the environment to local; the same two requests keep the Staging host when it is on.
            $this->httpRequest('/login')->assertOk();
            $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password, 'remember' => '0'])
                ->assertRedirect(route('owner.home', ['lang' => 'ar']));

            return;
        }
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->accounts[$account]['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    /** The Staging HTTP guard as on the host (same settings as VisaBasicFilesTest::http), with the D-282 exception on. */
    private function stagingHttp(): void
    {
        $this->app->instance('env', 'staging');
        config()->set('department_files.unscanned_staging', true);
        config()->set('onboarding.staging_http_enabled', true);
        config()->set('onboarding.staging_host', self::STAGE);
        config()->set('app.url', 'https://'.self::STAGE);
        config()->set('session.secure', true);
        config()->set('session.domain', null);
        config()->set('session.same_site', 'lax');
        app('url')->forceRootUrl('https://'.self::STAGE);
        app('url')->forceScheme('https');
        $this->withServerVariables(['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1']);
    }

    private function editorOn(): void
    {
        config()->set('department_files.onlyoffice', ['enabled' => true, 'server_url' => self::SERVER, 'jwt_secret' => self::SECRET, 'session_minutes' => 60]);
    }

    /** Office bytes of $mime that differ from the blank template (a saved edit). */
    private function edited(string $mime, string $marker): string
    {
        $path = app(DepartmentFileIntake::class)->blank($mime);
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString(...($mime === DepartmentFileIntake::XLSX
            ? ['xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>'.$marker.'</t></is></c></row></sheetData></worksheet>']
            : ['word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.$marker.'</w:t></w:r></w:p></w:body></w:document>']));
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    private function officeUpload(string $mime, string $name, string $marker): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'dfh-office-');
        file_put_contents($path, $this->edited($mime, $marker));

        return new UploadedFile($path, $name, $mime, UPLOAD_ERR_OK, true);
    }

    private function activeSession(int $file): object
    {
        return $this->database->table('department_file_edit_sessions')->where('department_file_id', $file)->where('state', 'active')->sole();
    }

    private function documentUrl(object $edit): string
    {
        return URL::temporarySignedRoute('department-files.onlyoffice.document', now()->addMinutes(10), ['session' => $edit->id]);
    }

    /** One Document Server GET of the session's document with exactly $headers (no header left from an earlier call). */
    private function fetchDocument(string $url, array $headers): TestResponse
    {
        $this->flushHeaders();
        $response = $this->withHeaders($headers)->get($url);
        $this->flushHeaders();

        return $response;
    }

    /**
     * One Document Server callback for $edit: signed in the body ('token'), or, with $headers, as the plain JSON body the
     * server sends beside its header token.
     */
    private function serverCallback(object $edit, array $data, array $headers = []): TestResponse
    {
        $url = URL::temporarySignedRoute('department-files.onlyoffice.callback', now()->addMinutes(10), ['session' => $edit->id]);
        $body = ['key' => OnlyOfficeEditor::KEY_PREFIX.$edit->document_key] + $data;
        $this->flushHeaders();
        $response = $this->withHeaders($headers)->postJson($url, $headers === [] ? ['token' => OnlyOfficeJwt::encode($body, self::SECRET)] : $body);
        $this->flushHeaders();

        return $response;
    }

    private function headerToken(string $name, array $payload, string $prefix = 'Bearer '): array
    {
        return [$name => $prefix.OnlyOfficeJwt::encode(['payload' => $payload], self::SECRET)];
    }

    private function versionRows(int $file): array
    {
        return $this->database->table('department_file_versions')->where('department_file_id', $file)->orderBy('version_number')
            ->get(['version_number', 'source', 'scan_status', 'unscanned_at'])
            ->map(fn (object $row): array => [(int) $row->version_number, $row->source, $row->scan_status, $row->unscanned_at !== null])->all();
    }

    private function pdf(string $name = 'statement.pdf', string $marker = 'one'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'dfh-');
        file_put_contents($path, "%PDF-1.4\n% $marker\n%%EOF\n");

        return new UploadedFile($path, $name, 'application/pdf', UPLOAD_ERR_OK, true);
    }

    private function folder(string $name, ?int $parent = null): int
    {
        $this->httpRequest('/staff/files/folders', ['name' => $name, 'lang' => 'ar'] + ($parent === null ? [] : ['parent_id' => (string) $parent]))->assertStatus(303);

        return (int) $this->database->table('department_file_folders')->where('name', $name)->value('id');
    }

    private function upload(int $folder, string $title, ?UploadedFile $file = null): int
    {
        $this->httpRequest('/staff/files', ['folder_id' => (string) $folder, 'title' => $title, 'lang' => 'ar', 'file' => $file ?? $this->pdf()])->assertStatus(303);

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
        $this->httpRequest('/staff/files/folders', ['name' => 'عميق', 'parent_id' => (string) $november, 'lang' => 'ar'])->assertStatus(303)->assertSessionHasErrors('parent_id');
        $this->httpRequest('/staff/files/folders', ['name' => $folderName, 'lang' => 'ar'])->assertStatus(303)->assertSessionHasErrors('name');
        $file = $this->upload($november, 'كشف الصندوق');
        $this->httpRequest('/staff/files', ['folder_id' => (string) $november, 'lang' => 'ar',
            'file' => UploadedFile::fake()->create('tool.exe', 4, 'application/octet-stream')])->assertStatus(303)->assertSessionHasErrors('file');
        $v1 = $this->versionId($file, 1);
        $this->assertSame(['pending_scan', null], [(string) $this->database->table('department_file_versions')->where('id', $v1)->value('scan_status'),
            $this->database->table('department_files')->where('id', $file)->value('current_version_id')]);
        $this->httpRequest("/staff/files/$file/versions/$v1?lang=ar")->assertNotFound();

        $this->assertSame(['available' => 1, 'rejected' => 0, 'pending' => 0], app(DepartmentFileScans::class)->run(10));
        $this->assertSame($v1, (int) $this->database->table('department_files')->where('id', $file)->value('current_version_id'));
        $download = $this->httpRequest("/staff/files/$file/versions/$v1?lang=ar")->assertOk();
        $download->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));

        // A new version waits for its scan; an infected one is rejected and the current clean version stays.
        $this->httpRequest("/staff/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf('v2.pdf', 'two')])->assertStatus(303);
        self::$verdict = 'infected';
        $this->assertSame(['available' => 0, 'rejected' => 1, 'pending' => 0], app(DepartmentFileScans::class)->run(10));
        $this->assertSame($v1, (int) $this->database->table('department_files')->where('id', $file)->value('current_version_id'));
        $this->httpRequest('/staff/files/'.$file.'/versions/'.$this->versionId($file, 2).'?lang=ar')->assertNotFound();
        $this->httpRequest("/staff/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf('v3.pdf', 'three')])->assertStatus(303);
        self::$verdict = null;
        $this->assertSame(['available' => 0, 'rejected' => 0, 'pending' => 1], app(DepartmentFileScans::class)->run(10), 'No verdict keeps it pending.');

        // Another employee sees nothing of Ahmad's, directly or by ID.
        $this->signIn('sara');
        $this->httpRequest('/staff/files?lang=ar')->assertOk()->assertDontSee('كشف الصندوق')->assertDontSee($folderName);
        $this->httpRequest("/staff/files/$file?lang=ar")->assertNotFound();
        $this->httpRequest("/staff/files/$file/versions/$v1?lang=ar")->assertNotFound();
        $this->httpRequest("/staff/files?lang=ar&folder=$november")->assertNotFound();
        $this->httpRequest('/staff/files', ['folder_id' => (string) $november, 'title' => 'دخيل', 'lang' => 'ar', 'file' => $this->pdf()])->assertStatus(303)->assertSessionHasErrors('folder_id');
        $this->assertGreaterThanOrEqual(400, $this->httpRequest("/staff/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf()])->getStatusCode());
        $this->assertSame(3, $this->database->table('department_file_versions')->where('department_file_id', $file)->count());

        // The head reads and downloads team files but never adds a version to them.
        $this->signIn('head');
        $this->httpRequest('/staff/files?lang=ar')->assertOk()->assertSee('كشف الصندوق');
        $this->httpRequest("/staff/files/$file?lang=ar")->assertOk()->assertSee(__('department_files.read_only'))
            ->assertDontSee('action="'.route('staff.department-files.versions.store', ['id' => $file]).'"', false);
        $this->httpRequest("/staff/files/$file/versions/$v1?lang=ar")->assertOk();
        $this->httpRequest("/staff/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf()])->assertForbidden();
        $this->httpRequest('/staff/files/folders', ['name' => 'داخل مجلد أحمد', 'parent_id' => (string) $reports, 'lang' => 'ar'])->assertSessionHasErrors('parent_id');
        $this->assertSame(3, $this->database->table('department_file_versions')->where('department_file_id', $file)->count());
        $this->assertSame(
            [$this->accounts['ahmad']['id'], $this->accounts['head']['id']],
            $this->database->table('audit_events')->where('event_type', 'department_file.downloaded')->where('subject_id', $file)
                ->orderBy('id')->pluck('actor_user_id')->map(fn ($id): int => (int) $id)->all()
        );
    }

    public function test_other_departments_and_transferred_accounts_cannot_read_finance_files_while_the_owner_can(): void
    {
        $this->signIn('ahmad');
        $folder = $this->folder('ملفاتي');
        $file = $this->upload($folder, 'تسوية');
        app(DepartmentFileScans::class)->run(10);
        $v1 = $this->versionId($file, 1);
        // Visa members have their own space now, but nothing of Finance: not by list, folder ID, file ID, download or command.
        foreach (['visa_head', 'visa_employee'] as $account) {
            $this->signIn($account);
            $this->httpRequest('/staff/files?lang=ar')->assertOk()->assertDontSee('تسوية')->assertDontSee('ملفاتي');
            $this->assertCrossDepartmentDenied($file, $v1, $folder);
        }
        app(Departments::class)->activateForOwner($this->session, $this->ids['hr'], ['reason' => 'تفعيل قسم الموارد']);
        $this->signIn('hr');
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee(route('staff.department-files.index', ['lang' => 'ar']), false);
        $this->httpRequest('/staff/files?lang=ar')->assertOk()->assertDontSee('تسوية');
        $this->assertCrossDepartmentDenied($file, $v1, $folder);
        $this->signIn('owner');
        $this->httpRequest('/owner/department-files?lang=ar')->assertOk()->assertSee('تسوية')->assertSee('المالية');
        $this->httpRequest("/owner/department-files/$file?lang=ar")->assertOk()->assertSee(__('department_files.audit_events.department_file.created'))
            ->assertSee(__('department_files.audit_events.department_file.version_scanned'));
        $this->httpRequest("/owner/department-files/$file/versions/$v1?lang=ar")->assertOk();
        $this->httpRequest('/owner/workspace/files?lang=ar')->assertRedirect(route('owner.department-files.index', ['lang' => 'ar']));
        $this->httpRequest('/staff/files?lang=ar')->assertRedirect();

        // Moving Ahmad to Visa ends his Finance access at once; the file stays in Finance for the head.
        $this->database->table('users')->where('id', $this->accounts['ahmad']['id'])->update(['current_department_id' => $this->staff['department']]);
        $this->signIn('ahmad');
        $this->httpRequest('/staff/files?lang=ar')->assertOk()->assertDontSee('تسوية');
        $this->assertCrossDepartmentDenied($file, $v1, $folder);
        $this->signIn('head');
        $this->httpRequest("/staff/files/$file?lang=ar")->assertOk()->assertSee('تسوية');
        $this->assertSame($this->ids['finance'], (int) $this->database->table('department_files')->where('id', $file)->value('department_id'));
    }

    public function test_visa_reservations_and_hr_members_get_their_own_department_files_with_the_finance_rules(): void
    {
        $this->editorOn();
        $this->ids['reservations'] = app(Departments::class)->createForOwner($this->session, ['code' => 'RESERVATIONS', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations', 'display_order' => 3]);
        $this->accounts['res_head'] = $this->member('department_head', 'res-head@example.test', $this->ids['reservations']);
        app(Departments::class)->activateForOwner($this->session, $this->ids['reservations'], ['reason' => 'تفعيل قسم الحجوزات']);
        $this->accounts['res_employee'] = $this->member('employee', 'res-employee@example.test', $this->ids['reservations']);
        app(Departments::class)->activateForOwner($this->session, $this->ids['hr'], ['reason' => 'تفعيل قسم الموارد']);
        $this->accounts['hr_employee'] = $this->member('employee', 'hr-employee@example.test', $this->ids['hr']);
        $this->accounts['hr_employee2'] = $this->member('employee', 'hr-employee2@example.test', $this->ids['hr']);

        // Each employee creates, uploads, versions and edits their own files; the menu entry is shown and active, in Arabic and English.
        $own = [];
        foreach (['visa_employee' => 'فيزا', 'res_employee' => 'حجوزات', 'hr_employee' => 'موارد'] as $account => $name) {
            $this->signIn($account);
            $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee(route('staff.department-files.index', ['lang' => 'ar']), false);
            $this->assertMatchesRegularExpression('~<li class="menu-item active"><a class="menu-link" href="'.preg_quote(route('staff.department-files.index', ['lang' => 'en']), '~').'" title="Administrative files"\s+aria-current="page"~',
                (string) $this->httpRequest('/staff/files?lang=en')->assertOk()->getContent());
            $folder = $this->folder("مجلد $name");
            $file = $this->upload($folder, "ملف $name");
            $this->httpRequest("/staff/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf("$name-2.pdf", 'two')])->assertStatus(303);
            $this->httpRequest('/staff/files/blank', ['folder_id' => (string) $folder, 'title' => "مستند $name", 'kind' => 'docx', 'lang' => 'ar'])->assertStatus(303);
            $own[$account] = ['folder' => $folder, 'file' => $file, 'doc' => (int) $this->database->table('department_files')->where('title', "مستند $name")->value('id')];
        }
        app(DepartmentFileScans::class)->run(20);
        foreach ($own as $account => $ids) {
            $this->assertSame([[1, 'upload', 'available', false], [2, 'upload', 'available', false]], $this->versionRows($ids['file']));
            $own[$account]['v1'] = $this->versionId($ids['file'], 1);
        }
        foreach (['visa_employee' => $this->staff['department'], 'res_employee' => $this->ids['reservations'], 'hr_employee' => $this->ids['hr']] as $account => $department) {
            $this->assertSame([$department, 'employee'], [(int) $this->database->table('department_files')->where('id', $own[$account]['file'])->value('department_id'),
                (string) $this->database->table('department_files')->where('id', $own[$account]['file'])->value('creator_role_key')]);
        }

        // The creator's editor save is rechecked against the account's current department membership.
        $this->signIn('visa_employee');
        $this->httpRequest('/staff/files/'.$own['visa_employee']['doc'].'/edit?lang=ar')->assertOk();
        $edit = $this->activeSession($own['visa_employee']['doc']);
        $this->fetchDocument($this->documentUrl($edit), $this->headerToken('AuthorizationJwt', ['url' => $this->documentUrl($edit)]))->assertOk();
        Http::fake([self::SERVER.'/*' => Http::response($this->edited(DepartmentFileIntake::DOCX, 'visa edit'), 200)]);
        $this->serverCallback($edit, ['status' => 2, 'url' => self::SERVER.'/cache/visa.docx'])->assertOk()->assertExactJson(['error' => 0]);
        $this->assertSame(2, $this->database->table('department_file_versions')->where('department_file_id', $own['visa_employee']['doc'])->count());

        // Employees cannot read each other's files, even in HR.
        $this->signIn('hr_employee2');
        $this->httpRequest('/staff/files?lang=ar')->assertOk()->assertDontSee('ملف موارد')->assertDontSee('مجلد موارد');
        $this->assertCrossDepartmentDenied($own['hr_employee']['file'], $own['hr_employee']['v1'], $own['hr_employee']['folder']);
        $this->signIn('hr');
        $hrFolder = $this->folder('مجلد مسؤول الموارد');
        $hrFile = $this->upload($hrFolder, 'ملف مسؤول الموارد');
        $hrRow = $this->database->table('department_files')->where('id', $hrFile)->first();
        $this->assertSame([$this->ids['hr'], 'hr'], [(int) $hrRow->department_id, $hrRow->creator_role_key]);
        app(DepartmentFileScans::class)->run(10);
        $hrVersion = $this->versionId($hrFile, 1);
        $this->httpRequest("/staff/files/$hrFile?lang=ar")->assertOk()->assertSee('ملف مسؤول الموارد');
        $this->httpRequest("/staff/files/$hrFile/versions/$hrVersion?lang=ar")->assertOk();
        $this->signIn('hr_employee');
        $this->assertCrossDepartmentDenied($hrFile, $hrVersion, $hrFolder);
        foreach (['visa_head' => ['res_employee', 'hr_employee'], 'res_head' => ['visa_employee', 'hr_employee'], 'hr' => ['visa_employee', 'res_employee'], 'res_employee' => ['visa_employee'], 'head' => ['visa_employee', 'res_employee', 'hr_employee']] as $reader => $others) {
            $this->signIn($reader);
            foreach ($others as $other) {
                $this->assertCrossDepartmentDenied($own[$other]['file'], $own[$other]['v1'], $own[$other]['folder'], $own[$other]['doc']);
            }
        }

        // Each head reads and downloads the own department's team files read-only, and edits only their own.
        foreach (['visa_head' => 'visa_employee', 'res_head' => 'res_employee', 'hr' => 'hr_employee'] as $head => $employee) {
            $this->signIn($head);
            ['file' => $file, 'v1' => $v1, 'folder' => $folder, 'doc' => $doc] = $own[$employee];
            $this->httpRequest('/staff/files?lang=ar')->assertOk()->assertSee((string) $this->database->table('department_files')->where('id', $file)->value('title'));
            $this->httpRequest("/staff/files?lang=ar&folder=$folder")->assertOk();
            $this->httpRequest("/staff/files/$file?lang=ar")->assertOk()->assertSee(__('department_files.read_only'))
                ->assertDontSee('action="'.route('staff.department-files.versions.store', ['id' => $file]).'"', false);
            $this->httpRequest("/staff/files/$file/versions/$v1?lang=ar")->assertOk();
            $this->httpRequest("/staff/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf()])->assertForbidden();
            $this->assertContains($this->httpRequest("/staff/files/$doc/edit?lang=ar")->getStatusCode(), [403, 404]);
            $this->httpRequest('/staff/files', ['folder_id' => (string) $folder, 'title' => 'دخيل رئيس', 'lang' => 'ar', 'file' => $this->pdf()])->assertStatus(303)->assertSessionHasErrors('folder_id');
            $mine = $this->upload($this->folder("مجلد $head"), "ملف $head");
            $this->httpRequest("/staff/files/$mine/versions", ['lang' => 'ar', 'file' => $this->pdf('head-2.pdf', 'head two')])->assertStatus(303);
            $this->assertSame([2, $head === 'hr' ? 'hr' : 'department_head'], [$this->database->table('department_file_versions')->where('department_file_id', $mine)->count(),
                (string) $this->database->table('department_files')->where('id', $mine)->value('creator_role_key')]);
            $this->assertSame(2, $this->database->table('department_file_versions')->where('department_file_id', $file)->count());
        }
        $this->assertSame(0, $this->database->table('department_files')->where('title', 'دخيل رئيس')->count());

        // The Owner reads every department grouped, filtered by department and creator, and changes nothing.
        $this->signIn('owner');
        $this->httpRequest('/owner/department-files?lang=ar')->assertOk()->assertSee('ملف فيزا')
            ->assertSeeInOrder(['الحجوزات</h2>', 'ملف حجوزات', 'الموارد</h2>', 'ملف موارد'], false);
        $this->httpRequest('/owner/department-files?lang=ar&department='.$this->ids['reservations'])->assertOk()->assertSee('ملف حجوزات')->assertDontSee('ملف فيزا')->assertDontSee('ملف موارد');
        $this->httpRequest('/owner/department-files?lang=ar&department='.$this->ids['reservations'].'&creator='.$this->accounts['res_head']['id'])->assertOk()
            ->assertSee('ملف res_head')->assertDontSee('ملف حجوزات');
        $this->httpRequest('/owner/department-files/'.$own['hr_employee']['file'].'/versions/'.$own['hr_employee']['v1'].'?lang=ar')->assertOk();
        $this->httpRequest('/staff/files/'.$own['hr_employee']['file'].'/versions', ['lang' => 'ar', 'file' => $this->pdf()])->assertRedirect();

        // A transfer or a suspension ends the old access at once; the files stay with their original departments.
        $this->database->table('users')->where('id', $this->accounts['visa_employee']['id'])->update(['current_department_id' => $this->ids['reservations']]);
        $this->signIn('visa_employee');
        $this->httpRequest('/staff/files?lang=ar')->assertOk()->assertDontSee('ملف فيزا');
        $this->assertCrossDepartmentDenied($own['visa_employee']['file'], $own['visa_employee']['v1'], $own['visa_employee']['folder'], $own['visa_employee']['doc']);
        $this->signIn('visa_head');
        $this->httpRequest('/staff/files/'.$own['visa_employee']['file'].'?lang=ar')->assertOk()->assertSee('ملف فيزا');
        $this->signIn('res_employee');
        $this->database->table('users')->where('id', $this->accounts['res_employee']['id'])->update(['status' => 'suspended']);
        $this->httpRequest('/staff/files/'.$own['res_employee']['file'].'?lang=ar')->assertRedirect();
        $this->httpRequest('/staff/files/'.$own['res_employee']['file'].'/versions/'.$own['res_employee']['v1'].'?lang=ar')->assertRedirect();
        $this->assertSame([$this->staff['department'], $this->ids['reservations']], [
            (int) $this->database->table('department_files')->where('id', $own['visa_employee']['file'])->value('department_id'),
            (int) $this->database->table('department_files')->where('id', $own['res_employee']['file'])->value('department_id')]);
    }

    public function test_hr_officer_versions_and_edits_own_files_while_other_heads_and_the_owner_only_read(): void
    {
        $this->editorOn();
        app(Departments::class)->activateForOwner($this->session, $this->ids['hr'], ['reason' => 'تفعيل قسم الموارد']);

        // The HR officer uploads, adds a version, creates a blank sheet and saves it through the editor, all as their own.
        $this->signIn('hr');
        $this->assertMatchesRegularExpression('~<li class="menu-item active"><a class="menu-link" href="'.preg_quote(route('staff.department-files.index', ['lang' => 'en']), '~').'" title="Administrative files"\s+aria-current="page"~',
            (string) $this->httpRequest('/staff/files?lang=en')->assertOk()->getContent());
        $folder = $this->folder('سياسات الموارد');
        $file = $this->upload($folder, 'لائحة الإجازات');
        $this->httpRequest("/staff/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf('leave-2.pdf', 'two')])->assertStatus(303);
        $this->httpRequest('/staff/files/blank', ['folder_id' => (string) $folder, 'title' => 'نموذج تقييم', 'kind' => 'xlsx', 'lang' => 'ar'])->assertStatus(303);
        $doc = (int) $this->database->table('department_files')->where('title', 'نموذج تقييم')->value('id');
        app(DepartmentFileScans::class)->run(10);
        $this->assertSame([[1, 'upload', 'available', false], [2, 'upload', 'available', false]], $this->versionRows($file));
        $this->httpRequest("/staff/files/$doc?lang=ar")->assertOk()->assertDontSee(__('department_files.read_only'))
            ->assertSee(route('staff.department-files.edit', ['id' => $doc, 'lang' => 'ar']), false);
        $this->httpRequest("/staff/files/$doc/edit?lang=ar")->assertOk();
        $edit = $this->activeSession($doc);
        $this->fetchDocument($this->documentUrl($edit), $this->headerToken('AuthorizationJwt', ['url' => $this->documentUrl($edit)]))->assertOk();
        Http::fake([self::SERVER.'/*' => Http::response($this->edited(DepartmentFileIntake::XLSX, 'hr edit'), 200)]);
        $this->serverCallback($edit, ['status' => 2, 'url' => self::SERVER.'/cache/hr.xlsx'])->assertOk()->assertExactJson(['error' => 0]);
        $this->assertSame([[1, 'blank', 'available', false], [2, 'onlyoffice', 'pending_scan', false]], $this->versionRows($doc));
        $this->assertSame(['hr', 'hr'], $this->database->table('department_files')->whereIn('id', [$file, $doc])->orderBy('id')->pluck('creator_role_key')->all());
        $v1 = $this->versionId($file, 1);

        // Heads of other departments reach nothing of HR; the Owner reads it under HR with its creator and changes nothing.
        foreach (['head', 'visa_head'] as $reader) {
            $this->signIn($reader);
            $this->httpRequest('/staff/files?lang=ar')->assertOk()->assertDontSee('لائحة الإجازات');
            $this->assertCrossDepartmentDenied($file, $v1, $folder, $doc);
        }
        $this->signIn('owner');
        $this->httpRequest('/owner/department-files?lang=ar&department='.$this->ids['hr'])->assertOk()->assertSee('لائحة الإجازات')->assertSee('نموذج تقييم')
            ->assertSee('عضو hr@example.test')->assertDontSee('action="'.route('staff.department-files.store').'"', false);
        $this->httpRequest('/owner/department-files?lang=ar&department='.$this->ids['finance'])->assertOk()->assertDontSee('لائحة الإجازات');
        $this->httpRequest("/owner/department-files/$file?lang=ar")->assertOk()->assertSee('عضو hr@example.test')
            ->assertDontSee('action="'.route('staff.department-files.versions.store', ['id' => $file]).'"', false);
        $this->httpRequest("/owner/department-files/$file/versions/$v1?lang=ar")->assertOk();
        $this->httpRequest("/staff/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf()])->assertRedirect();
        $this->httpRequest("/staff/files/$doc/edit?lang=ar")->assertRedirect();
        $this->assertSame([2, 2], [$this->database->table('department_file_versions')->where('department_file_id', $file)->count(),
            $this->database->table('department_file_versions')->where('department_file_id', $doc)->count()]);
        $this->assertSame(1, $this->database->table('department_file_edit_sessions')->where('department_file_id', $doc)->count());
    }

    public function test_earlier_finance_addresses_redirect_to_the_shared_files_and_finance_only_spaces_stay_finance_only(): void
    {
        $this->signIn('ahmad');
        $location = $this->httpRequest('/staff/finance/files?lang=en&folder=12')->assertStatus(308)->headers->get('Location');
        $this->assertIsString($location);
        [$destination, $query] = array_pad(explode('?', $location, 2), 2, '');
        $this->assertSame(url('/staff/files'), $destination);
        parse_str($query, $parameters);
        $this->assertEquals(['lang' => 'en', 'folder' => '12'], $parameters);
        $this->httpRequest('/staff/finance/files/7/versions/9?lang=ar')->assertStatus(308)->assertHeader('Location', url('/staff/files/7/versions/9').'?lang=ar');
        $this->httpRequest('/staff/finance/files/folders', ['name' => 'قديم', 'lang' => 'ar'])->assertStatus(308)->assertHeader('Location', url('/staff/files/folders'));
        $this->assertSame(0, $this->database->table('department_file_folders')->count(), 'The legacy address itself writes nothing.');
        $folder = $this->folder('عبر العنوان الجديد');
        $file = $this->upload($folder, 'كشف قديم');
        $this->httpRequest("/staff/finance/files/$file?lang=ar")->assertStatus(308)->assertHeader('Location', url("/staff/files/$file").'?lang=ar');
        $this->httpRequest("/staff/files/$file?lang=ar")->assertOk()->assertSee('كشف قديم');
        $this->httpRequest('/staff/finance/inbox?lang=ar')->assertOk();
        $this->httpRequest('/staff/finance/reports?lang=ar')->assertOk();

        // The legacy address grants nothing either: another department is redirected and then scoped as usual.
        $this->signIn('visa_employee');
        $this->httpRequest("/staff/finance/files/$file?lang=ar")->assertStatus(308);
        $this->httpRequest("/staff/files/$file?lang=ar")->assertNotFound();
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee(route('staff.finance-inbox.index', ['lang' => 'ar']), false)
            ->assertDontSee(route('staff.finance-reports.index', ['lang' => 'ar']), false);
        $this->assertGreaterThanOrEqual(403, $this->httpRequest('/staff/finance/inbox?lang=ar')->getStatusCode());
        $this->assertGreaterThanOrEqual(403, $this->httpRequest('/staff/finance/reports?lang=ar')->getStatusCode());
    }

    /** The signed-in staff account reaches none of a file outside its scope: list folder, detail, download, upload target, new version or editor. */
    private function assertCrossDepartmentDenied(int $file, int $version, int $folder, ?int $document = null): void
    {
        $count = $this->database->table('department_file_versions')->where('department_file_id', $file)->count();
        $this->httpRequest("/staff/files?lang=ar&folder=$folder")->assertNotFound();
        $this->httpRequest("/staff/files/$file?lang=ar")->assertNotFound();
        $this->httpRequest("/staff/files/$file/versions/$version?lang=ar")->assertNotFound();
        $this->httpRequest('/staff/files', ['folder_id' => (string) $folder, 'title' => 'دخيل', 'lang' => 'ar', 'file' => $this->pdf()])->assertStatus(303)->assertSessionHasErrors('folder_id');
        $this->assertGreaterThanOrEqual(400, $this->httpRequest("/staff/files/$file/versions", ['lang' => 'ar', 'file' => $this->pdf()])->getStatusCode());
        $this->assertContains($this->httpRequest('/staff/files/'.($document ?? $file).'/edit?lang=ar')->getStatusCode(), [403, 404]);
        $this->assertSame($count, $this->database->table('department_file_versions')->where('department_file_id', $file)->count());
        $this->assertSame(0, $this->database->table('department_files')->where('title', 'دخيل')->count());
    }

    public function test_onlyoffice_session_document_and_callback_are_signed_scoped_and_save_once(): void
    {
        $this->editorOn();
        $this->signIn('ahmad');
        $folder = $this->folder('مستندات');
        $this->httpRequest('/staff/files/blank', ['folder_id' => (string) $folder, 'title' => 'ميزانية', 'kind' => 'xlsx', 'lang' => 'ar'])->assertStatus(303);
        $file = (int) $this->database->table('department_files')->where('title', 'ميزانية')->value('id');
        $this->httpRequest("/staff/files/$file/edit?lang=ar")->assertForbidden();
        app(DepartmentFileScans::class)->run(10);
        $page = $this->httpRequest("/staff/files/$file/edit?lang=ar")->assertOk()->assertSee(self::SERVER.'/web-apps/apps/api/documents/api.js', false);
        $this->httpRequest("/staff/files/$file/edit?lang=ar")->assertOk();
        $this->assertSame(1, $this->database->table('department_file_edit_sessions')->where('department_file_id', $file)->count(), 'Reopening joins the active session.');
        $edit = $this->database->table('department_file_edit_sessions')->where('department_file_id', $file)->first();
        $this->assertStringContainsString(OnlyOfficeEditor::KEY_PREFIX.$edit->document_key, $page->getContent(), 'The key handed to the shared server is namespaced.');
        $this->assertStringNotContainsString(self::SECRET, $page->getContent());

        $document = $this->documentUrl($edit);
        $callback = URL::temporarySignedRoute('department-files.onlyoffice.callback', now()->addMinutes(10), ['session' => $edit->id]);
        $bearer = $this->headerToken('Authorization', ['url' => $document]);
        $this->fetchDocument($document, [])->assertNotFound();
        $this->fetchDocument(route('department-files.onlyoffice.document', ['session' => $edit->id]), $bearer)->assertForbidden();
        $this->fetchDocument($document, $bearer)->assertOk();
        $this->postJson($callback, ['key' => OnlyOfficeEditor::KEY_PREFIX.$edit->document_key, 'status' => 2, 'url' => self::SERVER.'/cache/out.xlsx'])->assertForbidden()->assertJson(['error' => 1]);
        $this->postJson($callback, ['token' => OnlyOfficeJwt::encode(['key' => OnlyOfficeEditor::KEY_PREFIX.str_repeat('0', 40), 'status' => 2, 'url' => self::SERVER.'/x'], self::SECRET)])->assertForbidden();
        $this->postJson($callback, ['token' => OnlyOfficeJwt::encode(['key' => $edit->document_key, 'status' => 2, 'url' => self::SERVER.'/x'], self::SECRET)])
            ->assertForbidden()->assertJson(['error' => 1]);

        // The other employee cannot open Ahmad's editor; the head neither.
        foreach (['sara', 'head'] as $account) {
            $this->signIn($account);
            $this->assertContains($this->httpRequest("/staff/files/$file/edit?lang=ar")->getStatusCode(), [403, 404]);
        }
        $this->assertSame(1, $this->database->table('department_file_edit_sessions')->count());

        Http::fake([self::SERVER.'/*' => Http::response($this->edited(DepartmentFileIntake::XLSX, 'edit one'), 200), '*' => Http::response('nope', 500)]);
        $save = ['token' => OnlyOfficeJwt::encode(['key' => OnlyOfficeEditor::KEY_PREFIX.$edit->document_key, 'status' => 2, 'url' => self::SERVER.'/cache/out.xlsx'], self::SECRET)];
        $this->postJson($callback, $save)->assertOk()->assertExactJson(['error' => 0]);
        $this->postJson($callback, $save)->assertOk()->assertExactJson(['error' => 0]);
        $this->assertSame([[1, 'blank', 'available', false], [2, 'onlyoffice', 'pending_scan', false]], $this->versionRows($file), 'One version per session, waiting for its scan by default.');
        $this->assertSame((int) $edit->id, (int) $this->database->table('department_file_versions')->where('department_file_id', $file)->where('version_number', 2)->value('edit_session_id'));
        $this->assertSame('saved', $this->database->table('department_file_edit_sessions')->where('id', $edit->id)->value('state'));

        // A new session whose callback names another host is refused without a version, and the refusal is never answered 0.
        app(DepartmentFileScans::class)->run(10);
        $this->signIn('ahmad');
        $this->httpRequest("/staff/files/$file/edit?lang=ar")->assertOk();
        $second = $this->activeSession($file);
        $this->serverCallback($second, ['status' => 2, 'url' => 'https://evil.example.test/out.xlsx'])->assertStatus(500)->assertExactJson(['error' => 1]);
        $this->assertSame(['failed', 'editor_result_refused'], [(string) $this->database->table('department_file_edit_sessions')->where('id', $second->id)->value('state'),
            (string) $this->database->table('department_file_edit_sessions')->where('id', $second->id)->value('safe_error_code')]);
        $this->assertSame(2, $this->database->table('department_file_versions')->where('department_file_id', $file)->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'department_file.editor_save_failed')->where('subject_id', $file)->count());
        $this->httpRequest("/staff/files/$file?lang=ar")->assertOk()->assertSee(__('department_files.editor_failures.editor_result_refused'));
    }

    public function test_onlyoffice_header_conventions_retryable_fetches_and_stale_saves(): void
    {
        $this->editorOn();
        $this->signIn('ahmad');
        $folder = $this->folder('تقارير');
        $this->httpRequest('/staff/files/blank', ['folder_id' => (string) $folder, 'title' => 'محضر', 'kind' => 'docx', 'lang' => 'ar'])->assertStatus(303);
        $file = (int) $this->database->table('department_files')->where('title', 'محضر')->value('id');
        app(DepartmentFileScans::class)->run(10);
        $this->httpRequest("/staff/files/$file/edit?lang=ar")->assertOk();
        $edit = $this->activeSession($file);
        $document = $this->documentUrl($edit);

        // The source fetch needs a valid token in either header; one that names another session's document is refused.
        $this->fetchDocument($document, $this->headerToken('AuthorizationJwt', ['url' => $document]))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->fetchDocument($document, $this->headerToken('AuthorizationJwt', ['url' => $document], ''))->assertOk();
        $this->fetchDocument($document, $this->headerToken('Authorization', ['url' => $document]))->assertOk();
        $this->fetchDocument($document, $this->headerToken('AuthorizationJwt', []))->assertOk();
        $this->fetchDocument($document, ['Authorization' => 'Basic '.base64_encode('proxy:secret')])->assertNotFound();
        $this->fetchDocument($document, $this->headerToken('AuthorizationJwt', ['url' => route('department-files.onlyoffice.document', ['session' => $edit->id + 1])]))->assertNotFound();
        $this->fetchDocument($document, ['AuthorizationJwt' => 'Bearer '.OnlyOfficeJwt::encode(['payload' => ['url' => $document]], str_repeat('w', 48))])->assertNotFound();

        // Header-only callbacks: the plain body is trusted only through the verified header payload.
        $signed = fn (int $status, array $extra = []): array => $this->headerToken('AuthorizationJwt', ['key' => OnlyOfficeEditor::KEY_PREFIX.$edit->document_key, 'status' => $status] + $extra);
        $this->serverCallback($edit, ['status' => 1], $signed(1))->assertOk()->assertExactJson(['error' => 0]);
        $this->serverCallback($edit, ['status' => 4], $signed(1))->assertOk();
        $this->assertSame('active', $this->database->table('department_file_edit_sessions')->where('id', $edit->id)->value('state'), 'The unsigned body status 4 is ignored; the signed status is 1.');
        $this->serverCallback($edit, ['status' => 7], $signed(7))->assertOk()->assertExactJson(['error' => 0]);
        $this->serverCallback($edit, ['status' => 6, 'url' => self::SERVER.'/cache/force.docx'], $signed(6, ['url' => self::SERVER.'/cache/force.docx']))->assertOk();
        $this->assertSame(['active', 1], [(string) $this->database->table('department_file_edit_sessions')->where('id', $edit->id)->value('state'),
            $this->database->table('department_file_versions')->where('department_file_id', $file)->count()], 'A force-save error or force save neither ends the session nor writes a version.');
        $this->serverCallback($edit, ['status' => 2], $this->headerToken('Authorization', ['key' => OnlyOfficeEditor::KEY_PREFIX.str_repeat('1', 40), 'status' => 2]))->assertForbidden();

        // A failed fetch is not acknowledged and keeps the session; the server's retry then stores exactly one version.
        Http::fake([self::SERVER.'/*' => fn () => array_shift($this->replies) ?? Http::response('no reply queued', 500), '*' => Http::response('nope', 500)]);
        $this->replies = [Http::response('busy', 503), Http::response($this->edited(DepartmentFileIntake::DOCX, 'retry'), 200)];
        $save = $signed(2, ['url' => self::SERVER.'/cache/out.docx']);
        $this->serverCallback($edit, ['status' => 2], $save)->assertStatus(500)->assertExactJson(['error' => 1]);
        $this->assertSame(['active', null, 1], [(string) $this->database->table('department_file_edit_sessions')->where('id', $edit->id)->value('state'),
            $this->database->table('department_file_edit_sessions')->where('id', $edit->id)->value('safe_error_code'), $this->database->table('department_file_versions')->where('department_file_id', $file)->count()]);
        $this->serverCallback($edit, ['status' => 2], $save)->assertOk()->assertExactJson(['error' => 0]);
        $this->serverCallback($edit, ['status' => 2], $save)->assertOk()->assertExactJson(['error' => 0]);
        $this->assertSame([[1, 'blank', 'available', false], [2, 'onlyoffice', 'pending_scan', false]], $this->versionRows($file));
        $this->assertTrue(Storage::disk(DepartmentFileIntake::DISK)->exists((string) $this->database->table('department_file_versions')->where('department_file_id', $file)->where('version_number', 1)->value('storage_key')), 'The earlier version keeps its bytes.');
        $this->httpRequest("/staff/files/$file/versions/".$this->versionId($file, 1).'?lang=ar')->assertOk();
        $this->httpRequest("/staff/files/$file/edit?lang=ar")->assertForbidden();
        $this->httpRequest("/staff/files/$file?lang=ar")->assertOk()->assertSee(__('department_files.editor_waiting'));

        // A save whose base is no longer the newest version is refused, so it never replaces the newer upload.
        app(DepartmentFileScans::class)->run(10);
        $this->httpRequest("/staff/files/$file/edit?lang=ar")->assertOk();
        $stale = $this->activeSession($file);
        $this->assertSame($this->versionId($file, 2), (int) $stale->base_version_id, 'The editor opens the newest version.');
        $this->httpRequest("/staff/files/$file/versions", ['lang' => 'ar', 'file' => $this->officeUpload(DepartmentFileIntake::DOCX, 'v3.docx', 'uploaded meanwhile')])->assertStatus(303);
        $this->replies = [Http::response($this->edited(DepartmentFileIntake::DOCX, 'stale'), 200)];
        $this->serverCallback($stale, ['status' => 2, 'url' => self::SERVER.'/cache/stale.docx'])->assertStatus(500)->assertExactJson(['error' => 1]);
        $this->assertSame(['failed', 'editor_conflict'], [(string) $this->database->table('department_file_edit_sessions')->where('id', $stale->id)->value('state'),
            (string) $this->database->table('department_file_edit_sessions')->where('id', $stale->id)->value('safe_error_code')]);
        $this->assertSame([[1, 'blank', 'available', false], [2, 'onlyoffice', 'available', false], [3, 'upload', 'pending_scan', false]], $this->versionRows($file));
        $this->serverCallback($stale, ['status' => 2, 'url' => self::SERVER.'/cache/stale.docx'])->assertStatus(500)->assertExactJson(['error' => 1]);
        $this->httpRequest("/staff/files/$file?lang=ar")->assertOk()->assertSee(__('department_files.editor_failures.editor_conflict'));

        // An expired session serves no document, and reopening replaces it instead of joining it.
        app(DepartmentFileScans::class)->run(10);
        $this->httpRequest("/staff/files/$file/edit?lang=ar")->assertOk();
        $old = $this->activeSession($file);
        $this->database->table('department_file_edit_sessions')->where('id', $old->id)->update(['opened_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 3 HOUR'), 'expires_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 HOUR')]);
        $this->fetchDocument($this->documentUrl($old), $this->headerToken('AuthorizationJwt', ['url' => $this->documentUrl($old)]))->assertNotFound();
        $this->httpRequest("/staff/files/$file/edit?lang=ar")->assertOk();
        $this->assertSame(['closed', 'replaced'], [(string) $this->database->table('department_file_edit_sessions')->where('id', $old->id)->value('state'),
            (string) $this->database->table('department_file_edit_sessions')->where('id', $old->id)->value('safe_error_code')]);

        // The opener moved out of Finance: the save is refused and not acknowledged.
        $fresh = $this->activeSession($file);
        $this->database->table('users')->where('id', $this->accounts['ahmad']['id'])->update(['current_department_id' => $this->staff['department']]);
        $this->replies = [Http::response($this->edited(DepartmentFileIntake::DOCX, 'after transfer'), 200)];
        $this->serverCallback($fresh, ['status' => 2, 'url' => self::SERVER.'/cache/late.docx'])->assertStatus(500)->assertExactJson(['error' => 1]);
        $this->assertSame('editor_save_not_authorized', (string) $this->database->table('department_file_edit_sessions')->where('id', $fresh->id)->value('safe_error_code'));
        $this->assertSame(3, $this->database->table('department_file_versions')->where('department_file_id', $file)->count());
        $this->assertEqualsCanonicalizing($this->database->table('department_file_versions')->pluck('storage_key')->all(), Storage::disk(DepartmentFileIntake::DISK)->allFiles(),
            'No staged bytes are left behind by refused or retried saves.');
    }

    public function test_staging_exception_opens_only_new_versions_as_unscanned_and_is_closed_by_default(): void
    {
        // Off Staging (the default local test host) the flag changes nothing: a new version stays behind the scan.
        config()->set('department_files.unscanned_staging', true);
        $this->signIn('ahmad');
        $folder = $this->folder('ملفات التجربة');
        $before = $this->upload($folder, 'قبل الاستثناء');
        $this->assertSame([[1, 'upload', 'pending_scan', false]], $this->versionRows($before));
        $this->httpRequest("/staff/files/$before/versions/".$this->versionId($before, 1).'?lang=ar')->assertNotFound();

        // On Staging with the exception: new uploads are usable, labelled unscanned; the earlier pending one stays closed.
        $this->staging = true;
        $this->signIn('ahmad');
        $this->httpRequest('/staff/files?lang=ar')->assertOk()->assertSee(__('department_files.unscanned_note'));
        $this->httpRequest("/staff/files/$before/versions/".$this->versionId($before, 1).'?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/files', ['folder_id' => (string) $folder, 'title' => 'بعد الاستثناء', 'lang' => 'ar', 'file' => $this->pdf('after.pdf', 'after')])
            ->assertStatus(303)->assertSessionHas('status', __('department_files.uploaded_unscanned'));
        $after = (int) $this->database->table('department_files')->where('title', 'بعد الاستثناء')->value('id');
        $v1 = $this->versionId($after, 1);
        $this->assertSame([[1, 'upload', 'pending_scan', true]], $this->versionRows($after), 'No scan verdict is written; only the unscanned marker.');
        $this->assertNull($this->database->table('department_file_versions')->where('id', $v1)->value('scanned_at'));
        $this->assertNull($this->database->table('department_files')->where('id', $after)->value('current_version_id'), 'The clean current version stays scanner-owned.');
        $download = $this->httpRequest("/staff/files/$after/versions/$v1?lang=ar")->assertOk()->assertHeader('X-Caesar-File-Scan', 'unscanned')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));
        $this->httpRequest("/staff/files/$after?lang=ar")->assertOk()->assertSee(__('department_files.states.unscanned'))->assertSee(__('department_files.unscanned_label'));
        $this->httpRequest("/staff/files/$after/versions", ['lang' => 'ar', 'file' => $this->pdf('after-2.pdf', 'after two')])->assertStatus(303);
        $v2 = $this->versionId($after, 2);
        // A version a scanner rejected is never served, even though it was stored unscanned; the earlier one stays.
        $this->database->table('department_file_versions')->where('id', $v2)->update(['scan_status' => 'rejected', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->httpRequest("/staff/files/$after/versions/$v2?lang=ar")->assertNotFound();
        $this->httpRequest("/staff/files/$after/versions/$v1?lang=ar")->assertOk();

        // Scope is unchanged: another employee gets nothing, the head and the Owner read it labelled unscanned.
        $this->signIn('sara');
        $this->httpRequest("/staff/files/$after?lang=ar")->assertNotFound();
        $this->httpRequest("/staff/files/$after/versions/$v1?lang=ar")->assertNotFound();
        $this->signIn('head');
        $this->httpRequest("/staff/files/$after/versions/$v1?lang=ar")->assertOk()->assertHeader('X-Caesar-File-Scan', 'unscanned');
        $this->httpRequest("/staff/files/$after/versions", ['lang' => 'ar', 'file' => $this->pdf()])->assertForbidden();
        $this->signIn('owner');
        $this->httpRequest('/owner/department-files?lang=ar&department='.$this->ids['finance'].'&creator='.$this->accounts['ahmad']['id'])->assertOk()
            ->assertSee('بعد الاستثناء')->assertSee(__('department_files.states.unscanned'));
        $this->httpRequest('/owner/department-files?lang=ar&creator='.$this->accounts['sara']['id'])->assertOk()->assertDontSee('بعد الاستثناء');
        $this->httpRequest("/owner/department-files/$after/versions/$v1?lang=ar")->assertOk()->assertHeader('X-Caesar-File-Scan', 'unscanned');
        $this->assertTrue((bool) json_decode((string) $this->database->table('audit_events')->where('event_type', 'department_file.downloaded')->where('subject_id', $after)
            ->orderByDesc('id')->value('after_json'), true)['unscanned']);

        // A blank document opens in the editor unscanned; the save on close becomes a new unscanned version and v1 stays.
        $this->editorOn();
        $this->signIn('ahmad');
        $this->httpRequest('/staff/files/blank', ['folder_id' => (string) $folder, 'title' => 'جدول تجريبي', 'kind' => 'xlsx', 'lang' => 'ar'])
            ->assertStatus(303)->assertSessionHas('status', __('department_files.blank_created_unscanned'));
        $sheet = (int) $this->database->table('department_files')->where('title', 'جدول تجريبي')->value('id');
        $this->httpRequest("/staff/files/$sheet/edit?lang=ar")->assertOk()->assertSee(__('department_files.editor_unscanned'));
        $edit = $this->activeSession($sheet);
        $document = $this->documentUrl($edit);
        $this->assertStringStartsWith('https://'.self::STAGE.'/integrations/onlyoffice/documents/', $document);
        $this->fetchDocument($document, $this->headerToken('AuthorizationJwt', ['url' => $document]))->assertOk();
        Http::fake([self::SERVER.'/*' => Http::response($this->edited(DepartmentFileIntake::XLSX, 'staging edit'), 200)]);
        $this->serverCallback($edit, ['status' => 2, 'url' => self::SERVER.'/cache/out.xlsx'], $this->headerToken('AuthorizationJwt',
            ['key' => OnlyOfficeEditor::KEY_PREFIX.$edit->document_key, 'status' => 2, 'url' => self::SERVER.'/cache/out.xlsx']))->assertOk()->assertExactJson(['error' => 0]);
        $this->assertSame([[1, 'blank', 'pending_scan', true], [2, 'onlyoffice', 'pending_scan', true]], $this->versionRows($sheet));
        $this->httpRequest("/staff/files/$sheet/versions/".$this->versionId($sheet, 1).'?lang=ar')->assertOk()->assertHeader('X-Caesar-File-Scan', 'unscanned');
        $this->httpRequest("/staff/files/$sheet/edit?lang=ar")->assertOk();
        $this->assertSame($this->versionId($sheet, 2), (int) $this->activeSession($sheet)->base_version_id, 'The next edit starts from the saved version.');

        // Switching the exception off closes every unscanned version again; a later real verdict still decides them.
        config()->set('department_files.unscanned_staging', false);
        $this->httpRequest("/staff/files/$after/versions/$v1?lang=ar")->assertNotFound();
        $this->httpRequest("/staff/files/$sheet/edit?lang=ar")->assertForbidden();
        $this->httpRequest("/staff/files/$sheet?lang=ar")->assertOk()->assertSee(__('department_files.states.pending_scan'))->assertDontSee(__('department_files.states.unscanned'));
        $this->assertSame(['available' => 4, 'rejected' => 0, 'pending' => 0], app(DepartmentFileScans::class)->run(10));
        $this->assertSame($v1, (int) $this->database->table('department_files')->where('id', $after)->value('current_version_id'));
        $clean = $this->httpRequest("/staff/files/$after/versions/$v1?lang=ar")->assertOk();
        $this->assertNull($clean->headers->get('X-Caesar-File-Scan'), 'A scanned version is no longer labelled unscanned.');
        $this->assertTrue($this->database->table('department_file_versions')->where('id', $v1)->whereNotNull('unscanned_at')->exists(), 'The history of the unscanned period stays.');
    }
}
