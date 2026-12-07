<?php

namespace Tests\Feature;

use App\DepartmentFiles\DepartmentFileIntake;
use App\DepartmentFiles\DepartmentFileScanner;
use App\DepartmentFiles\DepartmentFileScans;
use App\DepartmentFiles\OnlyOfficeEditor;
use App\DepartmentFiles\OnlyOfficeJwt;
use App\Finance\FinanceAnnualSampleWorkbook as Sample;
use App\Finance\FinanceDailyReportTemplates;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use DateTimeImmutable;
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
 * FIN-ANNUAL-WORKBOOK over real HTTP and MariaDB with the synthetic annual template only, a synthetic scanner and a faked
 * ONLYOFFICE Document Server: two dates open the same yearly file and the same editor session, each day reads its own row,
 * a day is submitted on a later date with the save the member confirmed and is never overwritten by a later save, the cutover
 * leaves earlier daily reports and their files untouched, the Owner reads only, and the next year needs its own template and
 * compares January 1 with December 31 across the two workbooks. No real file, account, server or mail is used.
 */
class FinanceAnnualWorkbookHttpTest extends StaffSetupTestCase
{
    private const SECRET = 'a-synthetic-onlyoffice-secret-for-tests-only-1234';

    private const SERVER = 'https://docs.example.test';

    private const TABLES = ['finance_annual_day_metrics', 'finance_annual_days', 'finance_annual_workbooks', 'finance_annual_templates',
        'finance_daily_report_metrics', 'finance_daily_reports', 'finance_daily_report_templates',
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
        $finance = app(Departments::class)->createForOwner($this->session, ['code' => 'FINANCE', 'name_ar' => 'المالية', 'name_en' => 'Finance', 'display_order' => 5]);
        $this->accounts['head'] = $this->member('department_head', 'finance-head@example.test', $finance);
        app(Departments::class)->activateForOwner($this->session, $finance, ['reason' => 'تفعيل قسم المالية']);
        $this->accounts['ahmad'] = $this->member('employee', 'ahmad@example.test', $finance);
        $this->accounts['sara'] = $this->member('employee', 'sara@example.test', $finance);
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
            $this->database->table('audit_events')->where('event_type', 'like', 'department_file.%')->orWhere('event_type', 'like', 'finance_daily_report.%')
                ->orWhere('event_type', 'like', 'finance_annual_workbook.%')->delete();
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

    /** Signs out before moving the business clock and opening the next session. */
    private function at(string $utc, string $account): void
    {
        if ($this->signedIn !== null) {
            $this->httpRequest($this->signedIn === 'owner' ? '/owner/logout' : '/staff/logout', []);
            $this->signedIn = null;
        }
        $this->clock((new DateTimeImmutable($utc))->getTimestamp());
        // Laravel checks the session file's real modification time against the simulated clock.
        $minutesAhead = (int) ceil(max(0, now()->getTimestamp() - time()) / 60);
        config()->set('session.lifetime', $minutesAhead + 120);
        $this->signIn($account);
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

    private function provision(int $year, ?string $from = null, array $data = []): int
    {
        $path = $this->temporary[] = (string) tempnam(sys_get_temp_dir(), 'fan-http-');
        file_put_contents($path, Sample::bytes($year, $data));

        return app(FinanceDailyReportTemplates::class)->provisionAnnual($path, 'annual-'.$year.'.xlsx', $year, $from, true)['id'];
    }

    private function start(string $date): TestResponse
    {
        return $this->httpRequest('/staff/finance/daily-report', ['date' => $date, 'lang' => 'ar']);
    }

    private function submit(string $date, string $version): TestResponse
    {
        return $this->httpRequest("/staff/finance/daily-report/$date/submit", ['version' => $version, 'lang' => 'ar']);
    }

    private function workbook(int $year): object
    {
        return $this->database->table('finance_annual_workbooks')->where('business_year', $year)->sole();
    }

    private function day(string $date): object
    {
        return $this->database->table('finance_annual_days')->where('business_date', $date)->sole();
    }

    private function activeSession(int $file): object
    {
        return $this->database->table('department_file_edit_sessions')->where('department_file_id', $file)->where('state', 'active')->sole();
    }

    private function editorCallback(object $edit, array $payload): TestResponse
    {
        $url = URL::temporarySignedRoute('department-files.onlyoffice.callback', now()->addMinutes(10), ['session' => $edit->id]);
        $this->flushHeaders();

        return $this->postJson($url, ['token' => OnlyOfficeJwt::encode(['key' => OnlyOfficeEditor::KEY_PREFIX.$edit->document_key] + $payload, self::SECRET)]);
    }

    /** One signed status-2 save of $edit whose edited bytes the faked Document Server returns. */
    private function save(object $edit, string $bytes): TestResponse
    {
        $downloadUrl = self::SERVER.'/cache/'.$edit->id.'.xlsx';
        Http::fake([$downloadUrl => fn () => Http::response($bytes, 200)]);

        return $this->editorCallback($edit, ['status' => 2, 'url' => $downloadUrl]);
    }

    /** As the signed-in member: opens $date, saves $bytes into the year's workbook through the editor and scans the new version. */
    private function editAndSave(string $date, string $bytes): void
    {
        $this->start($date)->assertRedirect(route('staff.finance-daily-report.edit', ['date' => $date, 'lang' => 'ar']));
        app(DepartmentFileScans::class)->run(20);
        $this->httpRequest("/staff/finance/daily-report/$date/edit?lang=ar")->assertOk();
        $this->save($this->activeSession((int) $this->workbook((int) substr($date, 0, 4))->department_file_id), $bytes)->assertOk()->assertExactJson(['error' => 0]);
        app(DepartmentFileScans::class)->run(20);
    }

    private function carry(string $amount = '1000'): array
    {
        return array_fill_keys(array_keys(Sample::ACCOUNTS), $amount);
    }

    private function versions(int $file): array
    {
        return $this->database->table('department_file_versions')->where('department_file_id', $file)->orderBy('version_number')->pluck('source')->all();
    }

    public function test_two_dates_open_the_same_workbook_and_the_same_editor_session(): void
    {
        $this->at('2027-03-06T09:00:00Z', 'ahmad');
        $this->provision(2027);
        $this->start('2027-03-07')->assertSessionHasErrors('date');
        $this->start('2027-03-05')->assertRedirect(route('staff.finance-daily-report.edit', ['date' => '2027-03-05', 'lang' => 'ar']));
        $this->start('2027-03-04')->assertRedirect(route('staff.finance-daily-report.edit', ['date' => '2027-03-04', 'lang' => 'ar']));
        $this->start('2027-03-05')->assertStatus(303);
        $workbook = $this->workbook(2027);
        $this->assertSame(1, $this->database->table('department_files')->count(), 'Every date of the year is the same file.');
        $this->assertSame(['2027-03-04', '2027-03-05'], $this->database->table('finance_annual_days')->orderBy('business_date')->pluck('business_date')->all());
        $this->assertSame($this->accounts['ahmad']['id'], (int) $this->day('2027-03-05')->opened_by_user_id);
        $this->assertSame(0, $this->database->table('finance_daily_reports')->count(), 'No daily report is started in a cut-over year.');

        app(DepartmentFileScans::class)->run(10);
        $page = $this->httpRequest('/staff/finance/daily-report/2027-03-05/edit?lang=ar')->assertOk()->assertSee('data-finance-annual-location', false);
        $this->assertStringContainsString(__('finance_daily.annual_location', ['date' => '2027-03-05', 'row' => Sample::row('2027-03-05'), 'sheet' => Sample::SUMMARY]), (string) $page->getContent());
        $first = $this->activeSession((int) $workbook->department_file_id);

        // Another member choosing another date joins the same session: choosing a date never changes the shared editing state.
        $this->signIn('sara');
        $other = $this->httpRequest('/staff/finance/daily-report/2027-03-04/edit?lang=ar')->assertOk();
        $this->assertStringContainsString(OnlyOfficeEditor::KEY_PREFIX.$first->document_key, (string) $other->getContent());
        $this->assertSame(1, $this->database->table('department_file_edit_sessions')->count());
        $this->assertSame((int) $first->base_version_id, (int) $this->activeSession((int) $workbook->department_file_id)->base_version_id);

        // The save is one version of the one file; reopening a date afterwards keeps what was entered.
        $bytes = Sample::bytes(2027, ['carry' => $this->carry(), 'movements' => [['2027-03-05', 'HOMS_CASH_USD', Sample::RECEIPT, '200']]]);
        $this->save($first, $bytes)->assertOk()->assertExactJson(['error' => 0]);
        $this->start('2027-03-05')->assertStatus(303);
        $this->assertSame(['blank', 'onlyoffice'], $this->versions((int) $workbook->department_file_id));
        $this->assertSame(hash('sha256', $bytes), $this->database->table('department_file_versions')->where('department_file_id', $workbook->department_file_id)
            ->where('version_number', 2)->value('sha256'));

        // The workbook and its folder stay off the administrative screens.
        $this->httpRequest('/staff/files?lang=ar')->assertOk()->assertDontSee('finance-annual-workbook-')->assertDontSee(trans('finance_daily.annual_file_title', ['year' => 2027], 'ar'));
        $this->httpRequest('/staff/files/'.$workbook->department_file_id.'?lang=ar')->assertNotFound();
        $this->signIn('owner');
        $this->httpRequest('/owner/department-files?lang=ar')->assertOk()->assertDontSee(trans('finance_daily.annual_file_title', ['year' => 2027], 'ar'));
    }

    public function test_a_day_is_submitted_later_with_its_confirmed_save_and_never_overwritten(): void
    {
        $this->at('2027-03-05T20:00:00Z', 'ahmad');
        $this->provision(2027);
        $this->start('2027-03-04')->assertStatus(303);
        $this->editAndSave('2027-03-05', Sample::bytes(2027, ['carry' => $this->carry(), 'revenue' => ['2027-03-04' => ['USD' => '780.5']], 'movements' => [
            ['2027-03-04', 'HOMS_CASH_USD', Sample::RECEIPT, '200'], ['2027-03-05', 'HOMS_CASH_USD', Sample::PAYMENT, '50.25'],
        ]]));
        $file = (int) $this->workbook(2027)->department_file_id;

        // The report of the 5th: the 4th's closing per box, the 5th's movements, the 4th's revenue with its own date.
        $home = $this->httpRequest('/staff?lang=ar')->assertOk();
        $home->assertSee(__('finance_daily.headline_annual', ['date' => '2027-03-05', 'year' => 2027]), false)->assertSee('data-finance-annual-headline="draft"', false);
        $home->assertSee('4,149.75')->assertSee('data-finance-daily-difference>-50.25<', false)->assertSee('data-finance-daily-revenue-date="2027-03-04"', false);

        // Submitted on the 6th: the business date, the save and the submission stay separate.
        $this->at('2027-03-06T07:15:00Z', 'head');
        $this->submit('2027-03-05', '1')->assertSessionHasErrors('submit');
        $this->httpRequest('/staff/finance/daily-report/2027-03-05/edit?lang=ar')->assertOk();
        $this->submit('2027-03-05', '2')->assertSessionHasErrors('submit');
        $this->assertNull($this->day('2027-03-05')->submitted_at, 'Nothing is submitted while someone is editing.');
        $this->editorCallback($this->activeSession($file), ['status' => 4])->assertOk();
        $this->submit('2027-03-05', '2')->assertRedirect(route('staff.finance-daily-report.index', ['lang' => 'ar']))->assertSessionHasNoErrors();
        $day = $this->day('2027-03-05');
        $this->assertSame('2027-03-06 07:15:00.000000', $day->submitted_at);
        $this->assertSame($this->accounts['head']['id'], (int) $day->submitted_by_user_id);
        $this->assertSame((int) $this->database->table('department_file_versions')->where('department_file_id', $file)->where('version_number', 2)->value('id'), (int) $day->submitted_version_id);
        $this->assertSame('4149.75', json_decode($day->submitted_values_json, true)['cash']['USD']['value']);
        $this->submit('2027-03-05', '2')->assertSessionHasErrors('submit');
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'finance_annual_workbook.day_submitted')->count());

        // A later save that changes the 5th is a new version; the submitted figures stay and the difference is reported.
        $this->editAndSave('2027-03-06', Sample::bytes(2027, ['carry' => $this->carry(), 'movements' => [
            ['2027-03-04', 'HOMS_CASH_USD', Sample::RECEIPT, '200'], ['2027-03-05', 'HOMS_CASH_USD', Sample::PAYMENT, '60'],
        ]]));
        $this->assertSame(['blank', 'onlyoffice', 'onlyoffice'], $this->versions($file));
        $this->assertSame('4149.75', json_decode($this->day('2027-03-05')->submitted_values_json, true)['cash']['USD']['value']);
        $page = $this->httpRequest('/staff/finance/daily-report?lang=ar')->assertOk();
        $page->assertSee('data-finance-annual-day="2027-03-05"', false)->assertSee('data-finance-annual-submission="submitted"', false)
            ->assertSee('data-finance-annual-submit="2027-03-04"', false);
        // The 6th is the newest opened day; it compares with the submitted 5th in the same currency.
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee(__('finance_daily.headline_annual', ['date' => '2027-03-06', 'year' => 2027]), false)
            ->assertSee('data-finance-daily-difference>-9.75<', false);
    }

    public function test_the_cutover_keeps_earlier_daily_reports_and_their_files(): void
    {
        $this->at('2026-12-07T09:00:00Z', 'ahmad');
        $daily = $this->temporary[] = Book::path(Book::cells(), Book::contractNames());
        app(FinanceDailyReportTemplates::class)->provision($daily, 'daily.xlsx', true);
        $this->start('2026-12-05')->assertRedirect(route('staff.finance-daily-report.edit', ['date' => '2026-12-05', 'lang' => 'ar']));
        $dailyFile = (int) $this->database->table('finance_daily_reports')->where('business_date', '2026-12-05')->value('department_file_id');

        try {
            $this->provision(2026, '2026-12-05');
            $this->fail('A cutover on a date that has a daily report must be refused.');
        } catch (RuntimeException) {
        }
        $this->assertSame(0, $this->database->table('finance_annual_templates')->count());
        $this->provision(2026, '2026-12-06');

        $this->start('2026-12-05')->assertRedirect(route('staff.finance-daily-report.edit', ['date' => '2026-12-05', 'lang' => 'ar']));
        $this->start('2026-12-04')->assertStatus(303);
        $this->start('2026-12-06')->assertStatus(303);
        $this->assertSame(['2026-12-04', '2026-12-05'], $this->database->table('finance_daily_reports')->orderBy('business_date')->pluck('business_date')->all(),
            'Dates before the cutover stay daily reports; the existing one is untouched.');
        $this->assertSame(['2026-12-06'], $this->database->table('finance_annual_days')->pluck('business_date')->all());
        $this->assertSame(['blank'], $this->versions($dailyFile));
        $this->assertNotSame($dailyFile, (int) $this->workbook(2026)->department_file_id);

        app(DepartmentFileScans::class)->run(20);
        $this->httpRequest('/staff/finance/daily-report/2026-12-05/edit?lang=ar')->assertOk()->assertDontSee('data-finance-annual-location', false);
        $this->httpRequest('/staff/finance/daily-report/2026-12-05/download?lang=ar')->assertOk();
        $this->httpRequest('/staff/finance/daily-report?lang=ar')->assertOk()->assertSee('data-finance-daily-row="2026-12-05"', false)
            ->assertSee('data-finance-annual-day="2026-12-06"', false);
    }

    public function test_the_owner_reads_only_and_other_departments_are_refused(): void
    {
        $this->at('2027-03-05T12:00:00Z', 'ahmad');
        $this->provision(2027);
        $this->editAndSave('2027-03-05', Sample::bytes(2027, ['carry' => $this->carry()]));
        $file = (int) $this->workbook(2027)->department_file_id;

        $this->signIn('visa_head');
        $this->httpRequest('/staff/finance/daily-report?lang=ar')->assertForbidden();
        $this->assertSame(403, $this->submit('2027-03-05', '2')->getStatusCode());
        $this->assertContains($this->httpRequest('/staff/finance/daily-report/2027-03-05/edit?lang=ar')->getStatusCode(), [403, 404]);
        $this->httpRequest('/staff/finance/daily-report/2027-03-05/download?lang=ar')->assertNotFound();
        $this->assertNull($this->day('2027-03-05')->submitted_at);

        $this->signIn('owner');
        $this->httpRequest('/owner/finance-reports?lang=ar')->assertOk()->assertSee('data-owner-finance-annual-day="draft"', false)
            ->assertSee(route('owner.finance-reports.daily.view', ['date' => '2027-03-05', 'lang' => 'ar']), false);
        $view = $this->httpRequest('/owner/finance-reports/daily/2027-03-05/view?lang=ar')->assertOk();
        preg_match('/new DocsAPI\.DocEditor\(\'finance-daily-viewer\', (\{.*\})\);/', (string) $view->getContent(), $match);
        $config = json_decode($match[1] ?? 'null', true);
        $this->assertSame(['view', false], [$config['editorConfig']['mode'], $config['document']['permissions']['edit']]);
        $this->assertArrayNotHasKey('callbackUrl', $config['editorConfig']);
        $this->httpRequest('/owner/finance-reports/daily/2027-03-05/download?lang=ar')->assertOk();
        $this->httpRequest('/owner/finance-reports/daily/2027-03-04/download?lang=ar')->assertNotFound();
        $this->assertSame(0, $this->database->table('department_file_edit_sessions')->where('state', 'active')->count());
        $this->assertSame(['blank', 'onlyoffice'], $this->versions($file));
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'finance_annual_workbook.viewed')->count());
    }

    public function test_the_next_year_needs_its_own_template_and_january_first_compares_with_december_31(): void
    {
        $this->at('2026-12-31T12:00:00Z', 'ahmad');
        $this->provision(2026);
        $this->editAndSave('2026-12-31', Sample::bytes(2026, ['carry' => $this->carry('500'), 'movements' => [['2026-12-31', 'ERBIL_CASH_IQD', Sample::RECEIPT, '25000']]]));

        $this->at('2027-01-01T08:00:00Z', 'ahmad');
        $this->start('2027-01-01')->assertSessionHasErrors('date');
        $this->assertSame(0, $this->database->table('finance_daily_reports')->count(), 'No silent fall back to a daily report.');
        $this->provision(2027);
        $carry = $this->carry('500');
        $carry['ERBIL_CASH_IQD'] = '25500';
        $this->editAndSave('2027-01-01', Sample::bytes(2027, ['carry' => $carry]));
        $this->assertSame(2, $this->database->table('finance_annual_workbooks')->count());

        $home = $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee(__('finance_daily.headline_annual', ['date' => '2027-01-01', 'year' => 2027]), false);
        $home->assertSee('25,500.00')->assertSee(__('finance_daily.compare', ['date' => '2026-12-31']), false)->assertSee('data-finance-daily-difference>0.00<', false)
            ->assertDontSee('data-finance-daily-difference>+', false)->assertDontSee('data-finance-daily-difference>-', false);
    }
}
