<?php

namespace Tests\Feature;

use App\DepartmentReports\DepartmentReportFiles;
use App\Finance\FinanceWorkbookFiles;
use App\Finance\FinanceWorkbookSnapshot;
use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\FinanceWorkbookSnapshotTest;

/**
 * FIN-V5-29 over real HTTP, sessions, CSRF and MariaDB with synthetic accounts and workbooks only (the mail transport is the
 * test array mailer). Proves: off means 404 everywhere; only Finance members reach the workspace and each sees only their own
 * workbooks; private persistence with reopen; stale saves refused without overwriting; validation and size limits; several
 * files with the same name kept apart; and the daily report's frozen copy staying as sent while the working file goes on.
 */
class FinanceWorkspaceHttpTest extends StaffSetupTestCase
{
    private array $accounts = [];

    private ?string $signedIn = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['finance_workbooks', 'finance_workbook_report_picks', 'finance_workbook_report_copies', 'department_daily_reports'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        config()->set('finance_workspace.enabled', true);
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الفيزا']);
        $this->accounts['visa_head'] = ['id' => $this->staff['id'], 'account_code' => $this->staff['account_code']];
        $finance = app(Departments::class)->createForOwner($this->session, ['code' => 'FINANCE', 'name_ar' => 'المالية', 'name_en' => 'Finance', 'display_order' => 5]);
        $this->accounts['head'] = $this->member('department_head', 'finance-head@example.test', $finance);
        app(Departments::class)->activateForOwner($this->session, $finance, ['reason' => 'تفعيل قسم المالية']);
        $this->accounts['ahmad'] = $this->member('employee', 'ahmad@example.test', $finance);
        $this->accounts['sara'] = $this->member('employee', 'sara@example.test', $finance);
        $this->accounts['visa_employee'] = $this->member('employee', 'visa-employee@example.test', $this->staff['department']);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $files = app(FinanceWorkbookFiles::class);
            foreach (['finance_workbook_report_copies', 'finance_workbooks'] as $table) {
                foreach ($this->database->table($table)->pluck('storage_key') as $key) {
                    $files->discard($key);
                }
            }
            // The submission also creates ordinary report documents. Remove only this fixture's files before losing their keys.
            $documents = app(DepartmentReportFiles::class);
            foreach ($this->database->table('department_daily_reports')->get(['docx_key', 'xlsx_key']) as $row) {
                foreach (['docx' => $row->docx_key, 'xlsx' => $row->xlsx_key] as $kind => $key) {
                    if ($key !== null) {
                        $documents->discard($documents->path($key, $kind));
                    }
                }
            }
            $this->database->table('finance_workbook_report_copies')->delete();
            $this->database->table('finance_workbook_report_picks')->delete();
            $this->database->table('report_copies')->delete();
            $this->database->table('department_daily_reports')->delete();
            $this->database->table('finance_workbooks')->delete();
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

    private function create(string $title, string $snapshot, string $source = 'xlsx', array $extra = []): int
    {
        return (int) $this->httpRequest('/staff/finance/workspace/files', ['title' => $title, 'source' => $source, 'snapshot' => $snapshot] + $extra)
            ->assertStatus(201)->assertHeader('Cache-Control', 'no-store, private')->json('workbook.id');
    }

    private function save(int $id, int $revision, string $snapshot, array $extra = [])
    {
        return $this->httpRequest('/staff/finance/workspace/files/'.$id, ['revision' => (string) $revision, 'snapshot' => $snapshot] + $extra);
    }

    public function test_while_off_every_workspace_route_is_404_and_the_menu_has_no_entry(): void
    {
        config()->set('finance_workspace.enabled', false);
        $this->signIn('ahmad');
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee(route('staff.finance-workspace.index', ['lang' => 'ar']), false);
        $this->httpRequest('/staff/finance/workspace?lang=ar')->assertNotFound();
        $this->httpRequest('/staff/finance/workspace/files')->assertNotFound();
        $this->httpRequest('/staff/finance/workspace/files', ['title' => 'x', 'source' => 'blank', 'snapshot' => FinanceWorkbookSnapshotTest::book()])->assertNotFound();
        $this->assertSame(0, $this->database->table('finance_workbooks')->count());
    }

    public function test_only_finance_members_reach_the_workspace_and_each_sees_only_their_own_workbooks(): void
    {
        $this->signIn('ahmad');
        $this->httpRequest('/staff?lang=ar')->assertOk()->assertSee(route('staff.finance-workspace.index', ['lang' => 'ar']), false);
        $page = $this->httpRequest('/staff/finance/workspace?lang=ar')->assertOk()->assertSee('data-finance-workspace="edit"', false)
            ->assertSee('id="finance-workspace-config"', false)->assertSee(__('finance_workspace.limits.macro', [], 'ar'));
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
        $mine = $this->create('ميزانية.xlsx', FinanceWorkbookSnapshotTest::book([0 => [0 => ['v' => 'سري-أحمد']]]));

        // A colleague in the same department, a head, another department and the Owner never read it, and cannot tell it exists.
        foreach (['sara', 'head'] as $other) {
            $this->signIn($other);
            $this->httpRequest('/staff/finance/workspace/files/'.$mine)->assertNotFound()->assertJsonPath('error', 'not_found');
            $this->save($mine, 1, FinanceWorkbookSnapshotTest::book())->assertNotFound();
            $this->httpRequest('/staff/finance/workspace/files/'.$mine.'/rename', ['title' => 'x'])->assertNotFound();
            $this->assertStringNotContainsString('ميزانية', $this->httpRequest('/staff/finance/workspace/files')->assertOk()->getContent());
            $this->assertStringNotContainsString('ميزانية', $this->httpRequest('/staff/finance/workspace?lang=ar')->assertOk()->getContent());
        }
        foreach (['visa_head', 'visa_employee'] as $outsider) {
            $this->signIn($outsider);
            $this->httpRequest('/staff?lang=ar')->assertOk()->assertDontSee(route('staff.finance-workspace.index', ['lang' => 'ar']), false);
            $this->httpRequest('/staff/finance/workspace?lang=ar')->assertForbidden();
            $this->httpRequest('/staff/finance/workspace/files')->assertNotFound();
            $this->httpRequest('/staff/finance/workspace/files/'.$mine)->assertNotFound();
            $this->httpRequest('/staff/finance/workspace/files', ['title' => 'x', 'source' => 'blank', 'snapshot' => FinanceWorkbookSnapshotTest::book()])->assertNotFound();
        }
        $this->signIn('owner');
        $this->httpRequest('/staff/finance/workspace/files/'.$mine)->assertRedirect();
        $this->assertSame(1, $this->database->table('finance_workbooks')->count());
        $this->assertSame((int) $this->accounts['ahmad']['id'], (int) $this->database->table('finance_workbooks')->value('owner_user_id'));
    }

    public function test_a_workbook_persists_privately_reopens_exactly_and_stale_saves_never_overwrite(): void
    {
        $this->signIn('ahmad');
        $first = FinanceWorkbookSnapshotTest::book([0 => [0 => ['v' => 10], 1 => ['f' => '=Input!A1*2']]], ['s2' => ['id' => 's2', 'name' => 'Input', 'cellData' => [0 => [0 => ['v' => 4]]]]]);
        $id = $this->create('Budget.xlsm', $first, 'xlsm', ['notes' => ['الماكرو أزيل'], 'sheet' => 's2']);
        $row = $this->database->table('finance_workbooks')->sole();
        $this->assertSame([1, 2, 's2', 1, 'xlsm'], [(int) $row->revision, (int) $row->sheet_count, $row->active_sheet, (int) $row->macro_removed, $row->source_format]);
        $this->assertSame(hash('sha256', $first), $row->sha256);
        $path = storage_path('app/finance-workbooks-private/'.$row->storage_key.'.json');
        $this->assertFileExists($path);
        $this->assertSame($first, file_get_contents($path));
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame(0600, fileperms($path) & 0777);
        }

        $opened = $this->httpRequest('/staff/finance/workspace/files/'.$id)->assertOk();
        $this->assertSame('no-store, private', $opened->headers->get('Cache-Control'));
        $this->assertSame(json_decode($first, true), $opened->json('snapshot'));
        $this->assertSame(['Budget.xlsm', 1, 's2', ['الماكرو أزيل'], true], [$opened->json('workbook.title'), $opened->json('workbook.revision'),
            $opened->json('workbook.sheet'), $opened->json('workbook.notes'), $opened->json('workbook.macro')]);
        $this->assertArrayNotHasKey('storage_key', $opened->json('workbook'));

        $second = FinanceWorkbookSnapshotTest::book([0 => [0 => ['v' => 11], 1 => ['f' => '=Input!A1*2']]], ['s2' => ['id' => 's2', 'name' => 'Input', 'cellData' => [0 => [0 => ['v' => 5]]]]]);
        $this->save($id, 1, $second, ['sheet' => 's1'])->assertOk()->assertJsonPath('workbook.revision', 2)->assertJsonPath('workbook.sheet', 's1');
        $this->assertFileDoesNotExist($path, 'The replaced content file is removed after the commit.');
        // The same content again keeps the revision.
        $this->save($id, 2, $second)->assertOk()->assertJsonPath('workbook.revision', 2);

        // Another tab still at revision 1: refused with the current revision, and nothing changes.
        $stale = FinanceWorkbookSnapshotTest::book([0 => [0 => ['v' => 999]]]);
        $this->save($id, 1, $stale)->assertStatus(409)->assertJsonPath('error', 'conflict')->assertJsonPath('revision', 2);
        $this->assertSame(json_decode($second, true), $this->httpRequest('/staff/finance/workspace/files/'.$id)->json('snapshot'));
        $this->assertSame(hash('sha256', $second), $this->database->table('finance_workbooks')->value('sha256'));
        $this->assertSame(1, count(glob(storage_path('app/finance-workbooks-private/*.json'))), 'No refused or replaced file is left behind.');

        // Validation and limits: nothing is stored and the revision stays.
        $this->save($id, 2, FinanceWorkbookSnapshotTest::book([0 => [0 => ['f' => '=WEBSERVICE("http://example.test")']]]))->assertStatus(422)->assertJsonPath('error', 'refused');
        $this->save($id, 2, '{"sheetOrder":[]}')->assertStatus(422);
        $this->save($id, 0, $second)->assertStatus(422);
        config()->set('finance_workspace.max_snapshot_bytes', 100);
        $this->save($id, 2, $second)->assertStatus(422)->assertJsonPath('errors.snapshot.0', __('finance_workspace.errors.snapshot_too_large',
            ['need' => FinanceWorkbookSnapshot::megabytes(strlen($second), true), 'size' => '0.0'], 'ar'));
        config()->set('finance_workspace.max_snapshot_bytes', 24 * 1024 * 1024);
        $this->httpRequest('/staff/finance/workspace/files', ['title' => '', 'source' => 'blank', 'snapshot' => $second])->assertStatus(422);
        $this->httpRequest('/staff/finance/workspace/files', ['title' => 'x', 'source' => 'exe', 'snapshot' => $second])->assertStatus(422);
        $this->assertSame([1, 2], [$this->database->table('finance_workbooks')->count(), (int) $this->database->table('finance_workbooks')->value('revision')]);

        $this->httpRequest('/staff/finance/workspace/files/'.$id.'/rename', ['title' => 'ميزانية نهائية'])->assertOk()->assertJsonPath('workbook.title', 'ميزانية نهائية');
        $this->assertSame(['finance_workbook.created', 'finance_workbook.renamed'], $this->database->table('audit_events')->where('subject_type', 'finance_workbook')->orderBy('id')->pluck('event_type')->all());
    }

    public function test_several_files_with_the_same_name_stay_apart_most_recent_first(): void
    {
        $this->signIn('ahmad');
        $a = $this->create('Budget.xlsx', FinanceWorkbookSnapshotTest::book([0 => [0 => ['v' => 'A']]]));
        $b = $this->create('Budget.xlsx', FinanceWorkbookSnapshotTest::book([0 => [0 => ['v' => 'B']]]));
        $c = $this->create('Costs.csv', FinanceWorkbookSnapshotTest::book([0 => [0 => ['v' => 'C']]]), 'csv');
        $this->assertCount(3, array_unique([$a, $b, $c]));
        $this->clock(1790800100);
        $this->save($a, 1, FinanceWorkbookSnapshotTest::book([0 => [0 => ['v' => 'A2']]]))->assertOk();
        $list = $this->httpRequest('/staff/finance/workspace/files')->assertOk()->json('files');
        $this->assertSame($a, $list[0]['id'], 'The file saved last comes first.');
        $this->assertEqualsCanonicalizing([$a, $b, $c], array_column($list, 'id'));
        $this->assertSame('A2', $this->httpRequest('/staff/finance/workspace/files/'.$a)->json('snapshot.sheets.s1.cellData.0.0.v'));
        $this->assertSame('B', $this->httpRequest('/staff/finance/workspace/files/'.$b)->json('snapshot.sheets.s1.cellData.0.0.v'), 'The other file of the same name is untouched.');
        $this->assertSame(1, $this->httpRequest('/staff/finance/workspace/files/'.$b)->json('workbook.revision'));
    }

    public function test_the_daily_report_freezes_chosen_workbooks_as_sent_while_the_working_file_goes_on(): void
    {
        $this->signIn('sara');
        $hers = $this->create('Sara.xlsx', FinanceWorkbookSnapshotTest::book([0 => [0 => ['v' => 'sara']]]));
        $this->signIn('head');
        $sent = FinanceWorkbookSnapshotTest::book([0 => [0 => ['v' => 100], 1 => ['f' => '=A1*2']]]);
        $own = $this->create('Cash.xlsx', FinanceWorkbookSnapshotTest::book([0 => [0 => ['v' => 1]]]));
        $this->save($own, 1, $sent)->assertOk();
        $page = $this->httpRequest('/staff/daily-report?lang=ar')->assertOk()->assertSee('data-daily-report-workbooks', false)->assertSee('Cash.xlsx');
        $this->assertStringNotContainsString('Sara.xlsx', $page->getContent());

        // Another member's workbook cannot be chosen; the draft keeps nothing from the refused save.
        $this->httpRequest('/staff/daily-report', ['lang' => 'ar', 'action' => 'save', 'title' => 'تقرير المالية', 'summary' => 'أنجزنا.', 'lock_version' => '0',
            'finance_workbooks_shown' => '1', 'finance_workbooks' => [(string) $hers]])->assertRedirect();
        $this->assertSame(0, $this->database->table('finance_workbook_report_picks')->count());
        $this->assertSame(0, $this->database->table('department_daily_reports')->count());
        $this->httpRequest('/staff/daily-report', ['lang' => 'ar', 'action' => 'save', 'title' => 'تقرير المالية', 'summary' => 'أنجزنا.', 'lock_version' => '0',
            'finance_workbooks_shown' => '1', 'finance_workbooks' => [(string) $own]])->assertRedirect();
        $this->assertSame([$own], $this->database->table('finance_workbook_report_picks')->pluck('workbook_id')->map(fn ($id) => (int) $id)->all());
        $this->httpRequest('/staff/daily-report/preview?lang=ar')->assertOk()->assertSee('data-daily-report-workbooks-picked', false)->assertSee('Cash.xlsx');

        $this->httpRequest('/staff/daily-report/send', ['lang' => 'ar', 'lock_version' => '1'])->assertRedirect();
        $report = $this->database->table('department_daily_reports')->sole();
        $this->assertSame('submitted', $report->status);
        $copy = $this->database->table('finance_workbook_report_copies')->sole();
        $this->assertSame([(int) $report->id, $own, 2, hash('sha256', $sent)], [(int) $copy->department_report_id, (int) $copy->workbook_id, (int) $copy->workbook_revision, $copy->sha256]);
        $this->assertNotSame($copy->storage_key, $this->database->table('finance_workbooks')->where('id', $own)->value('storage_key'), 'The copy is its own file.');

        // The working workbook keeps changing; the sent copy does not.
        $this->save($own, 2, FinanceWorkbookSnapshotTest::book([0 => [0 => ['v' => 555], 1 => ['f' => '=A1*2']]]))->assertOk()->assertJsonPath('workbook.revision', 3);
        $this->httpRequest('/staff/daily-report/'.$report->id.'?lang=ar')->assertOk()->assertSee('data-daily-report-workbooks-sent', false)
            ->assertSee(route('staff.daily-report.workbook', ['id' => $report->id, 'copy' => $copy->id, 'lang' => 'ar']), false);
        $this->httpRequest('/staff/daily-report/'.$report->id.'/workbooks/'.$copy->id.'?lang=ar')->assertOk()->assertSee('data-finance-workspace="view"', false);
        $data = $this->httpRequest('/staff/daily-report/'.$report->id.'/workbooks/'.$copy->id.'/data')->assertOk();
        $this->assertSame(100, $data->json('snapshot.sheets.s1.cellData.0.0.v'));
        $this->assertSame(2, $data->json('copy.revision'));
        $this->assertSame($copy->sha256, hash('sha256', (string) file_get_contents(storage_path('app/finance-workbooks-private/'.$copy->storage_key.'.json'))));

        // The Owner reads the copy; a Finance employee and another department's writer never do.
        $this->signIn('owner');
        $this->httpRequest('/owner/department-reports/'.$report->id.'?lang=ar')->assertOk()->assertSee('Cash.xlsx')
            ->assertSee(route('owner.department-reports.workbook', ['id' => $report->id, 'copy' => $copy->id, 'lang' => 'ar']), false);
        $this->assertSame(100, $this->httpRequest('/owner/department-reports/'.$report->id.'/workbooks/'.$copy->id.'/data')->assertOk()->json('snapshot.sheets.s1.cellData.0.0.v'));
        foreach (['ahmad', 'visa_head'] as $other) {
            $this->signIn($other);
            $this->httpRequest('/staff/daily-report/'.$report->id.'/workbooks/'.$copy->id.'/data')->assertNotFound();
        }
        // A copy number of another report is not found through this report.
        $this->signIn('head');
        $this->httpRequest('/staff/daily-report/'.$report->id.'/workbooks/'.($copy->id + 1).'/data')->assertNotFound();

        // While the workspace is off again the copy is out of reach, and nothing was deleted.
        config()->set('finance_workspace.enabled', false);
        $this->httpRequest('/staff/daily-report/'.$report->id.'/workbooks/'.$copy->id.'/data')->assertNotFound();
        $this->httpRequest('/staff/daily-report/'.$report->id.'?lang=ar')->assertOk()->assertDontSee('data-daily-report-workbooks-sent', false);
        $this->assertSame(1, $this->database->table('finance_workbook_report_copies')->count());
    }
}
