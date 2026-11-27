<?php

namespace Tests\Feature;

use App\Attendance\Exports\AttendanceWorkbookExport;
use App\Attendance\Exports\AttendanceXlsxRenderer;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use Tests\Support\AttendanceExportTestCase;
use ZipArchive;

/**
 * HR-ATT-WORKBOOK over real logins, real clock commands and MariaDB: HR and the Owner each get the same company workbook of a
 * custom period across a month boundary straight from their own request, nothing is queued or kept for anyone else, and a
 * head or an Employee is refused at the service and on the screens.
 */
class AttendanceWorkbookExportTest extends AttendanceExportTestCase
{
    public function test_hr_and_the_owner_get_the_company_workbook_and_nothing_is_kept_or_shared(): void
    {
        $this->recorder();
        $tickets = $this->department('TKT');
        $this->member('hr', 'hr', $this->department('HR'));
        $this->member('agent', 'employee', $tickets);
        $this->worked('staff', 'agent');
        $before = $this->listing();
        $workbooks = app(AttendanceWorkbookExport::class);
        $input = ['mode' => 'custom', 'start' => '2026-09-30', 'end' => '2026-10-04', 'locale' => 'en'];

        $hr = $workbooks->generate($this->actors['hr']['session'], false, $input);
        $owner = $workbooks->generate($this->session, true, ['mode' => 'monthly', 'month' => '2026-10', 'locale' => 'en']);
        try {
            $this->assertSame('caesar-attendance-workbook-2026-09-30-to-2026-10-04.xlsx', $hr['name']);
            $this->assertSame('caesar-attendance-workbook-2026-10-01-to-2026-10-31.xlsx', $owner['name']);
            $labels = $this->database->table('departments')->whereIn('id', [$this->staff['department'], $tickets])->orderBy('id')->get()
                ->map(fn (object $row): array => [(int) $row->id, $row->name_en ?: $row->code])->all();
            usort($labels, fn (array $a, array $b): int => [$a[1], $a[0]] <=> [$b[1], $b[0]]);
            $names = ['Summary', ...AttendanceXlsxRenderer::sheetNames('Summary', $labels)];
            foreach ([$hr, $owner] as $file) {
                [$sheets, $text] = $this->book($file['path']);
                // The summary, then one tab per worker's department (the helper names every department alike).
                $this->assertSame($names, $sheets);
                $this->assertStringContainsString($this->actors['agent']['code'], $text);
                $this->assertStringContainsString($this->staff['account_code'], $text);
            }
        } finally {
            unlink($hr['path']);
            unlink($owner['path']);
        }
        // Generated within the request: no export request, file row or notice for anyone, and no file left behind.
        $this->assertSame(0, $this->database->table('attendance_export_requests')->count());
        $this->assertSame(0, $this->database->table('attendance_export_files')->count());
        $this->assertSame($before, $this->listing());
    }

    public function test_other_roles_and_invalid_periods_are_refused(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->member('lead', 'department_head', $this->staff['department']);
        $this->worked('staff');
        $before = $this->listing();
        $workbooks = app(AttendanceWorkbookExport::class);
        $month = ['mode' => 'monthly', 'month' => '2026-10', 'locale' => 'ar'];

        $this->forbidden(fn () => $workbooks->generate($this->actors['staff']['session'], false, $month));
        $this->forbidden(fn () => $workbooks->generate($this->actors['lead']['session'], false, $month));
        foreach ([
            ['mode' => 'custom', 'start' => '2026-10-04', 'end' => '2026-10-03', 'locale' => 'en'],
            ['mode' => 'custom', 'start' => '2026-09-01', 'end' => '2026-10-02', 'locale' => 'en'],
            ['mode' => 'custom', 'start' => '2026-02-30', 'end' => '2026-03-01', 'locale' => 'en'],
            ['mode' => 'monthly', 'month' => '2026-13', 'locale' => 'en'],
            $month + ['user_id' => $this->staff['id']],
            ['mode' => 'monthly', 'month' => '2026-10', 'locale' => 'fr'],
        ] as $input) {
            try {
                $workbooks->generate($this->actors['hr']['session'], false, $input);
                $this->fail('An invalid workbook period must be refused.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('workbook', $error->errors());
            }
        }
        $this->assertSame($before, $this->listing());
    }

    public function test_the_exports_screen_offers_the_workbook_to_hr_and_the_owner_only(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->worked('staff');
        $this->enableHttp();
        $login = fn (string $code) => $this->httpRequest('/login?lang=en', ['account_code' => $code, 'password' => self::PASSWORD])
            ->assertRedirect(route('staff.home', ['lang' => 'en']));
        $this->httpRequest('/login?lang=en')->assertOk();
        $login($this->staff['account_code']);
        $this->httpRequest('/staff/attendance/exports?lang=en')->assertOk()->assertDontSee('data-attendance-workbook', false);
        $this->httpRequest('/staff/attendance/exports/workbook?lang=en', ['mode' => 'monthly', 'month' => '2026-10'])->assertForbidden();

        $this->httpRequest('/staff/logout?lang=en', [])->assertRedirect(route('login', ['lang' => 'en']));
        $login($this->actors['hr']['code']);
        $this->httpRequest('/staff/attendance/report?lang=en&work_date=2026-10-04')->assertOk()->assertSee('data-attendance-workbook-link', false);
        $this->httpRequest('/staff/attendance/exports?lang=en')->assertOk()->assertSee('data-attendance-workbook', false)
            ->assertSee(e(route('staff.attendance.exports.workbook', ['lang' => 'en'])), false);
        $this->httpRequest('/staff/attendance/exports/workbook?lang=en', ['mode' => 'custom', 'start' => '2026-10-05', 'end' => '2026-10-01'])
            ->assertRedirect(route('staff.attendance.exports.index', ['lang' => 'en']).'#attendance-workbook');
        $this->httpRequest('/staff/attendance/exports?lang=en')->assertSee(__('attendance_exports.workbook.period_invalid', ['days' => 31], 'en'))
            ->assertSee('value="2026-10-05"', false);
        $download = $this->httpRequest('/staff/attendance/exports/workbook?lang=en', ['mode' => 'custom', 'start' => '2026-09-30', 'end' => '2026-10-04'])->assertOk();
        $this->assertStringContainsString('attachment; filename=caesar-attendance-workbook-2026-09-30-to-2026-10-04.xlsx', (string) $download->headers->get('Content-Disposition'));
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $download->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));
        $this->assertSame(0, $this->database->table('attendance_export_requests')->count());

        $this->httpRequest('/staff/logout?lang=en', [])->assertRedirect(route('login', ['lang' => 'en']));
        $this->signInHttp();
        $this->httpRequest('/owner/attendance/exports?lang=en')->assertOk()->assertSee('data-attendance-workbook', false);
        $this->httpRequest('/owner/attendance/exports/workbook?lang=en', ['mode' => 'monthly', 'month' => '2026-10'])->assertOk();
        // The staff route is not the Owner's.
        $this->httpRequest('/staff/attendance/exports/workbook?lang=en', ['mode' => 'monthly', 'month' => '2026-10'])->assertRedirect();
    }

    /** @return array{list<string>, string} the sheet names and every inline text of the workbook */
    private function book(string $path): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::RDONLY));
        $names = [];
        foreach ((new SimpleXMLElement($zip->getFromName('xl/workbook.xml')))->sheets->sheet as $sheet) {
            $names[] = (string) $sheet['name'];
        }
        $text = '';
        for ($index = 1; $index <= count($names); $index++) {
            $text .= implode("\n", array_map('strval', (new SimpleXMLElement($zip->getFromName('xl/worksheets/sheet'.$index.'.xml')))->xpath('//*[local-name()="t"]')))."\n";
        }
        $zip->close();

        return [$names, $text];
    }
}
