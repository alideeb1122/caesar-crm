<?php

namespace Tests\Feature;

use App\Attendance\Exports\AttendanceExportFiles;
use App\Attendance\Exports\AttendanceExportSnapshot;
use App\Attendance\Exports\AttendancePdfRenderer;
use App\Attendance\Exports\AttendanceXlsxRenderer;
use App\Attendance\Exports\DeniedPdfAssets;
use Mpdf\Exception\AssetFetchingException;
use Mpdf\PsrHttpMessageShim\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;
use SimpleXMLElement;
use Tests\TestCase;
use Throwable;
use ZipArchive;

/**
 * ATT6-RENDER over the real libraries and real files: one verified snapshot renders to a PDF (parsed back with FPDI) and an
 * XLSX (unzipped and read as XML) with the screens' columns, typed figures, unknown kept apart from zero, regular apart from
 * overtime, hostile text kept literal and nothing fetched. Snapshots are named synthetic fixtures fed through the one format
 * writer; the capture itself is ATT6-DATA's tested read. Set ATT6_RENDER_SAMPLES=1 to keep review samples in a new temp dir.
 */
class AttendanceExportRenderTest extends TestCase
{
    private const HOSTILE_EN = '=HYPERLINK("http://evil.test/x","click")';

    private const HOSTILE_AR = '+SUM(1,2)';

    private const MARKUP = '<img src="http://evil.test/p.png"><b>{PAGENO}</b>';

    /** @var list<string> export files this test created, discarded one by one */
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
    public function test_the_daily_pdf_shows_the_screen_columns_and_keeps_hostile_text_literal(string $locale): void
    {
        $pdf = $this->made[] = app(AttendancePdfRenderer::class)->render($this->daily(), $locale);
        [$pages, $raw] = $this->pdf($pdf);

        $this->assertCount(1, $pages);
        $this->assertGreaterThan($pages[0]['size'][1], $pages[0]['size'][0], 'The daily table is A4 landscape.');
        $this->assertStringContainsString('/BaseFont /MPDFAA+IBMPlexSansArabic-Regular', $raw);
        $this->assertStringContainsString('IBMPlexSansArabic-Bold', $raw);
        // The logo is the only image (its colour and alpha planes); no link, URI, script or embedded file.
        $this->assertSame(2, substr_count($raw, '/Subtype /Image'));
        foreach (['/URI', '/Launch', '/JavaScript', '/EmbeddedFile', '/GoToR', 'evil.test'] as $absent) {
            $this->assertStringNotContainsString($absent, $raw);
        }
        $this->assertSame($locale === 'ar' ? 'التقرير اليومي' : 'Daily report', $this->info($raw, 'Title'));
        $this->assertShown(['EMP-0007', 'HR-0002', 'EMP-0008', 'EMP-0009', '2026-10-04 08:00', '2026-10-04 18:00', '2026-10-06', '10:00:00', '#9', '{PAGENO}', 'http://evil.test/p.png'], $pages[0]);
        if ($locale === 'en') {
            // The facts table is a right-to-left paragraph in Arabic, where the read date and time are two runs in visual order.
            $this->assertShown(['2026-10-06 10:00:00', 'Caesar Road', 'Daily report', 'Hala Probe · HR-0002 · Human resources', 'Whole company', 'Samer Probe · EMP-0007', 'Visas',
                '9 h 00 min', '8 h 00 min', '0 h 00 min', '1 h 00 min', '2 h 00 min', 'Undetermined', 'Not ended yet', 'Complete · Corrected',
                'Partial department view', 'No registration', 'Unknown', self::HOSTILE_EN.' · EMP-0008', self::MARKUP.' · EMP-0009', 'Page 1 of 1',
                'Person', 'First in', 'Last out', 'Sessions', 'Regular time', 'Required regular time', 'Regular shortfall', 'Overtime', 'Status'], $pages[0]);
        }
    }

    #[DataProvider('locales')]
    public function test_the_daily_xlsx_types_figures_and_writes_every_name_as_a_literal_string(string $locale): void
    {
        $xlsx = $this->made[] = app(AttendanceXlsxRenderer::class)->render($this->daily(), $locale);
        $book = $this->xlsx($xlsx);
        $details = $book['sheets'][2]['cells'];
        $t = fn (string $key): string => __($key, [], $locale);

        $this->assertSame([$t('attendance_exports.sheets.summary'), $t('attendance_exports.sheets.details')], $book['names']);
        $this->assertSame([$locale === 'ar', $locale === 'ar'], [$book['sheets'][1]['rtl'], $book['sheets'][2]['rtl']]);
        $this->assertSame(['ySplit' => '1', 'topLeftCell' => 'A2', 'activePane' => 'bottomLeft', 'state' => 'frozen'], $book['sheets'][2]['pane']);
        $this->assertCount(5, $book['sheets'][2]['rows']);
        $this->assertSame(['s', $t('attendance_ui.columns.person')], $details['A1']);
        // The worked day: a typed count, durations as day fractions in [h]:mm, Damascus times as real dates.
        $this->assertSame(['s', ($locale === 'ar' ? 'سامر' : 'Samer Probe').' · EMP-0007'], $details['A2']);
        $this->assertSame(['s', $locale === 'ar' ? 'التأشيرات' : 'Visas'], $details['B2']);
        $this->assertSame([$this->date('2026-10-04 08:00', 'yyyy-mm-dd hh:mm'), $this->date('2026-10-04 18:00', 'yyyy-mm-dd hh:mm'), $this->tally(2)],
            [$this->number($details['C2']), $this->number($details['D2']), $this->number($details['E2'])]);
        $this->assertSame([$this->duration(32400), $this->duration(28800), $this->duration(0), $this->duration(3600)], $this->numbers($details, 2, 'FGHI'));
        $this->assertSame(['s', $t('attendance_reports.statuses.complete').' · '.$t('attendance_reports.adjusted')], $details['J2']);
        // The partial view: the hostile name is literal text; unknown requirement and shortfall are text, never zero.
        $this->assertSame(['s', ($locale === 'ar' ? self::HOSTILE_AR : self::HOSTILE_EN).' · EMP-0008'], $details['A3']);
        $this->assertSame([['s', '#9'], ['s', $t('attendance_reports.still_open')]], [$details['B3'], $details['D3']]);
        $this->assertSame([$this->duration(7200), ['s', $t('attendance_ui.undetermined')], ['s', $t('attendance_ui.undetermined')], $this->duration(0)],
            $this->numbers($details, 3, 'FGHI'));
        // The proven missing day: nothing recorded, a real eight-hour shortfall, no first-in or last-out.
        $this->assertSame([['s', self::MARKUP.' · EMP-0009'], ['s', '—'], ['s', '—'], $this->tally(0)], $this->numbers($details, 4, 'ACDE'));
        $this->assertSame([$this->duration(0), $this->duration(28800), $this->duration(28800)], $this->numbers($details, 4, 'FGH'));
        $this->assertSame(['s', $t('attendance_ui.unknown')], $details['A5']);
        $summary = $this->labelled($book['sheets'][1]['cells']);
        $this->assertSame(['s', ($locale === 'ar' ? 'هالة' : 'Hala Probe').' · HR-0002 · '.$t('attendance_exports.readers.hr')], $summary[$t('attendance_exports.exported_by')]);
        $this->assertSame([['s', '2026-10-04'], ['s', '2026-10-06 10:00:00'], ['s', '4']],
            [$summary[$t('attendance_ui.columns.work_date')], $summary[$t('attendance_exports.read_at')], $summary[$t('attendance_exports.rows')]]);
    }

    #[DataProvider('locales')]
    public function test_the_month_keeps_unknown_totals_and_overtime_apart_in_both_files(string $locale): void
    {
        $snapshot = $this->month();
        $pdf = $this->made[] = app(AttendancePdfRenderer::class)->render($snapshot, $locale);
        $xlsx = $this->made[] = app(AttendanceXlsxRenderer::class)->render($snapshot, $locale);
        $t = fn (string $key): string => __($key, [], $locale);
        [$pages, $raw] = $this->pdf($pdf);

        $this->assertCount(1, $pages);
        $this->assertLessThan($pages[0]['size'][1], $pages[0]['size'][0], 'The month is A4 portrait.');
        $this->assertSame($locale === 'ar' ? 'التقرير الشهري' : 'Monthly report', $this->info($raw, 'Title'));
        $this->assertShown(['2026-10-01', '2026-10-02', '2026-10-03', 'EMP-0007', 'HR-0002'], $pages[0]);
        if ($locale === 'en') {
            $this->assertShown(['Total required', 'Total shortfall', 'Undetermined', '2 of 3 settled, 1 unknown', 'Required on settled days', '16 h 00 min',
                '8 h 00 min', '1 h 00 min', 'Up to work day 2026-10-03', 'Samer Probe · EMP-0007', 'No visible record, requirement unknown'], $pages[0]);
        }

        $book = $this->xlsx($xlsx);
        $summary = $this->labelled($book['sheets'][1]['cells']);
        $this->assertSame([['s', $t('attendance_ui.undetermined')], ['s', $t('attendance_ui.undetermined')]],
            [$summary[$t('attendance_reports.required_total')], $summary[$t('attendance_reports.deficit_total')]]);
        $this->assertSame([$this->duration(57600), $this->duration(28800), $this->duration(28800), $this->duration(3600)], array_map(fn (string $key): array => $this->number($summary[$t($key)]),
            ['attendance_reports.required_known', 'attendance_reports.deficit_known', 'attendance_ui.regular_total', 'attendance_ui.overtime_total']));
        $this->assertSame([$this->tally(2), $this->tally(1), $this->tally(1), $this->tally(0), $this->tally(1)], array_map(fn (string $key): array => $this->number($summary[$t($key)]),
            ['attendance_reports.required_days', 'attendance_reports.not_recorded_days', 'attendance_reports.statuses.no_visible_record', 'attendance_reports.statuses.exempt', 'attendance_reports.auto_closed']));
        $this->assertSame(['s', ($locale === 'ar' ? 'سامر' : 'Samer Probe').' · EMP-0007'], $summary[$t('attendance_ui.columns.person')]);
        $days = $book['sheets'][2]['cells'];
        $this->assertSame([$this->date('2026-10-01 00:00', 'yyyy-mm-dd'), ['s', $t('attendance_reports.statuses.complete')], $this->duration(28800), $this->duration(0),
            $this->duration(3600), $this->tally(2)], $this->numbers($days, 2, 'ABCDEF'));
        $this->assertSame([$this->duration(0), ['s', $t('attendance_ui.undetermined')], $this->duration(0)], $this->numbers($days, 3, 'CDE'));
        $this->assertSame($this->duration(28800), $this->number($days['D4']));
    }

    public function test_the_xlsx_has_no_formula_hyperlink_macro_or_external_part(): void
    {
        $xlsx = $this->made[] = app(AttendanceXlsxRenderer::class)->render($this->daily(), 'en');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($xlsx, ZipArchive::RDONLY));
        $parts = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $parts[$zip->getNameIndex($index)] = $zip->getFromIndex($index);
        }
        $zip->close();

        $this->assertArrayHasKey('xl/worksheets/sheet2.xml', $parts);
        foreach ($parts as $name => $content) {
            $this->assertDoesNotMatchRegularExpression('/vbaProject|externalLink|activeX|embeddings|media\/|charts|\.bin$/i', $name);
            // OpenSpout always writes a comments part and its VML drawing per sheet; they must stay empty.
            if (str_contains($name, 'comments') || str_ends_with($name, '.vml')) {
                $this->assertMatchesRegularExpression('/\Axl\/(comments\d+\.xml|drawings\/vmlDrawing\d+\.vml)\z/', $name);
                $this->assertDoesNotMatchRegularExpression('/<comment[\s>]|<v:shape[\s>]|<x:ClientData/', $content, $name);
            }
            if (str_ends_with($name, '.rels')) {
                preg_match_all('/Target="([^"]*)"/', $content, $targets);
                foreach ($targets[1] as $target) {
                    $this->assertDoesNotMatchRegularExpression('/:|\A\/|\.\.\/\.\./', $target, $name);
                }
            }
            foreach (['<f>', '<f ', '<hyperlink', 'TargetMode="External"', 'macroEnabled'] as $absent) {
                $this->assertStringNotContainsString($absent, $content, $name);
            }
        }
        $this->assertStringContainsString('=HYPERLINK(&quot;http://evil.test/x&quot;,&quot;click&quot;)', $parts['xl/worksheets/sheet2.xml']);
        $this->assertStringContainsString('&lt;img src=&quot;http://evil.test/p.png&quot;&gt;', $parts['xl/worksheets/sheet2.xml']);
    }

    public function test_many_rows_paginate_with_a_repeated_header_and_nothing_clipped(): void
    {
        $rows = [];
        for ($index = 1; $index <= 450; $index++) {
            $rows[] = $this->person(1000 + $index, 'Long Synthetic Employee Name Number '.$index.' With Several Family Names', 'complete', 32400, 0);
        }
        $snapshot = $this->snapshot('daily', $rows, $this->dailyMeta());
        $pdf = $this->made[] = app(AttendancePdfRenderer::class)->render($snapshot, 'en');
        $xlsx = $this->made[] = app(AttendanceXlsxRenderer::class)->render($snapshot, 'en');
        [$pages] = $this->pdf($pdf);

        $this->assertGreaterThan(10, count($pages));
        $all = ['text' => implode('', array_column($pages, 'text'))];
        $this->assertShown(array_map(fn (int $index): string => 'Number '.$index.' With Several Family Names · EMP-'.(1000 + $index), range(1, 450)), $all);
        foreach ($pages as $number => $page) {
            $this->assertShown(['Page '.($number + 1).' of '.count($pages)], $page);
            if ($number < count($pages) - 1) {
                $this->assertShown(['Required regular time'], $page);
            }
        }
        $this->assertCount(451, $this->xlsx($xlsx)['sheets'][2]['rows']);
    }

    public static function corruptions(): array
    {
        return [
            'a changed row byte' => [fn (string $bytes): string => preg_replace('/"regular_seconds":32400/', '"regular_seconds":32401', $bytes, 1)],
            'a removed trailer' => [fn (string $bytes): string => substr($bytes, 0, strrpos(rtrim($bytes, "\n"), "\n") + 1)],
            'a cut last line' => [fn (string $bytes): string => substr($bytes, 0, -1)],
            'an appended row' => [fn (string $bytes): string => $bytes.'{"row":{}}'."\n"],
            'a removed row' => [fn (string $bytes): string => preg_replace('/\A(.*?\n).*?\n/s', '$1', $bytes)],
            'another header' => [fn (string $bytes): string => str_replace('"version":1', '"version":2', $bytes)],
            'an empty file' => [fn (string $bytes): string => ''],
        ];
    }

    #[DataProvider('corruptions')]
    public function test_an_altered_snapshot_renders_nothing_and_leaves_other_files_alone(callable $corrupt): void
    {
        $snapshot = $this->daily();
        file_put_contents($snapshot, $corrupt(file_get_contents($snapshot)));
        $kept = $this->kept();
        $before = $this->listing();

        $this->refusedWith('Not a complete attendance export snapshot.', fn () => app(AttendanceExportSnapshot::class)->meta($snapshot));
        $this->refusedWith('Not a complete attendance export snapshot.', fn () => app(AttendancePdfRenderer::class)->render($snapshot, 'en'));
        $this->refusedWith('Not a complete attendance export snapshot.', fn () => app(AttendanceXlsxRenderer::class)->render($snapshot, 'ar'));
        $this->assertSame($before, $this->listing());
        $this->assertSame('kept bytes', file_get_contents($kept));
    }

    public function test_only_owned_snapshots_are_read_and_a_changed_hash_fails_at_the_end(): void
    {
        $snapshots = app(AttendanceExportSnapshot::class);
        $files = app(AttendanceExportFiles::class);
        $snapshot = $this->daily();
        $outside = tempnam(sys_get_temp_dir(), 'att6');
        copy($snapshot, $outside);
        try {
            $this->refusedWith('Not an attendance export file.', fn () => $snapshots->meta($outside));
            $this->refusedWith('Not an attendance export file.', fn () => $snapshots->meta($files->directory().DIRECTORY_SEPARATOR.str_repeat('a', 32).'.jsonl'));
            $this->refusedWith('Not an attendance export file.', fn () => $snapshots->meta($files->directory().DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR
                .basename($files->directory()).DIRECTORY_SEPARATOR.basename($snapshot)));
            $this->refusedWith('Not an attendance export file.', fn () => app(AttendancePdfRenderer::class)->render($outside, 'en'));
            $this->assertFileExists($outside);
        } finally {
            unlink($outside);
        }
        $meta = $snapshots->meta($snapshot);
        $this->assertSame(['daily', 4, 64], [$meta['kind'], $meta['rows'], strlen($meta['sha256'])]);
        $this->assertCount(4, iterator_to_array($snapshots->rows($snapshot, $meta['sha256'])));
        $this->refusedWith('The attendance export snapshot changed while it was read.', fn () => iterator_to_array($snapshots->rows($snapshot, str_repeat('0', 64))));
    }

    public function test_a_failed_render_or_capture_removes_only_its_own_partial_file(): void
    {
        // A row the snapshot accepts but the projection cannot show fails the render after its output was reserved.
        $broken = $this->snapshot('daily', [['day' => ['status' => 'complete']]], $this->dailyMeta());
        $kept = $this->kept();
        $before = $this->listing();
        foreach ([AttendancePdfRenderer::class, AttendanceXlsxRenderer::class] as $renderer) {
            $this->refusedWith('Undefined array key "names"', fn () => app($renderer)->render($broken, 'en'));
            $this->assertSame($before, $this->listing());
        }

        $snapshots = app(AttendanceExportSnapshot::class);
        $this->refusedWith('The producer failed.', fn () => $snapshots->write('daily', function (callable $put): array {
            $put(['day' => [], 'names' => []]);
            throw new RuntimeException('The producer failed.');
        }));
        $this->refusedWith('The attendance export capture does not match its rows.', fn () => $snapshots->write('daily', function (callable $put): array {
            $put(['day' => [], 'names' => []]);

            return ['kind' => 'daily', 'rows' => 2];
        }));
        $this->refusedWith('The attendance export capture does not match its rows.', fn () => $snapshots->write('daily', fn (callable $put): array => ['kind' => 'monthly', 'rows' => 0]));
        $this->assertSame($before, $this->listing());
        $this->assertSame('kept bytes', file_get_contents($kept));
    }

    public function test_export_files_live_privately_outside_every_served_disk(): void
    {
        $files = app(AttendanceExportFiles::class);
        $directory = $files->directory();
        $this->assertSame(realpath(storage_path('app')).DIRECTORY_SEPARATOR.'attendance-export-private', $directory);
        foreach (['local', 'public'] as $disk) {
            $root = realpath(config('filesystems.disks.'.$disk.'.root'));
            $this->assertNotFalse($root);
            $this->assertStringStartsNotWith($root.DIRECTORY_SEPARATOR, $directory.DIRECTORY_SEPARATOR, $disk);
        }
        $snapshot = $this->daily();
        $pdf = $this->made[] = app(AttendancePdfRenderer::class)->render($snapshot, 'en');
        $xlsx = $this->made[] = app(AttendanceXlsxRenderer::class)->render($snapshot, 'en');
        $reserved = [];
        for ($index = 0; $index < 20; $index++) {
            $reserved[] = $this->made[] = $files->reserve('pdf');
            $this->assertSame(0, filesize(end($reserved)));
        }
        $this->assertCount(20, array_unique($reserved));
        foreach ([$snapshot, $pdf, $xlsx, ...$reserved] as $path) {
            $this->assertSame($directory, dirname($path));
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\.(jsonl|pdf|xlsx)\z/', basename($path));
        }
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame([0700, 0700], [fileperms($directory) & 0777, fileperms($files->scratch()) & 0777]);
            $this->assertSame([0600, 0600, 0600], array_map(fn (string $path): int => fileperms($path) & 0777, [$snapshot, $pdf, $xlsx]));
        }
        $this->refusedWith('Unknown attendance export file type.', fn () => $files->reserve('php'));
        $this->refusedWith('Not an attendance export file.', fn () => $files->discard(base_path('composer.json')));
        $this->assertFileExists(base_path('composer.json'));
        $this->refusedWith('An attendance export is Arabic or English.', fn () => app(AttendancePdfRenderer::class)->render($snapshot, 'fr'));
    }

    public function test_every_pdf_fetch_entry_point_is_refused(): void
    {
        $assets = new DeniedPdfAssets;
        $calls = [
            fn () => $assets->fetchDataFromPath('http://evil.test/a.png'),
            fn () => $assets->fetchDataFromPath('a.png', base_path('composer.json')),
            fn () => $assets->fetchLocalContent(base_path('.env'), null),
            fn () => $assets->fetchRemoteContent('https://evil.test/b.css'),
            fn () => $assets->sendRequest(new Request('GET', 'http://evil.test/c')),
            fn () => $assets->load(base_path('composer.json')),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('A PDF asset fetch must be refused.');
            } catch (AssetFetchingException $refused) {
                $this->assertStringStartsWith('Attendance exports fetch no', $refused->getMessage());
            }
        }
        $this->assertSame(['http://evil.test/a.png', base_path('composer.json'), base_path('.env'), 'https://evil.test/b.css', 'http://evil.test/c',
            base_path('composer.json')], $assets->refused);
    }

    /** Renders the review samples; with ATT6_RENDER_SAMPLES=1 they are kept in a new random temp directory for visual QA. */
    public function test_review_samples_render_in_both_languages(): void
    {
        $many = [];
        for ($index = 1; $index <= 600; $index++) {
            $many[] = match ($index % 3) {
                0 => $this->person(2000 + $index, self::HOSTILE_EN.' Very Long Synthetic Reviewer Name '.$index, 'partial_view', 7200, 600, null,
                    self::HOSTILE_AR.' اسم تجريبي طويل جداً للمراجعة '.$index),
                1 => $this->person(2000 + $index, 'Synthetic Reviewer With A Long Family Name '.$index, 'complete', 30600, 1800, 28800, 'موظف تجريبي باسم عائلة طويل '.$index),
                2 => $this->person(2000 + $index, self::MARKUP.' Synthetic '.$index, 'no_registration', 0, 0, 28800, self::MARKUP.' تجريبي '.$index),
            };
        }
        $sources = ['daily' => $this->daily(), 'month' => $this->month(), 'daily-600' => $this->snapshot('daily', $many, $this->dailyMeta())];
        $keep = getenv('ATT6_RENDER_SAMPLES') === '1' ? sys_get_temp_dir().DIRECTORY_SEPARATOR.'caesar-att6-render-samples-'.bin2hex(random_bytes(6)) : null;
        if ($keep !== null) {
            $this->assertTrue(mkdir($keep, 0700));
        }
        $report = [];
        foreach ($sources as $name => $snapshot) {
            foreach (['ar', 'en'] as $locale) {
                foreach (['pdf' => AttendancePdfRenderer::class, 'xlsx' => AttendanceXlsxRenderer::class] as $type => $renderer) {
                    $started = hrtime(true);
                    $memory = memory_get_usage();
                    memory_reset_peak_usage();
                    $path = $this->made[] = app($renderer)->render($snapshot, $locale);
                    $this->assertGreaterThan(1000, filesize($path));
                    $report[] = sprintf('%s-%s.%s %d bytes %.2fs peak +%.1f MiB', $name, $locale, $type, filesize($path), (hrtime(true) - $started) / 1e9,
                        (memory_get_peak_usage() - $memory) / 1048576);
                    if ($keep !== null) {
                        $this->assertTrue(copy($path, $keep.DIRECTORY_SEPARATOR.$name.'-'.$locale.'.'.$type));
                    }
                }
            }
        }
        $this->assertCount(12, $report);
        if ($keep !== null) {
            fwrite(STDERR, "\nATT6 review samples: ".$keep."\n".implode("\n", $report)."\n");
        }
    }

    /** Four named synthetic people: a worked corrected day, a hostile partial view, a hostile proven missing day, a nameless row. */
    private function daily(): string
    {
        $worked = $this->person(7, 'Samer Probe', 'complete', 32400, 3600, 28800, 'سامر');
        $worked['day']['sessions'] = [$this->movement(1, 'regular', '2026-10-04 05:00:00.000000', '2026-10-04 14:00:00.000000', 32400, true),
            $this->movement(2, 'overtime', '2026-10-04 14:00:00.000000', '2026-10-04 15:00:00.000000', 3600)];
        $partial = $this->person(8, self::HOSTILE_EN, 'partial_view', 7200, 0, null, self::HOSTILE_AR);
        $partial['day']['sessions'] = [['department_id' => 9] + $this->movement(3, 'regular', '2026-10-04 06:00:00.000000', null, 0)];
        $partial['names']['departments'] = [];
        $missing = $this->person(9, self::MARKUP, 'no_registration', 0, 0, 28800, self::MARKUP);
        $missing['day']['proven_department_id'] = 3;
        $nameless = $this->person(10, 'Unused', 'no_visible_record', 0, 0, null);
        $nameless['names'] = ['user' => null, 'departments' => []];

        return $this->snapshot('daily', [$worked, $partial, $missing, $nameless], $this->dailyMeta());
    }

    private function month(): string
    {
        $day = fn (string $date, string $status, int $regular, int $overtime, ?int $deficit, int $sessions, ?int $proven = null): array => ['work_date' => $date,
            'status' => $status, 'proven_department_id' => $proven, 'regular_seconds' => $regular, 'overtime_seconds' => $overtime, 'regular_deficit_seconds' => $deficit, 'sessions' => $sessions];
        $summary = ['user_id' => 7, 'month' => '2026-10', 'through_work_date' => '2026-10-03',
            'days_by_status' => ['complete' => 1, 'deficit' => 0, 'no_registration' => 1, 'pending' => 0, 'exempt' => 0, 'partial_view' => 0, 'no_visible_record' => 1],
            'regular_seconds' => 28800, 'overtime_seconds' => 3600, 'adjusted_sessions' => 0, 'auto_closed_sessions' => 1, 'closed_days' => 3, 'known_days' => 2,
            'unknown_days' => 1, 'required_days' => 2, 'not_recorded_days' => 1, 'known_required_regular_seconds' => 57600, 'known_regular_deficit_seconds' => 28800,
            'required_regular_seconds' => null, 'regular_deficit_seconds' => null];

        return $this->snapshot('monthly', [$day('2026-10-01', 'complete', 28800, 3600, 0, 2), $day('2026-10-02', 'no_visible_record', 0, 0, null, 0),
            $day('2026-10-03', 'no_registration', 0, 0, 28800, 0, 3)], ['kind' => 'monthly', 'month' => '2026-10', 'user_id' => 7, 'reader' => 'hr', 'department_id' => null,
                'read_at_utc' => '2026-10-06 07:00:00.000000', 'summary' => $summary, 'names' => ['user' => $this->user(7, 'Samer Probe', 'سامر'),
                    'departments' => [3 => $this->department()]], 'exported_by' => $this->user(2, 'Hala Probe', 'هالة', 'HR-0002'), 'scope_department' => null]);
    }

    private function snapshot(string $kind, array $rows, array $meta): string
    {
        return $this->made[] = app(AttendanceExportSnapshot::class)->write($kind, function (callable $put) use ($rows, $meta): array {
            foreach ($rows as $row) {
                $put($row);
            }

            return $meta + ['rows' => count($rows)];
        });
    }

    private function dailyMeta(): array
    {
        return ['kind' => 'daily', 'work_date' => '2026-10-04', 'reader' => 'hr', 'department_id' => null, 'read_at_utc' => '2026-10-06 07:00:00.000000',
            'exported_by' => $this->user(2, 'Hala Probe', 'هالة', 'HR-0002'), 'scope_department' => null];
    }

    /** One daily row of a named synthetic person; a known requirement settles the shortfall from the recorded regular time. */
    private function person(int $id, string $name, string $status, int $regular, int $overtime, ?int $required = 28800, ?string $arabic = null): array
    {
        $deficit = $required === null ? null : max(0, $required - $regular);

        return ['day' => ['status' => $status, 'user_id' => $id, 'work_date' => '2026-10-04', 'day_closed' => true, 'requirement_known' => $required !== null,
            'required_regular_seconds' => $required, 'day_exempt' => $required === null ? null : false, 'proven_department_id' => null,
            'regular_seconds' => $regular, 'overtime_seconds' => $overtime, 'remaining_regular_seconds' => $deficit, 'regular_deficit_seconds' => $deficit,
            'open_sessions' => 0, 'pending_review_sessions' => 0,
            'sessions' => $regular === 0 ? [] : [$this->movement($id * 10, 'regular', '2026-10-04 05:00:00.000000', '2026-10-04 13:30:00.000000', $regular)]],
            'names' => ['user' => $this->user($id, $name, $arabic ?? $name), 'departments' => [3 => $this->department()]]];
    }

    private function user(int $id, string $english, string $arabic, ?string $code = null): array
    {
        return ['id' => $id, 'account_code' => $code ?? sprintf('EMP-%04d', $id), 'display_name_ar' => $arabic, 'display_name_en' => $english];
    }

    private function department(): array
    {
        return ['id' => 3, 'code' => 'VISA', 'name_ar' => 'التأشيرات', 'name_en' => 'Visas', 'status' => 'active'];
    }

    private function movement(int $id, string $type, string $start, ?string $end, int $seconds, bool $adjusted = false): array
    {
        return ['id' => $id, 'user_id' => 7, 'department_id' => 3, 'work_date' => '2026-10-04', 'session_type' => $type, 'status' => $end === null ? 'open' : 'completed',
            'opened_at_utc' => $start, 'closed_at_utc' => $end, 'auto_closed' => false, 'version' => 1, 'approved_seconds' => $seconds, 'adjusted' => $adjusted,
            'original_work_date' => '2026-10-04', 'original_opened_at_utc' => $start, 'original_closed_at_utc' => $end, 'auto_closed_at_utc' => null];
    }

    /** A pre-existing export file of the same directory, which no failure may touch. */
    private function kept(): string
    {
        $path = $this->made[] = app(AttendanceExportFiles::class)->reserve('pdf');
        file_put_contents($path, 'kept bytes');

        return $path;
    }

    /** @return list<string> the entries of the private export directory itself (one directory read, never a tree walk) */
    private function listing(): array
    {
        return array_values(array_diff(scandir(app(AttendanceExportFiles::class)->directory()), ['.', '..', 'scratch']));
    }

    private function refusedWith(string $message, callable $action): void
    {
        try {
            $action();
        } catch (Throwable $error) {
            $this->assertSame($message, $error->getMessage());

            return;
        }
        $this->fail('Expected: '.$message);
    }

    /** Each expected text is shown on the page; whitespace is ignored because a table cell may wrap a long text. */
    private function assertShown(array $expected, array $page): void
    {
        $shown = preg_replace('/\s+/u', '', $page['text']);
        foreach ($expected as $text) {
            $this->assertStringContainsString(preg_replace('/\s+/u', '', $text), $shown);
        }
    }

    /** @return array{list<array{size: array, text: string}>, string} each page's size and shown text (parsed by FPDI), and the raw file */
    private function pdf(string $path): array
    {
        $raw = file_get_contents($path);
        $this->assertStringStartsWith('%PDF-', $raw);
        $this->assertMatchesRegularExpression('/%%EOF\s*\z/', $raw);
        $parser = new PdfParser(StreamReader::createByFile($path));
        $reader = new PdfReader($parser);
        $pages = [];
        for ($number = 1; $number <= $reader->getPageCount(); $number++) {
            $page = $reader->getPage($number);
            $this->assertSame([], $page->getExternalLinks());
            $pages[] = ['size' => $page->getWidthAndHeight(), 'text' => $this->shown($page->getContentStream())];
        }
        $parser->getStreamReader()->cleanUp();
        $this->assertGreaterThan(0, substr_count($raw, '/ToUnicode'));
        $this->assertSame(substr_count($raw, '/ToUnicode'), substr_count($raw, "beginbfrange\n<0000> <FFFF> <0000>\nendbfrange"), 'Every font maps codes to UTF-16 identically.');

        return [$pages, $raw];
    }

    /**
     * The text a content stream shows, in order: every Tj string and every string of a TJ array (literal or hex), decoded
     * through the fonts' ToUnicode maps. pdf() checks those maps are mPDF's identity UCS map, so a code is its UTF-16BE unit;
     * shaped Arabic glyphs map to presentation or private-use codes, so Arabic words are checked visually, not here.
     */
    private function shown(string $stream): string
    {
        $string = '\((?:\\\\.|[^\\\\)])*\)|<[0-9A-Fa-f\s]*>';
        preg_match_all('/(\[(?:'.$string.'|[^\]])*\])\s*TJ|('.$string.')\s*Tj/s', $stream, $operators, PREG_SET_ORDER);
        $text = [];
        foreach ($operators as $operator) {
            preg_match_all('/'.$string.'/s', $operator[1] !== '' ? $operator[1] : $operator[2], $parts);
            $text[] = implode('', array_map(fn (string $part): string => $part[0] === '<'
                ? mb_convert_encoding(hex2bin(preg_replace('/\s+/', '', substr($part, 1, -1))), 'UTF-8', 'UTF-16BE') : $this->utf16(substr($part, 1, -1)), $parts[0]));
        }

        return implode("\n", $text);
    }

    private function info(string $raw, string $key): string
    {
        $this->assertSame(1, preg_match('/\/'.$key.' \(((?:\\\\.|[^\\\\)])*)\)/s', $raw, $match));

        return $this->utf16($match[1]);
    }

    /** A PDF literal string of UTF-16BE text (mPDF's Identity-H encoding) as UTF-8. */
    private function utf16(string $literal): string
    {
        $bytes = preg_replace_callback('/\\\\([0-7]{1,3}|.)/s', fn (array $escape): string => match ($escape[1]) {
            'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f",
            default => ctype_digit($escape[1]) ? chr(octdec($escape[1])) : $escape[1],
        }, $literal);

        return preg_replace('/\A\x{FEFF}/u', '', mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE'));
    }

    /**
     * Every sheet of a workbook: cells as ['s', text] (inline strings) or ['n', value, number format], row numbers,
     * right-to-left flag and frozen pane.
     */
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
        $workbook = new SimpleXMLElement($zip->getFromName('xl/workbook.xml'));
        $book = ['names' => [], 'sheets' => []];
        foreach ($workbook->sheets->sheet as $sheet) {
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

    /** Label (column A) to value cell (column B) of a summary sheet. */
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

    /** @return list<array> the cells of one row in these columns, numbers normalised */
    private function numbers(array $cells, int $row, string $columns): array
    {
        return array_map(fn (string $column): array => $this->number($cells[$column.$row]), str_split($columns));
    }

    private function number(array $cell): array
    {
        return $cell[0] === 'n' ? ['n', round((float) $cell[1], 9), $cell[2]] : $cell;
    }

    private function duration(int $seconds): array
    {
        return ['n', round($seconds / 86400, 9), '[h]:mm'];
    }

    private function tally(int $count): array
    {
        return ['n', (float) $count, '0'];
    }

    /** An Excel serial date of this wall-clock time. */
    private function date(string $local, string $format): array
    {
        return ['n', round((strtotime($local.' UTC') - strtotime('1899-12-30 00:00 UTC')) / 86400, 9), $format];
    }
}
