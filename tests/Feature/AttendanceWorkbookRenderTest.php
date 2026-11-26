<?php

namespace Tests\Feature;

use App\Attendance\Exports\AttendanceExportFiles;
use App\Attendance\Exports\AttendanceExportSnapshot;
use App\Attendance\Exports\AttendanceXlsxRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use SimpleXMLElement;
use Tests\TestCase;
use ZipArchive;

/**
 * HR-ATT-WORKBOOK over the real snapshot format and OpenSpout: a company workbook of named synthetic employee-days across a
 * month boundary renders a summary sheet and one sheet per department, each person's days then totals, with the daily
 * report's typed cells, unknown kept apart from zero, safe unique sheet names and literal hostile text. The capture itself
 * is AttendanceWorkbookExportTest's (MariaDB).
 */
class AttendanceWorkbookRenderTest extends TestCase
{
    private const HOSTILE = '=HYPERLINK("http://evil.test/x","click")';

    /** @var list<string> */
    private array $made = [];

    protected function tearDown(): void
    {
        $files = app(AttendanceExportFiles::class);
        foreach ($this->made as $path) {
            $files->discard($path);
        }
        parent::tearDown();
    }

    public static function locales(): array
    {
        return ['Arabic' => ['ar'], 'English' => ['en']];
    }

    #[DataProvider('locales')]
    public function test_a_summary_then_one_sheet_per_department_with_each_persons_days_and_totals(string $locale): void
    {
        $book = $this->xlsx($this->made[] = app(AttendanceXlsxRenderer::class)->render($this->company(), $locale));
        $t = fn (string $key, array $replace = []): string => __($key, $replace, $locale);
        $visas = $locale === 'ar' ? 'التأشيرات' : 'Visas';
        $tickets = $locale === 'ar' ? 'التذاكر' : 'Tickets';
        // Tabs follow their localized labels, so the order differs by language.
        $this->assertSame([$t('attendance_exports.sheets.summary'), ...($locale === 'ar' ? [$visas, $tickets] : [$tickets, $visas])], $book['names']);
        $tab = fn (string $name): array => $book['sheets'][array_search($name, $book['names'], true) + 1];
        foreach ($book['sheets'] as $sheet) {
            $this->assertSame($locale === 'ar', $sheet['rtl']);
        }
        $this->assertSame(['ySplit' => '1', 'topLeftCell' => 'A2', 'activePane' => 'bottomLeft', 'state' => 'frozen'], $book['sheets'][2]['pane']);

        // The summary: the period across the month boundary, then one line per department tab and the company total.
        $summary = $book['sheets'][1]['cells'];
        $facts = $this->labelled($summary);
        $this->assertSame(['s', $t('attendance_exports.workbook.period_value', ['start' => '2026-09-30', 'end' => '2026-10-01'])], $facts[$t('attendance_exports.period')]);
        $this->assertSame(['s', '6'], $facts[$t('attendance_exports.rows')]);
        $header = $this->row($summary, $t('attendance_ui.columns.department'));
        $this->assertSame(['s', $t('attendance_exports.workbook.sheet')], $summary['B'.$header]);
        // Tickets: Rana's exempt and proven missing days, and Omar's second day after his transfer.
        $row = $this->row($summary, $tickets);
        $this->assertGreaterThan($header, $row);
        $this->assertSame([['s', $tickets], ['s', $tickets], $this->tally(2), $this->tally(3), $this->duration(28800), $this->duration(0), $this->duration(57600),
            $this->duration(28800), $this->tally(0)], $this->numbers($summary, $row, 'ABCDEFGHI'));
        $this->assertSame([$this->tally(1), $this->tally(0), $this->tally(1), $this->tally(0), $this->tally(1), $this->tally(0), $this->tally(0)],
            $this->numbers($summary, $row, 'JKLMNOP'));
        // Visas: Samer's complete and short days, Omar's first day in a partial view: unsettled, so not in the settled sums.
        $this->assertSame([['s', $visas], $this->tally(2), $this->tally(3), $this->duration(61200), $this->duration(3600), $this->duration(57600),
            $this->duration(3600), $this->tally(1)], $this->numbers($summary, $this->row($summary, $visas), 'ACDEFGHI'));
        $this->assertSame([['s', $t('attendance_exports.workbook.all_departments')], $this->tally(3), $this->tally(6), $this->duration(90000), $this->tally(1)],
            $this->numbers($summary, $header + 3, 'ACDEI'));

        // Visas tab: Samer's two days then his totals, then Omar's day then his totals; every figure typed or undetermined.
        $visa = $tab($visas)['cells'];
        $this->assertSame(['s', $t('attendance_ui.columns.work_date')], $visa['A1']);
        $this->assertSame(['s', $t('attendance_ui.columns.person')], $visa['B1']);
        $samer = ($locale === 'ar' ? 'سامر' : 'Samer Probe').' · EMP-0007';
        $this->assertSame([$this->date('2026-09-30'), ['s', $samer], ['s', $visas]], $this->numbers($visa, 2, 'ABC'));
        $this->assertSame([$this->date('2026-10-01'), ['s', $samer]], $this->numbers($visa, 3, 'AB'));
        $this->assertSame([$this->duration(25200), $this->duration(28800), $this->duration(3600), $this->duration(0), ['s', $t('attendance_reports.statuses.deficit')]],
            $this->numbers($visa, 3, 'GHIJK'));
        $this->assertSame([['s', $t('attendance_exports.workbook.person_total', ['days' => 2])], ['s', $samer], $this->tally(2), $this->duration(54000),
            $this->duration(57600), $this->duration(3600), $this->duration(3600)], $this->numbers($visa, 4, 'ABFGHIJ'));
        $this->assertSame(['s', $t('attendance_reports.statuses.complete').' 1 · '.$t('attendance_reports.statuses.deficit').' 1'], $visa['K4']);
        $omar = ($locale === 'ar' ? 'عمر' : 'Omar Probe').' · EMP-0009';
        $this->assertSame([['s', $omar], ['s', $t('attendance_ui.undetermined')], ['s', $t('attendance_ui.undetermined')]], $this->numbers($visa, 5, 'BHI'));
        $this->assertSame([['s', $t('attendance_exports.workbook.person_total', ['days' => 1])], ['s', $omar], ['s', $t('attendance_ui.undetermined')],
            ['s', $t('attendance_ui.undetermined')]], $this->numbers($visa, 6, 'ABHI'));
        $this->assertSame(['1', '2', '3', '4', '5', '6'], $tab($visas)['rows']);

        // Tickets tab: Omar (EMP-0009) before Rana (EMP-0011) by account code; the exempt and missing days settle her totals.
        $ticket = $tab($tickets)['cells'];
        $this->assertSame([$this->date('2026-10-01'), ['s', $omar]], $this->numbers($ticket, 2, 'AB'));
        $rana = self::HOSTILE.' · EMP-0011';
        $this->assertSame([['s', $rana], ['s', $t('attendance_reports.statuses.exempt')]], $this->numbers($ticket, 4, 'BK'));
        $this->assertSame([['s', $rana], ['s', '—'], ['s', '—'], $this->duration(0), $this->duration(28800), $this->duration(28800)], $this->numbers($ticket, 5, 'BDEGHI'));
        $this->assertSame([['s', $t('attendance_exports.workbook.person_total', ['days' => 2])], $this->duration(0), $this->duration(28800), $this->duration(28800)],
            $this->numbers($ticket, 6, 'AGHI'));
        $this->assertSame(['s', $t('attendance_reports.statuses.no_registration').' 1 · '.$t('attendance_reports.statuses.exempt').' 1'], $ticket['K6']);
    }

    public function test_sheet_names_are_safe_unique_and_deterministic(): void
    {
        $tabs = [[5, 'Sales'], [6, 'Sales'], [7, 'sales'], [8, 'R&D: [Ops]/Q?*\\'], [9, "'Quoted'"], [10, str_repeat('Long department name ', 3)],
            [11, 'Summary'], [12, 'HISTORY'], [13, "\u{202E}Hidden\u{200F}\tTab\n"], [14, " '' "], [0, 'No department shown']];
        $names = AttendanceXlsxRenderer::sheetNames('Summary', $tabs);

        $this->assertSame(['Sales', 'Sales (6)', 'sales (7)', 'R&D- -Ops--Q---', 'Quoted', 'Long department name Long depar', 'Summary (11)',
            'HISTORY (12)', 'Hidden Tab', '#14', 'No department shown'], $names);
        $this->assertSame($names, AttendanceXlsxRenderer::sheetNames('Summary', $tabs));
        $this->assertSame(count($names), count(array_unique(array_map('mb_strtolower', $names))));
        foreach ($names as $name) {
            $this->assertLessThanOrEqual(31, mb_strlen($name));
            $this->assertDoesNotMatchRegularExpression('/[\\\\\/?*:\[\]]|\A\'|\'\z|\A\s|\s\z/u', $name);
        }
        // A collision suffix still fits 31 characters; a taken suffix gets a counter.
        $this->assertSame(['ABCDEFGHIJKLMNOPQRSTUVWXYZ01234', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0 (2)', 'ABCDEFGHIJKLMNOPQRSTUVWXY (2-1)'],
            AttendanceXlsxRenderer::sheetNames('Summary', [[1, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'], [2, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'],
                [2, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789']]));
    }

    public function test_same_name_and_invalid_department_names_render_as_valid_sheets_without_formulas(): void
    {
        $departments = [5 => ['id' => 5, 'code' => 'S1', 'name_ar' => 'المبيعات', 'name_en' => 'Sales', 'status' => 'active'],
            6 => ['id' => 6, 'code' => 'S2', 'name_ar' => 'المبيعات', 'name_en' => 'Sales', 'status' => 'active'],
            8 => ['id' => 8, 'code' => 'RD', 'name_ar' => 'بحث', 'name_en' => self::HOSTILE.' [R&D]', 'status' => 'active']];
        $rows = [];
        foreach ([5, 6, 8] as $index => $department) {
            $rows[] = $this->day(20 + $index, 'Synthetic '.$index, '2026-10-01', 'complete', 28800, 28800, $department, $departments[$department]);
        }
        $xlsx = $this->made[] = app(AttendanceXlsxRenderer::class)->render($this->snapshot($rows, '2026-10-01', '2026-10-01'), 'en');

        $this->assertSame(['Summary', '=HYPERLINK("http---evil.test-x"', 'Sales', 'Sales (6)'], $this->xlsx($xlsx)['names']);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($xlsx, ZipArchive::RDONLY));
        for ($index = 0; $index < $zip->numFiles; $index++) {
            foreach (['<f>', '<f ', '<hyperlink', 'TargetMode="External"'] as $absent) {
                $this->assertStringNotContainsString($absent, $zip->getFromIndex($index), $zip->getNameIndex($index));
            }
        }
        $zip->close();
    }

    public function test_an_empty_period_is_one_summary_sheet_saying_so(): void
    {
        $book = $this->xlsx($this->made[] = app(AttendanceXlsxRenderer::class)->render($this->snapshot([], '2026-10-01', '2026-10-31', null), 'en'));

        $this->assertSame(['Summary'], $book['names']);
        $this->assertContains(['s', __('attendance_exports.workbook.empty', [], 'en')], $book['sheets'][1]['cells']);
    }

    /**
     * Two departments over 2026-09-30 and 2026-10-01: Samer (Visas) complete then short; Omar (Visas, then Tickets after a
     * transfer) a partial view then complete; Rana (Tickets, hostile name) exempt then proven missing.
     */
    private function company(): string
    {
        $visas = ['id' => 3, 'code' => 'VISA', 'name_ar' => 'التأشيرات', 'name_en' => 'Visas', 'status' => 'active'];
        $tickets = ['id' => 4, 'code' => 'TKT', 'name_ar' => 'التذاكر', 'name_en' => 'Tickets', 'status' => 'active'];
        $samer = $this->day(7, 'Samer Probe', '2026-09-30', 'complete', 28800, 28800, 3, $visas, 'سامر', 3600);
        $omar = $this->day(9, 'Omar Probe', '2026-09-30', 'partial_view', 7200, null, 3, $visas, 'عمر');
        $rana = $this->day(11, self::HOSTILE, '2026-09-30', 'exempt', 0, 0, 4, $tickets);
        $rana['day']['proven_department_id'] = 4;

        return $this->snapshot([$samer, $omar, $rana, $this->day(7, 'Samer Probe', '2026-10-01', 'deficit', 25200, 28800, 3, $visas, 'سامر'),
            $this->day(9, 'Omar Probe', '2026-10-01', 'complete', 28800, 28800, 4, $tickets, 'عمر'),
            ['day' => ['proven_department_id' => 4] + $this->day(11, self::HOSTILE, '2026-10-01', 'no_registration', 0, 28800, 4, $tickets)['day'],
                'names' => $rana['names']]], '2026-09-30', '2026-10-01');
    }

    private function snapshot(array $rows, string $start, string $end, ?string $through = 'end'): string
    {
        $meta = ['kind' => 'workbook', 'start' => $start, 'end' => $end, 'through_work_date' => $through === 'end' ? $end : $through, 'reader' => 'hr',
            'department_id' => null, 'read_at_utc' => '2026-10-06 07:00:00.000000', 'exported_by' => ['id' => 2, 'account_code' => 'HR-0002',
                'display_name_ar' => 'هالة', 'display_name_en' => 'Hala Probe'], 'scope_department' => null];

        return $this->made[] = app(AttendanceExportSnapshot::class)->write('workbook', function (callable $put) use ($rows, $meta): array {
            foreach ($rows as $row) {
                $put($row);
            }

            return $meta + ['rows' => count($rows)];
        });
    }

    /** One daily row; a known requirement settles the shortfall from the recorded regular time, a regular time adds one session. */
    private function day(int $id, string $name, string $date, string $status, int $regular, ?int $required, int $department, array $names,
        ?string $arabic = null, int $overtime = 0): array
    {
        $deficit = $required === null ? null : max(0, $required - $regular);
        $start = $date.' 05:00:00.000000';
        $sessions = $regular === 0 ? [] : [['id' => $id * 100 + (int) substr($date, -2), 'user_id' => $id, 'department_id' => $department, 'work_date' => $date,
            'session_type' => 'regular', 'status' => 'completed', 'opened_at_utc' => $start, 'closed_at_utc' => $date.' 13:00:00.000000', 'auto_closed' => false,
            'version' => 1, 'approved_seconds' => $regular, 'adjusted' => false, 'original_work_date' => $date, 'original_opened_at_utc' => $start,
            'original_closed_at_utc' => $date.' 13:00:00.000000', 'auto_closed_at_utc' => null]];

        return ['day' => ['status' => $status, 'user_id' => $id, 'work_date' => $date, 'day_closed' => true, 'requirement_known' => $required !== null,
            'required_regular_seconds' => $required, 'day_exempt' => $required === null ? null : $status === 'exempt', 'proven_department_id' => null,
            'regular_seconds' => $regular, 'overtime_seconds' => $overtime, 'remaining_regular_seconds' => $deficit, 'regular_deficit_seconds' => $deficit,
            'open_sessions' => 0, 'pending_review_sessions' => 0, 'sessions' => $sessions],
            'names' => ['user' => ['id' => $id, 'account_code' => sprintf('EMP-%04d', $id), 'display_name_ar' => $arabic ?? $name, 'display_name_en' => $name],
                'departments' => [$department => $names]]];
    }

    /** Sheet names, and each sheet's cells (['s', text] or ['n', value, format]), row numbers, right-to-left flag and pane. */
    private function xlsx(string $path): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::RDONLY));
        $styles = new SimpleXMLElement($zip->getFromName('xl/styles.xml'));
        $formats = [0 => 'General', 1 => '0'];
        foreach ($styles->numFmts->numFmt as $format) {
            $formats[(int) $format['numFmtId']] = (string) $format['formatCode'];
        }
        $xfs = [];
        foreach ($styles->cellXfs->xf as $xf) {
            $xfs[] = $formats[(int) $xf['numFmtId']] ?? 'builtin '.$xf['numFmtId'];
        }
        $book = ['names' => [], 'sheets' => []];
        foreach ((new SimpleXMLElement($zip->getFromName('xl/workbook.xml')))->sheets->sheet as $sheet) {
            $book['names'][] = (string) $sheet['name'];
        }
        foreach (array_keys($book['names']) as $index) {
            $sheet = new SimpleXMLElement($zip->getFromName('xl/worksheets/sheet'.($index + 1).'.xml'));
            $cells = [];
            $rows = [];
            foreach ($sheet->sheetData->row as $row) {
                $rows[] = (string) $row['r'];
                foreach ($row->c as $cell) {
                    $cells[(string) $cell['r']] = (string) $cell['t'] === 'inlineStr' ? ['s', (string) $cell->is->t] : ['n', (string) $cell->v, $xfs[(int) $cell['s']]];
                }
            }
            $view = $sheet->sheetViews->sheetView;
            $pane = [];
            foreach ($view->pane->attributes() ?? [] as $name => $value) {
                $pane[$name] = (string) $value;
            }
            $book['sheets'][$index + 1] = ['cells' => $cells, 'rows' => $rows, 'rtl' => in_array((string) $view['rightToLeft'], ['1', 'true'], true),
                'pane' => $pane === [] ? null : $pane];
        }
        $zip->close();

        return $book;
    }

    /** Label (column A) to value cell (column B). */
    private function labelled(array $cells): array
    {
        $labelled = [];
        foreach ($cells as $ref => $cell) {
            if (preg_match('/\AA(\d+)\z/', $ref, $row) === 1 && isset($cells['B'.$row[1]])) {
                $labelled[$cell[1]] = $cells['B'.$row[1]];
            }
        }

        return $labelled;
    }

    /** The row number whose column A shows $text. */
    private function row(array $cells, string $text): int
    {
        foreach ($cells as $ref => $cell) {
            if (preg_match('/\AA(\d+)\z/', $ref, $row) === 1 && $cell === ['s', $text]) {
                return (int) $row[1];
            }
        }
        $this->fail('No row shows '.$text);
    }

    private function numbers(array $cells, int $row, string $columns): array
    {
        return array_map(fn (string $column): array => ($cell = $cells[$column.$row])[0] === 'n' ? ['n', round((float) $cell[1], 9), $cell[2]] : $cell, str_split($columns));
    }

    private function duration(int $seconds): array
    {
        return ['n', round($seconds / 86400, 9), '[h]:mm'];
    }

    private function tally(int $count): array
    {
        return ['n', (float) $count, '0'];
    }

    private function date(string $date): array
    {
        return ['n', round((strtotime($date.' 00:00 UTC') - strtotime('1899-12-30 00:00 UTC')) / 86400, 9), 'yyyy-mm-dd'];
    }
}
