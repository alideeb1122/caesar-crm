<?php

namespace Tests\Unit;

use App\Visa\VisaFinanceReport;
use App\Visa\VisaFinanceReportLedger;
use App\Visa\VisaFinanceReportPdf;
use App\Visa\VisaFinanceReportTable;
use App\Visa\VisaFinanceReportXlsx;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use SimpleXMLElement;
use Tests\TestCase;
use ZipArchive;

/**
 * VR2-B export content over the real libraries and synthetic ledger lines: the exports carry exactly the report's lines
 * (sections per currency, their own totals, original/previous references, unknown refunds) and keep hostile text literal.
 * Access, scope and the frozen database source are VisaFinanceReportTest on MariaDB.
 */
class VisaFinanceReportExportTest extends TestCase
{
    private const MARKUP = '<img src="http://evil.test/p.png"><b>{PAGENO}</b>';

    private const FORMULA = '=HYPERLINK("http://evil.test/x","click")';

    private static function notice(int $id, array $record, ?array $previous = null, string $event = 'administrative_correction'): object
    {
        $record += ['currency' => 'USD', 'payment_status' => 'cash_customer', 'sale' => '100.000', 'cost' => '60.000', 'status' => 'issued', 'refund_to' => null, 'refund_from' => null];
        $row = ['id' => $id, 'event_type' => $previous === null ? 'request' : $event, 'created_at' => '2026-11-10 09:00:00.000000', 'public_id' => 'VIS-00000'.$id,
            'previous_id' => $previous === null ? null : $id - 1, 'previous_at' => $previous === null ? null : '2026-11-05 08:00:00.000000',
            'first_id' => $previous === null ? null : 1, 'first_at' => $previous === null ? null : '2026-11-01 08:00:00.000000',
            'department_ar' => 'قسم الفيزا', 'department_en' => 'Visa', 'request_mode' => 'visa', 'country_ar' => 'الأردن', 'country_en' => 'Jordan',
            'visa_type_ar' => 'سياحية', 'visa_type_en' => 'Tourist', 'service_ar' => null, 'service_en' => null, 'supplier_ar' => null, 'supplier_en' => null,
            'custom_supplier' => self::FORMULA];
        $row = $record + $row;
        foreach (($previous ?? []) + ['currency' => 'USD', 'payment_status' => 'cash_customer', 'sale' => '100.000', 'cost' => '60.000', 'status' => 'issued', 'refund_to' => null, 'refund_from' => null] as $key => $value) {
            $row['p_'.$key] = $previous === null ? null : $value;
        }

        return (object) $row;
    }

    /** First USD request with an unknown legacy refund, a currency move to AED (corrected later against an earlier approval). */
    private function export(): array
    {
        $lines = VisaFinanceReportLedger::sort(VisaFinanceReportLedger::lines([
            self::notice(1, ['status' => 'rejected', 'country_en' => self::MARKUP]),
            self::notice(3, ['currency' => 'AED', 'sale' => '370.000', 'cost' => '220.000', 'status' => 'rejected', 'refund_to' => '20.000', 'refund_from' => '25.125'], ['status' => 'rejected']),
        ]));

        return ['lines' => $lines, 'totals' => VisaFinanceReportLedger::totals($lines), 'period' => ['from' => '2026-11-01', 'to' => '2026-11-30'],
            'departments' => collect(), 'scope' => (object) ['name_ar' => 'قسم الفيزا', 'name_en' => 'Visa']];
    }

    private function filters(array $query = []): array
    {
        return VisaFinanceReport::filters($query + ['month' => '2026-11'], 'head');
    }

    public function test_cells_are_the_screen_values_with_original_and_previous_references_and_unknown_refunds(): void
    {
        $table = new VisaFinanceReportTable('en', false);
        $export = $this->export();
        $this->assertSame(['Approved at', 'Request', 'Event', 'Country', 'Visa or service', 'Supplier', 'Payment', 'Status', 'Sale', 'Cost', 'Result',
            'Refunded to customer', 'Refunded by supplier', 'Refund result'], $table->headings());
        $this->assertSame(['USD', 'USD', 'AED'], array_column($export['lines'], 'currency'));
        $reversal = $table->cells($export['lines'][1]);
        $this->assertSame(['text', 'Administrative correction · Reverses the previous currency or payment kind · Original approval 2026-11-01 11:00 (notice #1)'
            .' · Difference against the approval of 2026-11-05 11:00 (notice #2)'], $reversal[2]);
        $this->assertSame([['money', '-100.000'], ['money', '-60.000'], ['money', '-40.000'], ['money', 'unknown'], ['money', 'unknown'], ['money', 'unknown']], array_slice($reversal, 8));
        $this->assertSame(['text', 'Rejected — refundable'], $reversal[7]);
        $this->assertSame(['Unknown', '—', '20.000'], [$table->money(VisaFinanceReportLedger::UNKNOWN), $table->money(null), $table->money('20.000')]);
        $this->assertSame('—', $table->total(['refund_to' => null, 'unknown' => []], 'refund_to'));
        $this->assertSame('20.000 (Excludes 1 unknown)', $table->total(['refund_to' => '20.000', 'unknown' => ['refund_to' => 1]], 'refund_to'));
        $this->assertSame('visa-finance-report-2026-11-01-2026-11-30.xlsx', VisaFinanceReportTable::filename($export['period'], 'xlsx'));

        $facts = (new VisaFinanceReportTable('ar', false))->facts($export, $this->filters(['currency' => 'AED']), 'head');
        $this->assertSame([__('caesar_ui.brand', [], 'ar'), 'التقرير المالي للفيزا', '2026-11-01 — 2026-11-30', 'قسم الفيزا', 'AED', '3'],
            array_column(array_slice($facts, 0, 6), 1));
        $owner = (new VisaFinanceReportTable('en', true))->facts(['scope' => null] + $export, VisaFinanceReport::filters(['month' => '2026-11'], 'owner'), 'owner');
        $this->assertSame('Whole company', $owner[3][1]);
    }

    public function test_pdf_body_keeps_currency_sections_and_their_own_totals_and_escapes_every_value(): void
    {
        $html = implode('', (new VisaFinanceReportPdf)->html(new VisaFinanceReportTable('en', false), $this->export(), $this->filters(), 'head'));
        $this->assertSame(1, substr_count($html, '<h2>Currency USD</h2>'));
        $this->assertSame(1, substr_count($html, '<h2>Currency AED</h2>'));
        $this->assertStringContainsString('Total USD', $html);
        $this->assertStringContainsString('Total AED', $html);
        // USD 100 - 100 = 0 and AED 370 stay apart: no cross-currency figure such as 370 + 0 or 100 + 370 appears.
        $this->assertStringContainsString('<td class="figure">0.000</td>', $html);
        $this->assertStringContainsString('<td class="figure">370.000</td>', $html);
        $this->assertStringNotContainsString('470.000', $html);
        $this->assertStringContainsString('— (Excludes 2 unknown)', $html);
        $this->assertStringContainsString('<td colspan="8">Total AED</td><td class="figure">370.000</td><td class="figure">220.000</td><td class="figure">150.000</td>'
            .'<td class="figure">20.000</td><td class="figure">25.125</td><td class="figure">5.125</td>', $html);
        // Hostile names are text only; the only image is the logo variable and braces are split so {PAGENO} stays literal.
        $this->assertStringNotContainsString('<img src="http', $html);
        $this->assertStringContainsString('&lt;img src=&quot;http://evil.test/p.png&quot;&gt;&lt;b&gt;<span style="letter-spacing: 0.01pt">{</span>PAGENO}', $html);
        $this->assertStringContainsString(e(self::FORMULA), $html);
        $this->assertSame(1, substr_count($html, '<img '));

        $empty = implode('', (new VisaFinanceReportPdf)->html(new VisaFinanceReportTable('ar', false), ['lines' => [], 'totals' => []] + $this->export(), $this->filters(), 'head'));
        $this->assertStringContainsString(e(__('visa_finance_report.empty_filtered', [], 'ar')), $empty);
        $this->assertStringNotContainsString('<h2>', $empty);
    }

    #[RequiresPhpExtension('zip')]
    public function test_xlsx_has_a_sheet_per_currency_with_literal_strings_exact_numbers_and_no_formula(): void
    {
        $bytes = (new VisaFinanceReportXlsx)->render($this->export(), $this->filters(), 'head', 'en');
        $path = tempnam(sys_get_temp_dir(), 'vfr');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::RDONLY));
        $names = [];
        foreach ((new SimpleXMLElement($zip->getFromName('xl/workbook.xml')))->sheets->sheet as $sheet) {
            $names[] = (string) $sheet['name'];
        }
        $this->assertSame(['Summary', 'USD', 'AED'], $names);
        $all = '';
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            // OpenSpout emits a legacy VML drawing for comments on each sheet even when no comment exists.
            if (! preg_match('~^xl/drawings/vmlDrawing[0-9]+\.vml$~', $name)) {
                $this->assertDoesNotMatchRegularExpression('~vbaProject|externalLink|drawing|media/~i', $name);
            }
            $all .= $zip->getFromIndex($index);
        }
        $this->assertStringNotContainsString('<f>', $all);
        $this->assertStringNotContainsString('<hyperlink', strtolower($all));
        $this->assertStringNotContainsString('TargetMode="External"', $all);
        $summary = $zip->getFromName('xl/worksheets/sheet1.xml');
        $usd = $zip->getFromName('xl/worksheets/sheet2.xml');
        $aed = $zip->getFromName('xl/worksheets/sheet3.xml');
        $workbook = $zip->getFromName('xl/workbook.xml');
        $zip->close();
        unlink($path);
        $this->assertStringContainsString('<t>'.e(self::FORMULA, false).'</t>', $usd);
        $this->assertStringContainsString('t="inlineStr"', $usd);
        $this->assertStringContainsString('<t>Unknown</t>', $usd);
        // S19 layout: title and context rows, the header on row 3, lines from row 4; sale is column J after the split event.
        $this->assertStringContainsString('<t>Visa finance report — USD</t>', $usd);
        $this->assertStringContainsString('<t>Period 2026-11-01 — 2026-11-30 · Scope Visa · Rows 2 · Times in Damascus time</t>', $usd);
        $this->assertMatchesRegularExpression('~<c r="D3"[^>]*><is><t>Earlier approval reference</t>~', $usd);
        $this->assertMatchesRegularExpression('~<c r="J4"[^>]*><v>100</v></c>~', $usd, 'The first sale is a number.');
        $this->assertMatchesRegularExpression('~<c r="J5"[^>]*><v>-100</v></c>~', $usd, 'The reversal is negative in its own currency.');
        $this->assertMatchesRegularExpression('~<c r="C5"[^>]*><is><t>Administrative correction · Reverses the previous currency or payment kind</t>~', $usd);
        $this->assertMatchesRegularExpression('~<c r="D5"[^>]*><is><t>Original approval 2026-11-01 11:00 \(notice #1\) · Difference against the approval of 2026-11-05 11:00 \(notice #2\)</t>~', $usd);
        // The approval time is a real date-time serial (2026-11-10 12:00 Damascus), not text.
        $this->assertMatchesRegularExpression('~<c r="A4" s="[0-9]+"><v>46336\.5</v></c>~', $usd);
        $this->assertStringContainsString('<autoFilter ref="A3:O5"/>', $usd, 'The filter covers the header and the lines, not the total.');
        $this->assertMatchesRegularExpression('~<pane [^>]*ySplit="3"[^>]*topLeftCell="A4"~', $usd, 'Title, context and header stay in view.');
        $this->assertStringContainsString('<mergeCell ref="A1:O1"/>', $usd);
        $this->assertMatchesRegularExpression('~<col min="10" max="10" width="16"~', $usd, 'Money columns are wide enough for exact amounts.');
        $this->assertMatchesRegularExpression('~<c r="A7"[^>]*><is><t>Total USD</t>~', $usd, 'The total sits after a blank row, outside the filter.');
        $this->assertStringContainsString('_xlnm._FilterDatabase', $workbook);
        $this->assertStringContainsString('_xlnm.Print_Titles', $workbook);
        // Summary: one branded title, a period/scope line, then separate notes, never one long paragraph cell.
        $this->assertStringContainsString('<t>'.e(__('caesar_ui.brand', [], 'en').' · '.__('visa_finance_report.title', [], 'en'), false).'</t>', $summary);
        $this->assertStringContainsString('<t>Period: 2026-11-01 — 2026-11-30 · Scope: Visa</t>', $summary);
        foreach (['source_note', 'time_note', 'totals_note'] as $note) {
            $this->assertStringContainsString('<t>'.htmlspecialchars(__('visa_finance_report.'.$note, [], 'en'), ENT_NOQUOTES).'</t>', $summary);
        }
        $this->assertStringContainsString('<t>Total USD</t>', $usd);
        $this->assertStringNotContainsString('370', $usd);
        $this->assertMatchesRegularExpression('~<v>370</v>~', $aed);
        $this->assertStringContainsString('<t>Total AED</t>', $aed);
        $this->assertStringNotContainsString('evil.test/p.png"', $aed);
        $this->assertSame([], glob(VisaFinanceReportXlsx::scratch().'/*.xlsx'), 'No export file is left behind.');
    }

    #[RequiresFunction('imagecreatefromwebp')]
    public function test_pdf_is_a_real_document_with_its_title_and_no_link_script_or_fetched_asset(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $raw = (new VisaFinanceReportPdf)->render($this->export(), $this->filters(), 'head', $locale);
            $this->assertStringStartsWith('%PDF-', $raw);
            $this->assertMatchesRegularExpression('/%%EOF\s*\z/', $raw);
            $this->assertStringContainsString('IBMPlexSansArabic', $raw);
            $this->assertSame(2, substr_count($raw, '/Subtype /Image'), 'Only the logo (colour and alpha planes).');
            foreach (['/URI', '/Launch', '/JavaScript', '/EmbeddedFile', '/GoToR', 'evil.test'] as $absent) {
                $this->assertStringNotContainsString($absent, $raw);
            }
        }
    }

    public function test_report_page_links_both_exports_with_the_same_filters_and_shows_the_size_refusal(): void
    {
        app()->setLocale('en');
        session()->flash('visa_finance_export', 'too_large');
        $filters = $this->filters(['currency' => 'AED', 'per_page' => '50']);
        $export = $this->export();
        $html = view('visa.finance-report.staff', [
            'user' => (object) ['display_name_ar' => 'رئيس', 'display_name_en' => 'Head', 'account_code' => 'S-000001'],
            'department' => (object) ['code' => 'VISA', 'status' => 'active', 'name_ar' => 'قسم الفيزا', 'name_en' => 'Visa'],
            'role' => 'department_head', 'locale' => 'en', 'direction' => 'ltr', 'errors' => new ViewErrorBag, 'catalogLanguageUrl' => '/x',
            'lines' => new LengthAwarePaginator([], 0, 50, 1), 'totals' => [], 'period' => $export['period'], 'filters' => $filters,
            'context' => VisaFinanceReport::context($filters), 'listRoute' => 'staff.visa-finance-report.index', 'exportRoute' => 'staff.visa-finance-report.export',
            'deliveryRoute' => 'staff.finance-delivery.show', 'departments' => collect(),
        ])->render();
        foreach (['pdf', 'xlsx'] as $format) {
            $this->assertStringContainsString(e(route('staff.visa-finance-report.export', ['format' => $format, 'lang' => 'en', 'month' => '2026-11', 'currency' => 'AED'])).'"', $html);
        }
        $this->assertStringContainsString(e(__('visa_finance_report.export_too_large', ['max' => VisaFinanceReport::EXPORT_MAX_LINES])), $html);
    }
}
