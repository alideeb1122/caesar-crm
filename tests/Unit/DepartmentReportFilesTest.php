<?php

namespace Tests\Unit;

use App\DepartmentReports\DepartmentReportDocument;
use App\DepartmentReports\DepartmentReportFacts;
use App\DepartmentReports\DepartmentReportFiles;
use App\DepartmentReports\DepartmentReportMail;
use App\DepartmentReports\DepartmentReportPayload;
use App\DepartmentReports\DepartmentReportWorkbook;
use DOMDocument;
use DOMXPath;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * DEPARTMENT-DAILY-REPORTS files from synthetic payloads only, without a database: the real Word package (parts, RTL,
 * header logo, page X of Y, escaped text) and the real spreadsheet (sheets, RTL, headings, rows), the facts' date meanings,
 * the unavailable and no-provider cases, and the short mail. Saving, permissions, sending and retries are covered by
 * DepartmentDailyReportsHttpTest against MariaDB.
 */
class DepartmentReportFilesTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'crm-department-report-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            if (is_dir($path)) {
                array_map('unlink', glob($path.DIRECTORY_SEPARATOR.'*') ?: []);
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    /** A synthetic VISA report: hostile characters in the text, one request created and issued the same day. */
    private function payload(?array $facts = null): array
    {
        return [
            'version' => 1, 'report_date' => '2026-11-01', 'submitted_at' => '2026-11-01 15:30:00.000000',
            'title' => 'تقرير الفيزا <اليومي> & "الاختبار"', 'summary' => "أنجزنا الطلبات.\n\nتابعنا الموردين\x07 & <b>لا وسم</b>",
            'obstacles' => null,
            'department' => ['code' => 'VISA', 'name_ar' => 'قسم الفيزا الاصطناعي', 'name_en' => 'Synthetic Visa'],
            'submitter' => ['account_code' => 'S-0001', 'name_ar' => 'رئيسة القسم', 'name_en' => 'Head EN', 'role' => 'department_head'],
            'facts' => $facts ?? [
                'provider' => 'visa', 'state' => 'ready', 'basis' => ['kind' => 'civil_day', 'date' => '2026-11-01'],
                'counts' => ['visa_created' => 2, 'visa_issued' => 1],
                'tables' => [
                    ['key' => 'visa_created', 'rows' => [
                        ['reference' => 'VIS-000101', 'time' => '2026-11-01 06:15:00.000000', 'status' => 'issued', 'destination_ar' => 'ألمانيا — سياحة', 'destination_en' => 'Germany — Tourism', 'employee_ar' => 'موظف أ', 'employee_en' => 'Employee A'],
                        ['reference' => 'VIS-000102', 'time' => '2026-11-01 07:00:00.000000', 'status' => 'submitted', 'destination_ar' => '=HYPERLINK("x")', 'destination_en' => '=HYPERLINK("x")', 'employee_ar' => 'موظف ب', 'employee_en' => 'Employee B'],
                    ]],
                    ['key' => 'visa_issued', 'rows' => [
                        ['reference' => 'VIS-000101', 'time' => '2026-11-01 12:00:00.000000', 'status' => 'issued', 'destination_ar' => 'ألمانيا — سياحة', 'destination_en' => 'Germany — Tourism', 'employee_ar' => 'موظف أ', 'employee_en' => 'Employee A'],
                    ]],
                ],
                'truncated' => false,
            ],
        ];
    }

    public static function locales(): array
    {
        return ['ar' => ['ar'], 'en' => ['en']];
    }

    public function test_the_word_document_is_a_complete_rtl_package_with_logo_pagination_and_escaped_text(): void
    {
        $path = $this->directory.DIRECTORY_SEPARATOR.'report.docx';
        touch($path);
        app(DepartmentReportDocument::class)->render($this->payload(), 'ar', $path);
        DepartmentReportDocument::assertPackage($path);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $document = $zip->getFromName('word/document.xml');
        $header = $zip->getFromName('word/header1.xml');
        $footer = $zip->getFromName('word/footer1.xml');
        $types = $zip->getFromName('[Content_Types].xml');
        $this->assertSame(file_get_contents(resource_path('brand/caesar-logo.png')), $zip->getFromName('word/media/caesar-logo.png'));
        $zip->close();

        $xpath = $this->xpath($document);
        $text = implode("\n", array_map(fn ($node): string => $node->textContent, iterator_to_array($xpath->query('//w:p'))));
        // Title, department, writer, business date, sending time (Damascus), narrative, obstacles placeholder and facts.
        foreach (['تقرير الفيزا <اليومي> & "الاختبار"', 'قسم الفيزا الاصطناعي', 'رئيسة القسم', '2026-11-01', '2026-11-01 18:30', 'أنجزنا الطلبات.',
            'تابعنا الموردين & <b>لا وسم</b>', __('department_reports.document.no_obstacles', [], 'ar'), __('department_reports.fields.facts', [], 'ar'),
            __('department_reports.facts.counts.visa_created', [], 'ar'), __('department_reports.facts.counts.visa_issued', [], 'ar'),
            __('department_reports.document.details_attached', ['count' => 3], 'ar')] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertStringNotContainsString("\x07", $document, 'Control characters XML cannot hold are removed.');
        $this->assertStringNotContainsString('VIS-000102', $text, 'Detail rows live in the spreadsheet.');
        // Right-to-left section, paragraphs and tables, with a repeated navy header row on the counts table.
        $this->assertSame(1, $xpath->query('//w:body/w:sectPr/w:bidi')->length);
        $this->assertGreaterThan(5, $xpath->query('//w:p/w:pPr/w:bidi')->length);
        $this->assertSame(2, $xpath->query('//w:tbl/w:tblPr/w:bidiVisual')->length);
        $this->assertGreaterThan(0, $xpath->query('//w:tr[w:trPr/w:tblHeader]//w:shd[@w:fill="10203F"]')->length);
        // A Latin reference or date stays a left-to-right run; Arabic runs are marked right-to-left.
        $dateRun = $xpath->query('//w:r[w:t="2026-11-01"]')->item(0);
        $this->assertSame(0, $xpath->query('./w:rPr/w:rtl', $dateRun)->length);
        $this->assertSame(1, $xpath->query('//w:r[w:t="قسم الفيزا الاصطناعي"]/w:rPr/w:rtl')->length);
        // Header logo through its relationship, and "page X of Y" fields in the footer.
        $this->assertStringContainsString('r:embed="rIdLogo"', $header);
        $this->assertStringContainsString('w:instr=" PAGE \* MERGEFORMAT "', $footer);
        $this->assertStringContainsString('w:instr=" NUMPAGES \* MERGEFORMAT "', $footer);
        $this->assertStringContainsString('الصفحة', $footer);
        $this->assertStringContainsString('Extension="png"', $types);
        $this->assertStringNotContainsString('vbaProject', $types, 'No macro part.');
    }

    public function test_a_broken_package_is_refused(): void
    {
        $path = $this->directory.DIRECTORY_SEPARATOR.'broken.docx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->close();
        $this->expectException(RuntimeException::class);
        DepartmentReportDocument::assertPackage($path);
    }

    #[DataProvider('locales')]
    public function test_the_spreadsheet_has_a_summary_and_one_rtl_sheet_per_detail_table_with_text_cells(string $locale): void
    {
        $path = $this->directory.DIRECTORY_SEPARATOR.'report.xlsx';
        touch($path);
        mkdir($scratch = $this->directory.DIRECTORY_SEPARATOR.'scratch');
        app(DepartmentReportWorkbook::class)->render($this->payload(), $locale, $path, $scratch);

        $sheets = $this->sheets($path);
        $names = array_keys($sheets);
        $this->assertSame([__('department_reports.workbook.summary_sheet', [], $locale), __('department_reports.facts.tables.visa_created', [], $locale),
            __('department_reports.facts.tables.visa_issued', [], $locale)], $names);
        $summary = $sheets[$names[0]];
        $this->assertSame('تقرير الفيزا <اليومي> & "الاختبار"', $summary[0][0]);
        $this->assertContains([__('department_reports.facts.counts.visa_created', [], $locale), 2], $summary);
        $created = $sheets[$names[1]];
        $this->assertSame(array_map(fn (string $column): string => __('department_reports.facts.columns.'.$column, [], $locale),
            ['reference', 'time', 'destination', 'status_now', 'employee']), $created[0]);
        $this->assertSame(['VIS-000101', '2026-11-01 09:15', $locale === 'ar' ? 'ألمانيا — سياحة' : 'Germany — Tourism',
            __('visa_request_ui.statuses.issued', [], $locale), $locale === 'ar' ? 'موظف أ' : 'Employee A'], $created[1]);
        $this->assertSame('=HYPERLINK("x")', $created[2][2], 'Typed text stays text, never a formula.');
        $this->assertSame('2026-11-01 15:00', $sheets[$names[2]][1][1], 'The issue instant, not the creation instant.');

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $this->assertStringContainsString('rightToLeft="'.($locale === 'ar' ? 'true' : 'false').'"', $zip->getFromName('xl/worksheets/sheet2.xml'));
        $this->assertStringNotContainsString('<f>', $zip->getFromName('xl/worksheets/sheet2.xml'));
        $zip->close();
    }

    public function test_only_real_detail_rows_call_for_a_spreadsheet(): void
    {
        $this->assertTrue(DepartmentReportFacts::hasRows($this->payload()['facts']));
        $this->assertFalse(DepartmentReportFacts::hasRows(DepartmentReportFacts::none()));
        $this->assertFalse(DepartmentReportFacts::hasRows(DepartmentReportFacts::unavailable('visa')));
        $empty = $this->payload()['facts'];
        $empty['counts'] = ['visa_created' => 0, 'visa_issued' => 0];
        $empty['tables'] = [['key' => 'visa_created', 'rows' => []], ['key' => 'visa_issued', 'rows' => []]];
        $this->assertFalse(DepartmentReportFacts::hasRows($empty));
    }

    #[DataProvider('locales')]
    public function test_an_unreadable_source_is_unavailable_never_zero_and_a_department_without_source_has_no_numbers(string $locale): void
    {
        $unavailable = DepartmentReportFacts::present(DepartmentReportFacts::unavailable('reservations'), $locale);
        $this->assertSame(['note' => __('department_reports.facts.unavailable', [], $locale), 'counts' => [], 'tables' => []], $unavailable);
        $none = DepartmentReportFacts::present(DepartmentReportFacts::none(), $locale);
        $this->assertSame(['note' => __('department_reports.facts.none', [], $locale), 'counts' => [], 'tables' => []], $none);

        // A narrative-only report still makes a valid Word document.
        $path = $this->directory.DIRECTORY_SEPARATOR.'narrative.docx';
        touch($path);
        app(DepartmentReportDocument::class)->render($this->payload(DepartmentReportFacts::none()), $locale, $path);
        DepartmentReportDocument::assertPackage($path);
    }

    public function test_hr_facts_keep_the_work_date_and_separate_shifts_open_from_an_earlier_day(): void
    {
        $person = ['user_id' => 7, 'account_code' => 'S-0007', 'name_ar' => 'عامل الليل', 'name_en' => 'Night', 'department_id' => 3,
            'department_ar' => 'التشغيل', 'department_en' => 'Operations', 'type' => 'regular', 'auto_closed' => false, 'overdue' => false];
        $snapshot = [
            'captured_at' => '2026-11-01 07:00:00.000000', 'work_date' => '2026-11-01',
            'counts' => ['on_duty' => 2, 'people_today' => 2, 'open_today' => 1, 'closed_today' => 1, 'review_today' => 0],
            'on_duty' => [
                ['work_date' => '2026-10-31', 'start_utc' => '2026-10-31 20:00:00.000000', 'end_utc' => null, 'state' => 'open'] + $person,
                ['work_date' => '2026-11-01', 'start_utc' => '2026-11-01 06:30:00.000000', 'end_utc' => null, 'state' => 'open', 'account_code' => 'S-0008', 'name_ar' => 'متأخرة'] + $person,
            ],
            'today' => [
                ['work_date' => '2026-11-01', 'start_utc' => '2026-11-01 05:00:00.000000', 'end_utc' => '2026-11-01 06:00:00.000000', 'state' => 'closed', 'account_code' => 'S-0009', 'name_ar' => 'الصباح'] + $person,
                ['work_date' => '2026-11-01', 'start_utc' => '2026-11-01 06:30:00.000000', 'end_utc' => null, 'state' => 'open', 'account_code' => 'S-0008', 'name_ar' => 'متأخرة'] + $person,
            ],
            'truncated' => false,
        ];
        $facts = DepartmentReportFacts::attendance($snapshot);
        $this->assertSame(['people_today' => 2, 'closed_today' => 1, 'open_today' => 1, 'review_today' => 0, 'on_duty_now' => 2, 'open_from_earlier' => 1], $facts['counts']);
        $this->assertSame(['kind' => 'work_date', 'work_date' => '2026-11-01', 'captured_at' => '2026-11-01 07:00:00.000000'], $facts['basis']);
        $presented = DepartmentReportFacts::present($facts, 'ar');
        $this->assertSame(__('department_reports.facts.basis_hr', ['date' => '2026-11-01', 'time' => '2026-11-01 10:00'], 'ar'), $presented['note']);
        [$today, $earlier] = $presented['tables'];
        $this->assertSame(['S-0009', 'الصباح', 'التشغيل', 'عادي', '2026-11-01 08:00', '2026-11-01 09:00', 'مغلق'], $today['rows'][0]);
        $this->assertSame('الدوام مفتوح', $today['rows'][1][5], 'An open session is never given an end.');
        $this->assertCount(1, $earlier['rows']);
        $this->assertSame(['S-0007', 'عامل الليل', '2026-10-31 23:00', '2026-10-31'], [$earlier['rows'][0][0], $earlier['rows'][0][1], $earlier['rows'][0][4], $earlier['rows'][0][5]]);
        $this->assertStringContainsString(__('department_reports.facts.earlier_day', [], 'ar'), $earlier['rows'][0][6]);
    }

    public function test_the_business_date_is_the_damascus_civil_date_and_file_names_are_ascii(): void
    {
        $this->assertSame('2026-11-02', DepartmentReportFacts::reportDate('2026-11-01 22:30:00.000000'));
        $this->assertSame('2026-11-01', DepartmentReportFacts::reportDate('2026-11-01 20:59:59.000000'));
        $this->assertSame('caesar-daily-report-visa-2026-11-01.docx', DepartmentReportPayload::filename($this->payload(), 'docx'));
        $this->assertSame(['visa', 'reservations', 'hr', null], [DepartmentReportFacts::provider('VISA'), DepartmentReportFacts::provider('RESERVATIONS'),
            DepartmentReportFacts::provider('HR'), DepartmentReportFacts::provider('FINANCE')]);
    }

    #[DataProvider('locales')]
    public function test_the_mail_is_short_with_the_link_counts_and_no_detail_rows(string $locale): void
    {
        $content = app(DepartmentReportMail::class)->content(42, $this->payload(), $locale);
        $this->assertSame(__('department_reports.mail.subject', ['department' => $locale === 'ar' ? 'قسم الفيزا الاصطناعي' : 'Synthetic Visa', 'date' => '2026-11-01'], $locale), $content['subject']);
        $url = route('owner.department-reports.show', ['id' => 42, 'lang' => $locale]);
        $this->assertStringContainsString($url, $content['text']);
        $this->assertStringContainsString(e($url), $content['html']);
        $this->assertStringContainsString(__('department_reports.mail.attachments_both', [], $locale), $content['text']);
        $this->assertStringContainsString(__('department_reports.facts.counts.visa_issued', [], $locale).': 1', $content['text']);
        $this->assertStringNotContainsString('<b>لا وسم</b>', $content['html'], 'The narrative is in the file, not the body.');
        $this->assertStringNotContainsString('VIS-000102', $content['text']);
        $narrative = app(DepartmentReportMail::class)->content(42, $this->payload(DepartmentReportFacts::none()), $locale);
        $this->assertStringContainsString(__('department_reports.mail.attachments_document', [], $locale), $narrative['text']);
    }

    public function test_stored_files_are_served_only_when_they_match_their_record(): void
    {
        $files = app(DepartmentReportFiles::class);
        $reserved = $files->reserve('docx');
        try {
            file_put_contents($reserved['path'], 'synthetic');
            $print = $files->fingerprint($reserved['path']);
            $this->assertSame($reserved['path'], $files->verified($reserved['key'], 'docx', $print['sha256'], $print['size']));
            file_put_contents($reserved['path'], 'changed!!');
            $this->expectException(RuntimeException::class);
            $files->verified($reserved['key'], 'docx', $print['sha256'], $print['size']);
        } finally {
            $files->discard($reserved['path']);
            $this->assertFileDoesNotExist($reserved['path']);
        }
    }

    private function xpath(string $xml): DOMXPath
    {
        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($xml));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        return $xpath;
    }

    /** @return array<string, list<list<mixed>>> */
    private function sheets(string $path): array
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
}
