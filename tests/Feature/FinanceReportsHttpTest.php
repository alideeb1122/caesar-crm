<?php

namespace Tests\Feature;

use App\Finance\FinanceReports;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * FIN-REPORTS over real HTTP and MariaDB. The test clock is 2026-09-30 23:27 Damascus (a Wednesday), so that week runs from
 * Saturday 2026-09-26 to Friday 2026-10-02. Proves group upload/read/download for every Finance account, period normalization
 * and filters on both pages, retained history newest first, the fixed private directories, the absence of any scan label,
 * refusal for every other role, and that the inbox and administrative files are untouched.
 */
class FinanceReportsHttpTest extends StaffSetupTestCase
{
    private array $accounts = [];

    private array $ids = [];

    private ?string $signedIn = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['finance_reports', 'finance_inbox_reads', 'department_files', 'department_file_versions'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        Storage::fake(FinanceReports::DISK);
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
            $this->database->table('finance_reports')->delete();
            $this->database->table('audit_events')->where('event_type', 'like', 'finance_report.%')->delete();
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

    private function pdf(string $name, string $marker): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'frh-');
        file_put_contents($path, "%PDF-1.4\n% $marker\n%%EOF\n");

        return new UploadedFile($path, $name, 'application/pdf', UPLOAD_ERR_OK, true);
    }

    private function upload(string $type, string $period, string $name, string $marker = 'x'): void
    {
        $this->httpRequest('/staff/finance/reports', ['type' => $type, 'period' => $period, 'lang' => 'ar', 'file' => $this->pdf($name, $marker)])
            ->assertStatus(303)->assertSessionHasNoErrors();
    }

    /** The filtered history section of a list page (the latest-uploads block above it is unfiltered by design). */
    private function history(string $url, array $present, array $absent): string
    {
        $html = $this->httpRequest($url)->assertOk()->getContent();
        $history = substr($html, (int) strpos($html, 'id="finance-reports-history-title"'));
        foreach ($present as $name) {
            $this->assertStringContainsString($name, $history, $url);
        }
        foreach ($absent as $name) {
            $this->assertStringNotContainsString($name, $history, $url);
        }

        return $history;
    }

    private function row(string $name): object
    {
        return $this->database->table('finance_reports')->where('original_name', $name)->sole();
    }

    public function test_every_finance_account_uploads_reads_and_downloads_with_normalized_periods_and_retained_history(): void
    {
        $this->signIn('ahmad');
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee(route('staff.finance-reports.index', ['lang' => 'ar']), false)
            ->assertSee(route('staff.department-files.index', ['lang' => 'ar']), false);
        $this->upload('daily', '2026-09-29', 'daily-29.pdf');
        $this->upload('weekly', '2026-09-23', 'week-38-a.pdf', 'first');
        $this->signIn('head');
        $this->upload('weekly', '2026-09-25', 'week-38-b.pdf', 'second');
        $this->upload('monthly', '2026-09', 'september.pdf');
        $this->upload('weekly', '2026-10-02', 'current-week.pdf');
        foreach ([['daily', '2026-10-01', 'period'], ['monthly', '2026-10', 'period'], ['weekly', '2026-10-03', 'period'], ['daily', '2026-02-30', 'period'], ['yearly', '2026', 'type']] as [$type, $period, $field]) {
            $this->httpRequest('/staff/finance/reports', ['type' => $type, 'period' => $period, 'lang' => 'ar', 'file' => $this->pdf('refused.pdf', 'r')])
                ->assertStatus(303)->assertSessionHasErrors($field);
        }
        $this->httpRequest('/staff/finance/reports', ['type' => 'daily', 'period' => '2026-09-29', 'lang' => 'ar',
            'file' => UploadedFile::fake()->create('tool.exe', 4, 'application/octet-stream')])->assertStatus(303)->assertSessionHasErrors('file');
        $this->assertSame(5, $this->database->table('finance_reports')->count());

        // Normalized periods and roles; both uploads for one week are kept.
        $this->assertSame(['2026-09-29', '2026-09-29'], [(string) $this->row('daily-29.pdf')->period_start, (string) $this->row('daily-29.pdf')->period_end]);
        foreach (['week-38-a.pdf', 'week-38-b.pdf'] as $name) {
            $this->assertSame(['weekly', '2026-09-19', '2026-09-25'], [$this->row($name)->report_type, (string) $this->row($name)->period_start, (string) $this->row($name)->period_end]);
        }
        $this->assertSame(['2026-09-26', '2026-10-02'], [(string) $this->row('current-week.pdf')->period_start, (string) $this->row('current-week.pdf')->period_end]);
        $this->assertSame(['2026-09-01', '2026-09-30'], [(string) $this->row('september.pdf')->period_start, (string) $this->row('september.pdf')->period_end]);
        $this->assertSame(['employee', 'department_head'], [$this->row('week-38-a.pdf')->uploader_role_key, $this->row('week-38-b.pdf')->uploader_role_key]);

        // Bytes live only in the fixed directory of their type, under the server key; the row keeps metadata only.
        $disk = Storage::disk(FinanceReports::DISK);
        foreach ($this->database->table('finance_reports')->get() as $report) {
            $this->assertTrue($disk->exists($report->report_type.'/'.$report->storage_key), $report->original_name);
            $this->assertSame($report->sha256, hash('sha256', $disk->get($report->report_type.'/'.$report->storage_key)));
        }
        $this->assertSame([], array_values(array_diff($disk->directories(), ['daily', 'weekly', 'monthly'])));
        $this->assertSame([], $disk->files(), 'Nothing is stored outside the three directories.');
        $this->assertSame(0, (int) $this->database->selectOne("SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'finance_reports' AND DATA_TYPE IN ('blob', 'longblob', 'mediumblob', 'longtext')")->c);

        // Another employee reads the whole group's history and filters by type and covering date.
        $this->signIn('sara');
        $page = $this->httpRequest('/staff/finance/reports?lang=ar')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        foreach (['daily-29.pdf', 'week-38-a.pdf', 'week-38-b.pdf', 'september.pdf', 'عضو ahmad@example.test', 'عضو finance-head@example.test'] as $expected) {
            $page->assertSee($expected);
        }
        $weekly = $this->history('/staff/finance/reports?lang=ar&type=weekly&date=2026-09-22', ['week-38-a.pdf', 'week-38-b.pdf'], ['daily-29.pdf', 'current-week.pdf', 'september.pdf']);
        $this->assertStringContainsString(e(__('finance_reports.periods.weekly', ['start' => '2026-09-19', 'end' => '2026-09-25'])), $weekly);
        $this->assertLessThan(strpos($weekly, 'week-38-a.pdf'), strpos($weekly, 'week-38-b.pdf'), 'The newest upload for the week comes first.');
        $this->history('/staff/finance/reports?lang=en&date=2026-09-29', ['daily-29.pdf', 'september.pdf', 'current-week.pdf'], ['week-38-a.pdf', 'week-38-b.pdf']);
        $this->history('/staff/finance/reports?lang=ar&type=monthly&date=2026-09-10', ['september.pdf'], ['week-38-b.pdf', 'daily-29.pdf']);
        $this->httpRequest('/staff/finance/reports?lang=ar&type=bogus')->assertOk()->assertSee(__('finance_reports.invalid_filters'));

        $first = $this->row('week-38-a.pdf');
        $download = $this->httpRequest('/staff/finance/reports/'.$first->id.'/download?lang=ar')->assertOk();
        $download->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Caesar-File-Scan', 'unscanned');
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));
        $this->assertStringContainsString('% first', file_get_contents($download->baseResponse->getFile()->getPathname()));
        $this->httpRequest('/staff/finance/reports/999999999/download?lang=ar')->assertNotFound();
        $this->assertSame(5, $this->database->table('audit_events')->where('event_type', 'finance_report.uploaded')->count());
        $this->assertSame([$this->accounts['sara']['id']], $this->database->table('audit_events')->where('event_type', 'finance_report.downloaded')
            ->pluck('actor_user_id')->map(fn ($id): int => (int) $id)->all());

        // The separate modules are unchanged: no administrative file, version or inbox read mark was written.
        foreach (['department_files', 'department_file_versions', 'department_file_folders', 'finance_inbox_reads'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
    }

    public function test_other_roles_get_nothing_the_owner_browses_by_period_and_a_damaged_copy_is_never_served(): void
    {
        $this->signIn('ahmad');
        $this->upload('monthly', '2026-08', 'august.pdf');
        $this->upload('daily', '2026-09-30', 'today.pdf');
        $august = $this->row('august.pdf');
        foreach (['visa_head', 'visa_employee', 'hr'] as $account) {
            $this->signIn($account);
            $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee(route('staff.finance-reports.index', ['lang' => 'ar']), false);
            $this->httpRequest('/staff/finance/reports?lang=ar')->assertForbidden()->assertDontSee('august.pdf');
            $this->httpRequest('/staff/finance/reports', ['type' => 'daily', 'period' => '2026-09-30', 'lang' => 'ar', 'file' => $this->pdf('intruder.pdf', 'i')])->assertForbidden();
            $this->httpRequest('/staff/finance/reports/'.$august->id.'/download?lang=ar')->assertNotFound();
            $this->httpRequest('/owner/finance-reports?lang=ar')->assertRedirect();
            $this->httpRequest('/owner/finance-reports/'.$august->id.'/download?lang=ar')->assertRedirect();
        }
        $this->assertSame(2, $this->database->table('finance_reports')->count());

        $this->signIn('owner');
        $owner = $this->history('/owner/finance-reports?lang=ar&type=monthly&date=2026-08-15', ['august.pdf'], ['today.pdf']);
        $this->assertStringContainsString(e(__('finance_reports.periods.monthly', ['month' => '2026-08'])), $owner);
        $this->httpRequest('/owner/finance-reports?lang=ar')->assertOk()->assertDontSee('enctype="multipart/form-data"', false);
        $this->history('/owner/finance-reports?lang=ar&date=2026-09-30', ['today.pdf'], ['august.pdf']);
        $this->httpRequest('/owner/finance-reports/'.$august->id.'/download?lang=ar')->assertOk()->assertHeader('X-Caesar-File-Scan', 'unscanned');
        $this->httpRequest('/staff/finance/reports?lang=ar')->assertRedirect();

        // A changed stored copy is refused to everyone; the row and history stay.
        Storage::disk(FinanceReports::DISK)->put('monthly/'.$august->storage_key, 'tampered');
        $this->httpRequest('/owner/finance-reports/'.$august->id.'/download?lang=ar')->assertNotFound();
        $this->assertSame(2, $this->database->table('finance_reports')->count());

        // Leaving Finance ends the account's access at once; its reports stay for the group.
        $this->database->table('users')->where('id', $this->accounts['ahmad']['id'])->update(['current_department_id' => $this->staff['department']]);
        $this->signIn('ahmad');
        $this->httpRequest('/staff/finance/reports?lang=ar')->assertForbidden();
        $this->httpRequest('/staff/finance/reports/'.$this->row('today.pdf')->id.'/download?lang=ar')->assertNotFound();
        $this->signIn('sara');
        $this->httpRequest('/staff/finance/reports?lang=ar')->assertOk()->assertSee('today.pdf');
        $this->httpRequest('/staff/finance/reports/'.$this->row('today.pdf')->id.'/download?lang=ar')->assertOk();
    }

    public function test_the_table_checks_period_shapes_and_refuses_a_populated_rollback(): void
    {
        $row = fn (array $overrides): array => array_replace(['report_type' => 'weekly', 'period_start' => '2026-09-19', 'period_end' => '2026-09-25',
            'department_id' => $this->ids['finance'], 'uploaded_by_user_id' => $this->accounts['head']['id'], 'uploader_role_key' => 'department_head',
            'storage_key' => hash('sha256', json_encode($overrides)), 'original_name' => 'r.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 10,
            'sha256' => hash('sha256', 'bytes'), 'created_at' => '2026-09-30 08:00:00.000000'], $overrides);
        $this->database->table('finance_reports')->insert($row([]));
        $this->database->table('finance_reports')->insert($row(['report_type' => 'monthly', 'period_start' => '2028-02-01', 'period_end' => '2028-02-29']));
        $this->database->table('finance_reports')->insert($row(['report_type' => 'daily', 'period_start' => '2026-09-30', 'period_end' => '2026-09-30']));
        foreach ([['period_start' => '2026-09-20', 'period_end' => '2026-09-26'], ['period_end' => '2026-09-26'], ['report_type' => 'daily'],
            ['report_type' => 'monthly', 'period_start' => '2026-09-01', 'period_end' => '2026-09-29'], ['report_type' => 'monthly', 'period_start' => '2026-09-02', 'period_end' => '2026-09-30'],
            ['report_type' => 'yearly'], ['report_type' => 'daily', 'period_start' => '1999-12-31', 'period_end' => '1999-12-31'], ['mime_type' => 'application/zip'],
            ['uploader_role_key' => 'hr'], ['size_bytes' => 10485761], ['storage_key' => '../escape'], ['original_name' => "a\nb.pdf"]] as $overrides) {
            try {
                $this->database->table('finance_reports')->insert($row($overrides));
                $this->fail('The row must be refused: '.json_encode($overrides));
            } catch (QueryException $error) {
                $this->assertSame(4025, (int) ($error->errorInfo[1] ?? 0), $error->getMessage());
            }
        }
        $migration = require base_path('database/migrations/2026_11_20_000077_create_finance_reports_table.php');
        try {
            $migration->down();
            $this->fail('Populated finance reports must not be dropped.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Refusing rollback', $error->getMessage());
        }
        $this->assertTrue($this->database->getSchemaBuilder()->hasTable('finance_reports'));
    }
}
