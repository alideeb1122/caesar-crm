<?php

namespace Tests\Feature;

use App\DepartmentFiles\DepartmentFileIntake;
use App\DepartmentFiles\DepartmentFileScanner;
use App\DepartmentFiles\DepartmentFileScans;
use App\DepartmentFiles\OnlyOfficeEditor;
use App\DepartmentFiles\OnlyOfficeJwt;
use App\Finance\FinanceDailyReportTemplates;
use App\Finance\FinanceDailyReportWorkbook;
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
use RuntimeException;
use Tests\Support\StaffSetupTestCase;
use Tests\Support\SyntheticFinanceWorkbook as Book;
use ZipArchive;

/**
 * FIN-DAILY-REPORT over real HTTP and MariaDB with synthetic workbooks only, a synthetic scanner and a faked ONLYOFFICE
 * Document Server: private template provisioning, one shared report per business date (repeated start keeps the same file),
 * co-editing by the Finance group through the existing editor and save path, figures frozen per persisted save (repeated and
 * stale callbacks add nothing), same-currency comparison with the day before, blanks for errors and unapproved templates, the
 * Owner's read-only section, viewer and download, and refusal for every other account. No real file, server or mail is used.
 */
class FinanceDailyReportHttpTest extends StaffSetupTestCase
{
    private const SECRET = 'a-synthetic-onlyoffice-secret-for-tests-only-1234';

    private const SERVER = 'https://docs.example.test';

    private const TABLES = ['finance_daily_report_metrics', 'finance_daily_reports', 'finance_daily_report_templates',
        'department_file_edit_sessions', 'department_file_versions', 'department_files', 'department_file_folders'];

    private array $accounts = [];

    private ?string $signedIn = null;

    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is required for office files.');
        }
        Storage::fake(DepartmentFileIntake::DISK);
        $this->app->instance(DepartmentFileScanner::class, new class implements DepartmentFileScanner
        {
            public function scan(string $path): ?string
            {
                return 'clean';
            }
        });
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->accounts['visa_head'] = ['id' => $this->staff['id'], 'account_code' => $this->staff['account_code']];
        $this->accounts['visa_employee'] = $this->member('employee', 'visa-employee@example.test', $this->staff['department']);
        $finance = app(Departments::class)->createForOwner($this->session, ['code' => 'FINANCE', 'name_ar' => 'المالية', 'name_en' => 'Finance', 'display_order' => 5]);
        $this->accounts['head'] = $this->member('department_head', 'finance-head@example.test', $finance);
        app(Departments::class)->activateForOwner($this->session, $finance, ['reason' => 'تفعيل قسم المالية']);
        $this->accounts['ahmad'] = $this->member('employee', 'ahmad@example.test', $finance);
        $this->accounts['sara'] = $this->member('employee', 'sara@example.test', $finance);
        $hr = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'الموارد', 'name_en' => 'HR', 'display_order' => 6]);
        $this->accounts['hr'] = $this->member('hr', 'hr@example.test', $hr);
        app(Departments::class)->activateForOwner($this->session, $hr, ['reason' => 'تفعيل قسم الموارد']);
        // Provisioning advances the shared fixture clock. Set both the application and MariaDB clocks afterwards.
        $this->clock((new \DateTimeImmutable('2026-12-05T09:00:00Z'))->getTimestamp());
        config()->set('department_files.onlyoffice', ['enabled' => true, 'server_url' => self::SERVER, 'jwt_secret' => self::SECRET, 'session_minutes' => 60, 'source_minutes' => 10]);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->statement('SET FOREIGN_KEY_CHECKS = 0');
            foreach (self::TABLES as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->statement('SET FOREIGN_KEY_CHECKS = 1');
            $this->database->table('audit_events')->where('event_type', 'like', 'department_file.%')->orWhere('event_type', 'like', 'finance_daily_report.%')->delete();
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
            $this->httpRequest('/login')->assertOk();
            $this->httpRequest('/login', ['account_code' => $this->credentials['account_code'], 'password' => $this->password, 'remember' => '0'])
                ->assertRedirect(route('owner.home', ['lang' => 'ar']));

            return;
        }
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->accounts[$account]['account_code'], 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function provision(bool $approve, array $names = []): int
    {
        $path = $this->temporary[] = Book::path(Book::cells('0', '0', '0', '0', '0'), $names + Book::contractNames());

        return app(FinanceDailyReportTemplates::class)->provision($path, 'approved-template.xlsx', $approve)['id'];
    }

    private function start(string $date): TestResponse
    {
        return $this->httpRequest('/staff/finance/daily-report', ['date' => $date, 'lang' => 'ar']);
    }

    private function report(string $date): object
    {
        return $this->database->table('finance_daily_reports')->where('business_date', $date)->sole();
    }

    private function activeSession(int $file): object
    {
        return $this->database->table('department_file_edit_sessions')->where('department_file_id', $file)->where('state', 'active')->sole();
    }

    /** One signed status-2 save of $edit whose edited bytes the faked Document Server returns. */
    private function save(object $edit, string $bytes): TestResponse
    {
        $downloadUrl = self::SERVER.'/cache/'.$edit->id.'.xlsx';
        Http::fake([$downloadUrl => fn () => Http::response($bytes, 200)]);
        $url = URL::temporarySignedRoute('department-files.onlyoffice.callback', now()->addMinutes(10), ['session' => $edit->id]);
        $this->flushHeaders();

        return $this->postJson($url, ['token' => OnlyOfficeJwt::encode(['key' => OnlyOfficeEditor::KEY_PREFIX.$edit->document_key, 'status' => 2,
            'url' => $downloadUrl], self::SECRET)]);
    }

    /** Opens the date's report as $account, saves $bytes through the editor callback and scans the new version. */
    private function editAndSave(string $account, string $date, string $bytes): void
    {
        $this->signIn($account);
        $this->start($date)->assertRedirect(route('staff.finance-daily-report.edit', ['date' => $date, 'lang' => 'ar']));
        app(DepartmentFileScans::class)->run(20);
        $this->httpRequest("/staff/finance/daily-report/$date/edit?lang=ar")->assertOk();
        $this->save($this->activeSession((int) $this->report($date)->department_file_id), $bytes)->assertOk()->assertExactJson(['error' => 0]);
        app(DepartmentFileScans::class)->run(20);
    }

    private function versions(string $date): array
    {
        return $this->database->table('department_file_versions')->where('department_file_id', $this->report($date)->department_file_id)
            ->orderBy('version_number')->pluck('source')->all();
    }

    public function test_one_shared_report_per_date_through_the_existing_editor_and_hidden_from_administrative_files(): void
    {
        $this->signIn('ahmad');
        $this->start('2026-12-05')->assertStatus(303)->assertSessionHasErrors('date');
        $this->assertSame(0, $this->database->table('finance_daily_reports')->count(), 'Nothing starts without a provisioned template.');
        $this->provision(false);
        $this->start('2026-12-06')->assertSessionHasErrors('date');
        $this->start('2026-12-05')->assertRedirect(route('staff.finance-daily-report.edit', ['date' => '2026-12-05', 'lang' => 'ar']));
        $this->start('2026-12-05')->assertRedirect(route('staff.finance-daily-report.edit', ['date' => '2026-12-05', 'lang' => 'ar']));
        $report = $this->report('2026-12-05');
        $this->assertSame(1, $this->database->table('department_files')->count(), 'A repeated start keeps the same workbook.');
        $this->assertSame(['blank'], $this->versions('2026-12-05'));
        // The template copy waits for the scan like any administrative version; the editor says so instead of opening it.
        $this->httpRequest('/staff/finance/daily-report/2026-12-05/edit?lang=ar')->assertStatus(409);
        app(DepartmentFileScans::class)->run(10);
        $this->httpRequest('/staff/finance/daily-report/2026-12-05/edit?lang=ar')->assertOk()->assertSee(self::SERVER.'/web-apps/apps/api/documents/api.js', false);
        $first = $this->activeSession((int) $report->department_file_id);

        // Another Finance member joins the same editor session (one key, co-editing), never replacing it.
        $this->signIn('sara');
        $page = $this->httpRequest('/staff/finance/daily-report/2026-12-05/edit?lang=ar')->assertOk();
        $this->assertSame(1, $this->database->table('department_file_edit_sessions')->count());
        $this->assertStringContainsString(OnlyOfficeEditor::KEY_PREFIX.$first->document_key, (string) $page->getContent());
        $this->assertSame('active', $this->database->table('department_file_edit_sessions')->where('id', $first->id)->value('state'));

        // The workbook and its folder never appear on the administrative file screens, nor open through them.
        foreach (['ahmad', 'head'] as $account) {
            $this->signIn($account);
            $this->httpRequest('/staff/files?lang=ar')->assertOk()->assertDontSee('finance-daily-report-')->assertDontSee(trans('finance_daily.file_title', ['date' => '2026-12-05'], 'ar'));
            $this->httpRequest('/staff/files/'.$report->department_file_id.'?lang=ar')->assertNotFound();
            $this->assertContains($this->httpRequest('/staff/files/'.$report->department_file_id.'/edit?lang=ar')->getStatusCode(), [403, 404]);
        }
        $folder = (int) $this->database->table('department_files')->where('id', $report->department_file_id)->value('folder_id');
        $this->signIn('ahmad');
        $this->httpRequest('/staff/files', ['folder_id' => (string) $folder, 'title' => 'دخيل', 'lang' => 'ar', 'file' => UploadedFile::fake()->createWithContent('x.pdf', "%PDF-1.4\n%%EOF\n")])
            ->assertSessionHasErrors('folder_id');
        $this->signIn('owner');
        $this->httpRequest('/owner/department-files?lang=ar')->assertOk()->assertDontSee(trans('finance_daily.file_title', ['date' => '2026-12-05'], 'ar'));
        $this->httpRequest('/owner/department-files/'.$report->department_file_id.'?lang=ar')->assertNotFound();

        // A save is the existing one-version-per-session save; a repeated callback adds nothing.
        $bytes = Book::bytes(Book::cells(), Book::contractNames());
        $this->save($first, $bytes)->assertOk()->assertExactJson(['error' => 0]);
        $this->save($first, $bytes)->assertOk()->assertExactJson(['error' => 0]);
        $this->assertSame(['blank', 'onlyoffice'], $this->versions('2026-12-05'));
        $this->assertSame($this->accounts['ahmad']['id'], (int) $this->database->table('department_file_versions')->where('edit_session_id', $first->id)->value('created_by_user_id'));
    }

    public function test_figures_are_frozen_per_save_compared_in_the_same_currency_and_blank_when_untrustworthy(): void
    {
        $this->provision(true);
        // Yesterday: a normal save. Today: cash USD has #REF!, bank local has no cached result.
        $this->editAndSave('ahmad', '2026-12-04', Book::bytes(Book::cells('1400.00', '2500000', '9000', '120000000', '600'), Book::contractNames()));
        $today = Book::cells('1500.25', '2750000', '9800.5', '125000000', '640.75');
        $today[Book::SUMMARY]['E6'] = ['f' => "' ARGO'!E48", 't' => 'e', 'v' => '#REF!'];
        $today[Book::SUMMARY]['H19'] = ['f' => 'H20+H21'];
        $this->editAndSave('sara', '2026-12-05', Book::bytes($today, Book::contractNames()));

        $this->signIn('head');
        $home = $this->httpRequest('/staff?lang=ar')->assertOk();
        $home->assertDontSee(__('staff.ready_title'))->assertSee('data-finance-daily-today="saved"', false)->assertSee('data-finance-inbox-summary', false);
        $home->assertSee('data-finance-daily-figure-state="formula_error"', false)->assertSee('data-finance-daily-figure-state="missing_cache"', false);
        $home->assertSee('2,750,000.00')->assertSee('data-finance-daily-difference>+250000.00<', false)->assertSee('data-finance-daily-difference>+40.75<', false);
        $this->assertSame(2, $this->database->table('finance_daily_report_metrics')->count(), 'One frozen read per saved version.');
        $this->httpRequest('/staff?lang=ar')->assertOk();
        $this->httpRequest('/staff/finance/daily-report?lang=ar')->assertOk()->assertSee('data-finance-daily-row="2026-12-04"', false);
        $this->assertSame(2, $this->database->table('finance_daily_report_metrics')->count(), 'Later reads use the frozen figures.');

        // A stale-cache save of today is a new version with its own frozen outcome; nothing earlier is recalculated.
        $this->editAndSave('ahmad', '2026-12-05', Book::bytes(Book::cells(), Book::contractNames(), ['fullCalcOnLoad' => true]));
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee('data-finance-daily-state="unavailable"', false)->assertSee(__('finance_daily.reasons.stale_cache'));
        $this->assertSame(['values', 'values', 'unavailable'], $this->database->table('finance_daily_report_metrics')->orderBy('id')->pluck('outcome')->all());
        $this->assertSame(['blank', 'onlyoffice', 'onlyoffice'], $this->versions('2026-12-05'), 'Every save is kept as its own version.');

        // A copy that no longer matches its hash is a read failure this time only, never a frozen figure.
        $version = $this->database->table('department_file_versions')->where('department_file_id', $this->report('2026-12-04')->department_file_id)->where('version_number', 2)->first();
        $this->database->table('finance_daily_report_metrics')->where('department_file_version_id', $version->id)->delete();
        Storage::disk(DepartmentFileIntake::DISK)->put($version->storage_key, 'tampered');
        $this->editAndSave('sara', '2026-12-05', Book::bytes(Book::cells(), Book::contractNames()));
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee(__('finance_daily.previous_blank', ['date' => '2026-12-04']), false)
            ->assertDontSee('data-finance-daily-difference', false);
        $this->assertSame(0, $this->database->table('finance_daily_report_metrics')->where('department_file_version_id', $version->id)->count());
    }

    public function test_an_unapproved_template_shows_no_figure_and_no_yesterday_shows_a_clear_blank(): void
    {
        $this->provision(false);
        $this->editAndSave('ahmad', '2026-12-05', Book::bytes(Book::cells(), Book::contractNames()));
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee('data-finance-daily-state="not_approved"', false)->assertDontSee('1,500.25');
        $this->assertSame(0, $this->database->table('finance_daily_report_metrics')->count());

        // Reports started after an approved template carry figures; there is no report for the day before.
        $this->provision(true);
        $this->editAndSave('ahmad', '2026-12-03', Book::bytes(Book::cells(), Book::contractNames()));
        $this->database->table('finance_daily_reports')->where('business_date', '2026-12-05')->update(['business_date' => '2026-12-01']);
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee('1,500.25')->assertSee(__('finance_daily.no_previous', ['date' => '2026-12-02']), false)
            ->assertSee(__('finance_daily.headline_not_today'));
    }

    public function test_the_owner_reads_only_and_every_other_account_is_refused(): void
    {
        $this->provision(true);
        $this->editAndSave('ahmad', '2026-12-05', Book::bytes(Book::cells(), Book::contractNames()));
        $this->signIn('ahmad');
        $this->start('2026-12-04')->assertStatus(303);

        foreach (['visa_employee', 'visa_head', 'hr'] as $account) {
            $this->signIn($account);
            $this->httpRequest('/staff/finance/daily-report?lang=ar')->assertForbidden();
            $this->assertSame(403, $this->start('2026-12-03')->getStatusCode());
            $this->assertContains($this->httpRequest('/staff/finance/daily-report/2026-12-05/edit?lang=ar')->getStatusCode(), [403, 404]);
            $this->httpRequest('/staff/finance/daily-report/2026-12-05/download?lang=ar')->assertNotFound();
            $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee('data-finance-daily', false);
        }
        $this->assertSame(0, $this->database->table('finance_daily_reports')->where('business_date', '2026-12-03')->count());

        $this->signIn('owner');
        $page = $this->httpRequest('/owner/finance-reports?lang=ar')->assertOk()->assertSee('data-owner-finance-daily', false)->assertSee('1,500.25');
        $page->assertSee(route('owner.finance-reports.daily.view', ['date' => '2026-12-05', 'lang' => 'ar']), false)
            ->assertDontSee(route('owner.finance-reports.daily.view', ['date' => '2026-12-04', 'lang' => 'ar']), false);
        $view = $this->httpRequest('/owner/finance-reports/daily/2026-12-05/view?lang=ar')->assertOk();
        preg_match('/new DocsAPI\.DocEditor\(\'finance-daily-viewer\', (\{.*\})\);/', (string) $view->getContent(), $match);
        $config = json_decode($match[1] ?? 'null', true);
        $this->assertSame(['view', false], [$config['editorConfig']['mode'], $config['document']['permissions']['edit']]);
        $this->assertArrayNotHasKey('callbackUrl', $config['editorConfig'], 'Nothing the Owner does can be saved.');
        $signed = OnlyOfficeJwt::decode($config['token'], self::SECRET);
        $this->assertSame(['view', false], [$signed['editorConfig']['mode'], $signed['document']['permissions']['edit']], 'The view mode is signed.');
        $this->flushHeaders();
        $this->get($config['document']['url'])->assertNotFound();
        $this->withHeaders(['AuthorizationJwt' => 'Bearer '.OnlyOfficeJwt::encode(['payload' => ['url' => $config['document']['url']]], self::SECRET)])
            ->get($config['document']['url'])->assertOk();
        $this->flushHeaders();
        $this->httpRequest('/owner/finance-reports/daily/2026-12-05/download?lang=ar')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->httpRequest('/owner/finance-reports/daily/2026-12-04/download?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/finance/daily-report/2026-12-05/edit?lang=ar')->assertRedirect();
        $this->assertSame(0, $this->database->table('department_file_edit_sessions')->where('state', 'active')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'finance_daily_report.viewed')->count());
        $this->assertSame(1, $this->database->table('department_file_versions')->where('source', 'onlyoffice')->count());
    }

    public function test_provisioning_refuses_unsafe_or_incomplete_templates_and_stores_nothing(): void
    {
        $templates = app(FinanceDailyReportTemplates::class);
        $refused = function (array $names, array $options, bool $approve) use ($templates): void {
            $path = $this->temporary[] = Book::path(Book::cells(), $names, $options);
            try {
                $templates->provision($path, 'template.xlsx', $approve);
                $this->fail('The template should have been refused.');
            } catch (RuntimeException) {
            }
        };
        $refused(Book::contractNames(), ['extra' => ['xl/externalLinks/externalLink1.xml' => '<externalLink/>']], false);
        $refused(['CRM_CASH_USD' => "'".Book::SUMMARY."'!\$E\$6"], [], true);
        $refused(array_replace(Book::contractNames(), ['CRM_BANK_LOCAL' => '#REF!']), [], true);
        $this->assertSame(0, $this->database->table('finance_daily_report_templates')->count());
        $this->assertSame([], Storage::disk(DepartmentFileIntake::DISK)->allFiles());

        $approved = $templates->provision($this->temporary[] = Book::path(Book::cells(), Book::contractNames()), 'template.xlsx', true);
        $this->assertSame(['sheet' => Book::SUMMARY, 'cell' => 'C60'], $approved['cells']['CRM_PROFIT_USD']);
        $this->assertArrayNotHasKey(FinanceDailyReportWorkbook::DATE_NAME, $approved['cells']);
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'finance_daily_report.template_provisioned')->count());
    }
}
