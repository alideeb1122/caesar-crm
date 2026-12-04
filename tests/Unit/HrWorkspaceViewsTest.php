<?php

namespace Tests\Unit;

use App\Attendance\AttendanceDaySummaryMail;
use App\Attendance\AttendanceDaySummaryRenderer;
use App\Attendance\AttendanceToday;
use App\Attendance\Exports\AttendanceExportFiles;
use App\Http\Controllers\OwnerController;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\ViewErrorBag;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * HR-WORKSPACE with synthetic data and no database: the HR home starts with today's attendance and has no welcome panel,
 * distinguishes open from closed sessions and shows the empty and unavailable states; every other role keeps its home; the
 * summary file and mail say "shift open" for an open session and never invent an end; the Owner's archive is read-only.
 * Access, the frozen snapshot, delivery and its outcomes are proven over HTTP in HrWorkspaceHttpTest on MariaDB.
 */
class HrWorkspaceViewsTest extends TestCase
{
    private function shell(string $role, string $code, string $locale = 'ar'): array
    {
        app()->setLocale($locale);

        return [
            'user' => (object) ['id' => 7, 'display_name_ar' => 'موظفة الموارد', 'display_name_en' => 'HR officer', 'account_code' => 'HR-000007'],
            'department' => (object) ['code' => $code, 'status' => 'active', 'name_ar' => 'قسم', 'name_en' => 'Department'],
            'role' => $role, 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'catalogLanguageUrl' => '/x', 'errors' => new ViewErrorBag, 'sessions' => [],
        ];
    }

    private function row(array $overrides = []): array
    {
        return array_replace(['user_id' => 11, 'account_code' => 'CR-000011', 'name_ar' => 'سارة الاصطناعية', 'name_en' => 'Synthetic Sara', 'department_id' => 3,
            'department_ar' => 'الحجوزات', 'department_en' => 'Reservations', 'type' => 'regular', 'work_date' => '2026-11-01',
            'start_utc' => '2026-11-01 05:30:00.000000', 'end_utc' => null, 'state' => 'open', 'auto_closed' => false, 'overdue' => false], $overrides);
    }

    private function snapshot(array $overrides = []): array
    {
        $night = $this->row(['user_id' => 12, 'account_code' => 'CR-000012', 'name_ar' => 'عامل الليل', 'name_en' => 'Night worker', 'department_ar' => 'التشغيل',
            'department_en' => 'Operations', 'work_date' => '2026-10-31', 'start_utc' => '2026-10-31 20:00:00.000000']);
        $open = $this->row();
        $closed = $this->row(['user_id' => 13, 'account_code' => 'CR-000013', 'name_ar' => 'خالد المغادر', 'name_en' => 'Left Khaled',
            'start_utc' => '2026-11-01 04:00:00.000000', 'end_utc' => '2026-11-01 06:00:00.000000', 'state' => 'closed']);

        return array_replace(['captured_at' => '2026-11-01 07:00:00.000000', 'work_date' => '2026-11-01',
            'counts' => ['on_duty' => 2, 'people_today' => 2, 'open_today' => 1, 'closed_today' => 1, 'review_today' => 0],
            'on_duty' => [$night, $open], 'today' => [$closed, $open], 'truncated' => false,
            'requested_by' => ['account_code' => 'HR-000007', 'name_ar' => 'موظفة الموارد', 'name_en' => 'HR officer']], $overrides);
    }

    private function home(array $hrToday, string $locale = 'ar'): string
    {
        return view('staff.home', $this->shell('hr', 'HR', $locale) + ['hrToday' => $hrToday + ['summaries' => [], 'key' => str_repeat('k', 32)], 'complaintsWaiting' => 0])->render();
    }

    public function test_hr_home_starts_with_today_and_has_no_welcome_panel(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $html = $this->home(['snapshot' => $this->snapshot()], $locale);
            $this->assertStringNotContainsString('alert alert-info', $html, $locale);
            $this->assertStringNotContainsString(e(__('staff.ready_title')), $html, $locale);
            $this->assertLessThan(strpos($html, 'data-complaints-summary'), strpos($html, 'data-hr-today'), 'Attendance comes first.');
            $this->assertStringContainsString(e(__('hr_workspace.home.captured', ['date' => '2026-11-01', 'time' => '10:00'])), $html, 'Damascus time of the read.');
            $this->assertStringContainsString('data-hr-count="on_duty">2<', $html);
            // On duty: names and departments, the cross-midnight shift flagged as started earlier.
            $this->assertStringContainsString('data-hr-on-duty-user="12"', $html);
            $this->assertStringContainsString(e(__('hr_workspace.home.earlier_day')), $html);
            $this->assertStringContainsString(e($locale === 'ar' ? 'التشغيل' : 'Operations'), $html);
            $this->assertStringContainsString('2026-10-31 23:00', $html, 'An earlier start shows its date.');
            // Today: the open session says so and has no end; the closed one has its end time.
            $this->assertStringContainsString('data-hr-session-state="open"', $html);
            $this->assertStringContainsString('data-hr-session-state="closed"', $html);
            $this->assertSame(1, substr_count($html, 'data-hr-shift-open'));
            $this->assertStringContainsString('<span dir="ltr">09:00</span>', $html, 'The closed session ends 09:00 Damascus.');
            $this->assertStringContainsString('action="'.route('staff.attendance-summaries.store').'"', $html);
            $this->assertStringContainsString('name="idempotency_key" value="'.str_repeat('k', 32).'"', $html);
            $this->assertStringContainsString(e(__('hr_workspace.summary.send')), $html);
        }
    }

    public function test_hr_home_says_unavailable_or_empty_instead_of_nobody(): void
    {
        $unavailable = $this->home(['snapshot' => 'unavailable']);
        $this->assertStringContainsString('data-hr-today="unavailable"', $unavailable);
        $this->assertStringNotContainsString('data-hr-on-duty-empty', $unavailable);
        $this->assertStringContainsString('action="'.route('staff.attendance-summaries.store').'"', $unavailable);

        $empty = $this->home(['snapshot' => $this->snapshot(['on_duty' => [], 'today' => [],
            'counts' => ['on_duty' => 0, 'people_today' => 0, 'open_today' => 0, 'closed_today' => 0, 'review_today' => 0]])]);
        $this->assertStringContainsString('data-hr-on-duty-empty', $empty);
        $this->assertStringContainsString('data-hr-activity-empty', $empty);
        $this->assertStringContainsString('data-hr-summaries-empty', $empty);
    }

    public function test_send_outcome_is_shown_with_the_download_of_that_snapshot(): void
    {
        session()->put('summary_result', ['id' => 41, 'replayed' => false, 'state' => 'failed', 'error' => 'recipient_unavailable']);
        $html = $this->home(['snapshot' => $this->snapshot()]);
        session()->forget('summary_result');
        $this->assertStringContainsString('data-summary-result="failed"', $html);
        $this->assertStringContainsString(e(__('hr_workspace.summary.errors.recipient_unavailable')), $html);
        $this->assertStringContainsString(e(route('staff.attendance-summaries.download', ['id' => 41, 'lang' => 'ar'])).'" data-auto-download', $html);
        $this->assertStringContainsString('js/hr-summary-download.js', $html);

        session()->put('summary_result', ['id' => 41, 'replayed' => true, 'state' => 'delivered', 'error' => null]);
        $replayed = $this->home(['snapshot' => $this->snapshot()]);
        session()->forget('summary_result');
        $this->assertStringContainsString(e(__('hr_workspace.summary.replayed')), $replayed);

        $plain = $this->home(['snapshot' => $this->snapshot()]);
        $this->assertStringNotContainsString('data-auto-download', $plain, 'A reload never downloads again.');
    }

    public function test_other_roles_keep_their_home_without_company_attendance(): void
    {
        foreach ([['employee', 'VISA'], ['department_head', 'RESERVATIONS'], ['hr', 'HR']] as [$role, $code]) {
            $html = view('staff.home', $this->shell($role, $code) + ['hrToday' => null])->render();
            $this->assertStringNotContainsString('data-hr-today', $html, $role);
            $this->assertStringNotContainsString(route('staff.attendance-summaries.store'), $html, $role);
        }
    }

    public function test_the_summary_file_marks_open_shifts_and_writes_text_never_formulas(): void
    {
        $files = new AttendanceExportFiles;
        $renderer = new AttendanceDaySummaryRenderer($files);
        $payload = $this->snapshot();
        $payload['today'][0]['name_ar'] = '=HYPERLINK("http://x","y")';
        foreach (['ar' => 'الدوام مفتوح', 'en' => 'Shift open'] as $locale => $open) {
            $path = $renderer->render($payload, $locale);
            try {
                $sheets = $this->read($path);
            } finally {
                $files->discard($path);
            }
            $this->assertFileDoesNotExist($path);
            $this->assertCount(3, $sheets, $locale);
            [$summary, $onDuty, $today] = array_values($sheets);
            $this->assertContains('2026-11-01 10:00 '.__('hr_workspace.file.damascus', [], $locale), array_merge(...$summary), $locale);
            $this->assertContains(2, array_merge(...$summary), 'Counts are numbers.');
            $this->assertSame($locale === 'ar' ? 'عامل الليل' : 'Night worker', $onDuty[1][1], $locale);
            $this->assertStringContainsString(__('hr_workspace.file.earlier_day', [], $locale), (string) $onDuty[1][6]);
            // Today: the closed row ends at 09:00, the open one is labelled and has no time.
            $this->assertSame('2026-11-01 09:00', $today[1][5], $locale);
            $this->assertSame($open, $today[2][5], $locale);
            if ($locale === 'ar') {
                $this->assertSame('=HYPERLINK("http://x","y")', $today[1][1], 'A typed name stays text.');
            }
        }
        $this->assertSame('caesar-attendance-summary-2026-11-01-2026-11-01-1000.xlsx', AttendanceDaySummaryRenderer::filename($payload));
    }

    public function test_the_mail_lists_who_is_on_duty_and_escapes_names(): void
    {
        $payload = $this->snapshot();
        $payload['on_duty'][1]['name_ar'] = 'سارة <b>الاصطناعية</b>';
        $content = app(AttendanceDaySummaryMail::class)->content($payload, 'ar');
        $this->assertSame(__('hr_workspace.mail.subject', ['date' => '2026-11-01'], 'ar'), $content['subject']);
        $this->assertStringContainsString(e('سارة <b>الاصطناعية</b>'), $content['html']);
        $this->assertStringNotContainsString('<b>الاصطناعية</b>', $content['html']);
        $this->assertStringContainsString('عامل الليل', $content['text']);
        $this->assertStringContainsString(__('hr_workspace.mail.intro', ['time' => '2026-11-01 10:00', 'name' => 'موظفة الموارد'], 'ar'), $content['text']);
        $this->assertStringContainsString('cid:caesar-logo', $content['html']);
        $this->assertStringContainsString('dir="rtl"', $content['html']);
        $english = app(AttendanceDaySummaryMail::class)->content($payload, 'en');
        $this->assertStringContainsString('Night worker', $english['text']);
        $this->assertStringContainsString('dir="ltr"', $english['html']);
    }

    public function test_owner_archive_is_read_only_with_each_delivery_state(): void
    {
        app()->setLocale('ar');
        $item = fn (int $id, string $state, ?string $error) => (object) ['id' => $id, 'work_date' => '2026-11-01', 'captured_at' => '2026-11-01 07:00:00.000000',
            'on_duty_count' => 2, 'people_count' => 3, 'delivery_state' => $state, 'state' => $state, 'delivery_error' => $error, 'requester_ar' => 'موظفة الموارد', 'requester_en' => 'HR officer'];
        $items = new LengthAwarePaginator([$item(2, 'failed', 'smtp_rejected'), $item(1, 'delivered', null)], 2, 25, 1, ['path' => '/owner/hr/summaries']);
        $html = view('owner.hr-summaries', OwnerController::presentation('ar', (object) ['id' => 1, 'display_name_ar' => 'المالك', 'display_name_en' => 'Owner',
            'account_code' => 'O-000001'], 'hr') + ['items' => $items, 'hrTab' => 'summaries', 'pageTitle' => 'x', 'languageUrl' => '/x', 'errors' => new ViewErrorBag])->render();
        $this->assertStringContainsString('data-owner-summary-state="failed"', $html);
        $this->assertStringContainsString(e(__('hr_workspace.summary.errors.smtp_rejected')), $html);
        $this->assertStringContainsString('data-owner-summary-state="delivered"', $html);
        $this->assertStringContainsString(e(route('owner.hr.summaries.download', ['id' => 2, 'lang' => 'ar'])), $html);
        $this->assertStringContainsString('2026-11-01 10:00', $html);
        $this->assertSame(1, preg_match_all('/<form[^>]*method="post"/', $html), 'Only the shell sign-out.');
        // The Owner's HR menu entry opens this area.
        $this->assertStringContainsString(route('owner.hr.summaries.index', ['lang' => 'ar']), $html);
    }

    /** @return array<string, list<list<mixed>>> every sheet's rows as plain values */
    private function read(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();

        return $sheets;
    }

    protected function tearDown(): void
    {
        session()->forget('summary_result');
        parent::tearDown();
    }

    public function test_local_time_and_names_fall_back_across_languages(): void
    {
        $this->assertSame('2026-11-01 09:00', AttendanceToday::local('2026-11-01 06:00:00.000000'));
        $this->assertSame('Only English', AttendanceToday::name(['name_ar' => '', 'name_en' => 'Only English'], 'name', 'ar'));
    }
}
