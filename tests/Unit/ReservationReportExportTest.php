<?php

namespace Tests\Unit;

use App\Reservations\ReservationReport;
use App\Reservations\ReservationReportCsv;
use App\Reservations\ReservationReportPdf;
use App\Reservations\ReservationReportTable;
use Illuminate\Support\LazyCollection;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\TestCase;

/**
 * S18-RES-REPORTS B export content over the real libraries and synthetic report rows: the CSV and PDF carry the report's
 * current (corrected) values, keep currencies and sections apart, keep hostile text literal and state a bounded PDF's
 * omitted rows. Access, scope, filters and the database source are ReservationReportTest on MariaDB.
 */
class ReservationReportExportTest extends TestCase
{
    private const MARKUP = '<img src="http://evil.test/p.png"><b>{PAGENO}</b>';

    private const FORMULA = '=HYPERLINK("http://evil.test/x","click")';

    private static function ticket(int $id, array $values = []): object
    {
        return (object) ($values + ['id' => $id, 'public_id' => 'TKT-2026-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT), 'operation_type' => 'issued',
            'customer_type' => 'cash_customer', 'customer_name' => 'زبون', 'agent_rep_name' => null, 'passenger_name' => 'مسافر', 'pnr' => '00123',
            'supplier_name_snapshot' => 'مورد', 'flight_at_utc' => '2026-12-15 10:00:00', 'currency' => 'USD', 'total_sale_amount' => '100.000',
            'total_cost_amount' => '80.000', 'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000', 'created_at' => '2026-11-02 08:00:00.000000',
            'department_ar' => 'الحجوزات', 'department_en' => 'Reservations', 'creator_ar' => 'رئيس', 'creator_en' => 'Head', 'result_amount' => '20.000',
            'corrections' => 0, 'corrected_at' => null]);
    }

    private static function ground(int $id, array $values = []): object
    {
        return (object) ($values + ['id' => $id, 'public_id' => 'GRD-2026-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT), 'customer_type' => 'cash_customer',
            'customer_name' => 'زبون', 'agent_rep_name' => null, 'passenger_name' => 'مسافر', 'supplier_name_snapshot' => 'مورد النقل', 'origin_location' => 'Erbil',
            'destination_location' => 'Duhok', 'trip_at_utc' => '2026-12-20 10:00:00', 'currency' => 'IQD', 'total_sale_amount' => '1000.000',
            'total_cost_amount' => '400.000', 'created_at' => '2026-11-02 09:00:00.000000', 'department_ar' => 'الحجوزات', 'department_en' => 'Reservations',
            'creator_ar' => 'رئيس', 'creator_en' => 'Head', 'result_amount' => '600.000']);
    }

    /** A corrected USD ticket with hostile text, a USD refund, a loss-making AED ticket and one IQD ground order. */
    private function export(array $tickets = [], array $ground = [], array $ticketTotals = [], array $groundTotals = []): array
    {
        $tickets = $tickets ?: [
            self::ticket(3, ['total_sale_amount' => '130.000', 'total_cost_amount' => '90.000', 'result_amount' => '40.000', 'corrections' => 2,
                'corrected_at' => '2026-11-05 10:30:00.000000', 'customer_name' => self::FORMULA, 'passenger_name' => self::MARKUP]),
            self::ticket(2, ['operation_type' => 'partial_refund', 'total_sale_amount' => '0.000', 'total_cost_amount' => '0.000', 'refund_to_customer' => '50.000',
                'refund_from_supplier' => '60.000', 'result_amount' => '10.000']),
            self::ticket(1, ['currency' => 'AED', 'total_sale_amount' => '200.000', 'total_cost_amount' => '250.000', 'result_amount' => '-50.000', 'supplier_name_snapshot' => '-1+1']),
        ];
        $ground = $ground ?: [self::ground(4)];
        $ticketTotals = $ticketTotals ?: [
            'AED' => ['records' => 1, 'ordinary' => 1, 'refunds' => 0, 'corrected' => 0, 'sale' => '200.000', 'cost' => '250.000', 'profit' => '-50.000', 'refund_to' => '0.000', 'refund_from' => '0.000', 'refund_result' => '0.000'],
            'USD' => ['records' => 2, 'ordinary' => 1, 'refunds' => 1, 'corrected' => 1, 'sale' => '130.000', 'cost' => '90.000', 'profit' => '40.000', 'refund_to' => '50.000', 'refund_from' => '60.000', 'refund_result' => '10.000'],
        ];
        $groundTotals = $groundTotals ?: ['IQD' => ['records' => 1, 'sale' => '1000.000', 'cost' => '400.000', 'result' => '600.000']];

        $creator = ['creator_id' => 7, 'creator_ar' => 'رئيس', 'creator_en' => 'Head'];
        $ticketCreators = array_map(fn (string $currency): array => $creator + ['currency' => $currency] + $ticketTotals[$currency], array_keys($ticketTotals));
        $groundCreators = array_map(fn (string $currency): array => $creator + ['currency' => $currency] + $groundTotals[$currency], array_keys($groundTotals));

        return ['tickets' => LazyCollection::make($tickets), 'ground' => LazyCollection::make($ground), 'ticket_totals' => $ticketTotals, 'ground_totals' => $groundTotals,
            'ticket_creators' => $ticketCreators, 'ground_creators' => $groundCreators,
            'creators' => collect([(object) ['id' => 7, 'display_name_ar' => 'رئيس', 'display_name_en' => 'Head']]),
            'period' => ['from' => '2026-11-01', 'to' => '2026-11-30'], 'departments' => collect(), 'scope' => (object) ['id' => 1, 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations']];
    }

    private function filters(array $query = []): array
    {
        return ReservationReport::filters($query + ['month' => '2026-11'], 'head');
    }

    private function csv(array $export, string $section, string $locale = 'en'): array
    {
        $path = (new ReservationReportCsv)->file($export, $section, $locale);
        $raw = file_get_contents($path);
        unlink($path);
        $this->assertStringStartsWith("\u{FEFF}", $raw);
        $this->assertStringEndsWith("\r\n", $raw);
        $lines = [];
        $handle = fopen('php://memory', 'w+b');
        fwrite($handle, substr($raw, 3));
        rewind($handle);
        while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $lines[] = $line;
        }
        fclose($handle);

        return $lines;
    }

    public function test_ticket_csv_holds_current_corrected_values_per_row_currency_and_literal_text(): void
    {
        $lines = $this->csv($this->export(), 'tickets');
        $this->assertSame(['Reference', 'Created', 'Travel date', 'Operation', 'Created by', 'Customer', 'Passenger', 'PNR', 'Supplier', 'Currency', 'Sale', 'Cost',
            'Refund to customer', 'Refund from supplier', 'Result', 'Corrected', 'Corrections', 'Last corrected'], $lines[0]);
        $this->assertCount(4, $lines);
        // Damascus times; the corrected ticket's current values with the marker, count and latest correction time.
        $this->assertSame(['TKT-2026-000003', '2026-11-02 11:00', '2026-12-15 13:00', 'Issued', 'Head', "'".self::FORMULA, self::MARKUP, '00123', 'مورد', 'USD',
            '130.000', '90.000', '', '', '40.000', 'Corrected', '2', '2026-11-05 13:30'], $lines[1]);
        // A refund has no sale/cost and an ordinary ticket no refund, as on the page; a negative amount stays a number.
        $this->assertSame(['Partial Refund', '', '', '50.000', '60.000', '10.000', '', '0', ''], [$lines[2][3], ...array_slice($lines[2], 10)]);
        $this->assertSame(['AED', '200.000', '250.000', '', '', '-50.000'], array_slice($lines[3], 9, 6));
        $this->assertSame("'-1+1", $lines[3][8]);
    }

    public function test_csv_formula_guard_and_amounts(): void
    {
        foreach (['=1+1', '+1', '-A1', '@SUM(A1)', "\tx", "\rx", ' =1+1', "  \t=cmd", "\n+1", "\u{00A0}-1+1", "\u{200B}@x", "\x00=1", '＝1+1', "\xC3\x28"] as $value) {
            $this->assertSame("'".$value, ReservationReportCsv::text($value), bin2hex($value));
        }
        $this->assertSame(['a=1', ' plain', 'x-1'], [ReservationReportCsv::text('a=1'), ReservationReportCsv::text(' plain'), ReservationReportCsv::text('x-1')]);
        $this->assertSame(['TKT-2026-000001', 'زبون', '', '1+1'], [ReservationReportCsv::text('TKT-2026-000001'), ReservationReportCsv::text('زبون'), ReservationReportCsv::text(null), ReservationReportCsv::text('1+1')]);
        $this->assertSame(['-50.000', '0.125', '', "'-1+1"], [ReservationReportCsv::amount('-50.000'), ReservationReportCsv::amount('0.125'), ReservationReportCsv::amount(null), ReservationReportCsv::amount('-1+1')]);
    }

    public function test_ground_csv_is_its_own_file_in_arabic_with_department_when_the_owner_reads_several(): void
    {
        $export = ['departments' => collect([(object) ['id' => 1], (object) ['id' => 2]])] + $this->export();
        $lines = $this->csv($export, 'ground', 'ar');
        $this->assertSame(['المعرف', 'تاريخ الإنشاء', 'تاريخ السفر', 'القسم', 'المنشئ', 'العميل', 'المسافر', 'المسار', 'المورد', 'العملة', 'البيع', 'التكلفة', 'النتيجة'], $lines[0]);
        $this->assertSame(['GRD-2026-000004', '2026-11-02 12:00', '2026-12-20 13:00', 'الحجوزات', 'رئيس', 'زبون', 'مسافر', 'Erbil ← Duhok', 'مورد النقل', 'IQD', '1000.000', '400.000', '600.000'], $lines[1]);
        $this->assertCount(2, $lines, 'No ticket is written to the ground file.');
    }

    public function test_csv_file_is_written_row_by_row_and_removed_when_writing_fails(): void
    {
        $rows = LazyCollection::make(function () {
            yield self::ticket(1);
            throw new \RuntimeException('read failed');
        });
        $before = glob(storage_path('app/private/reservation-report-export/csv*')) ?: [];
        try {
            (new ReservationReportCsv)->file(['tickets' => $rows] + $this->export(), 'tickets', 'en');
            $this->fail('The failure is not swallowed.');
        } catch (\RuntimeException $error) {
            $this->assertSame('read failed', $error->getMessage());
        }
        $this->assertSame($before, glob(storage_path('app/private/reservation-report-export/csv*')) ?: [], 'No partial file is left behind.');
    }

    public function test_no_result_csv_is_the_header_only(): void
    {
        $empty = ['tickets' => LazyCollection::empty(), 'ground' => LazyCollection::empty(), 'ticket_totals' => [], 'ground_totals' => []] + $this->export();
        $this->assertCount(1, $this->csv($empty, 'tickets'));
        $this->assertCount(1, $this->csv($empty, 'ground'));
    }

    public function test_pdf_body_keeps_sections_and_currencies_apart_and_escapes_text(): void
    {
        $html = implode('', (new ReservationReportPdf)->html(new ReservationReportTable('en', false), $this->export(), $this->filters(['currency' => 'USD'])));
        $tickets = strpos($html, '<h2>Air tickets</h2>');
        $ground = strpos($html, '<h2>Ground transport</h2>');
        $this->assertTrue($tickets !== false && $ground !== false && $tickets < $ground);
        $this->assertSame(1, substr_count($html, 'Currency USD — 2 listed of 2 records'));
        $this->assertSame(1, substr_count($html, 'Currency AED — 1 listed of 1 records'));
        $this->assertSame(1, substr_count($html, 'Currency IQD — 1 listed of 1 records'));
        $this->assertStringContainsString('Matching records: 3 · Listed in this file: 3 · Omitted: 0', $html);
        $this->assertStringContainsString('Matching records: 1 · Listed in this file: 1 · Omitted: 0', $html);
        $this->assertStringNotContainsString('class="omitted"', $html);
        $this->assertStringContainsString('Corrected · Last corrected 2026-11-05 13:30 (2 corrections)', $html);
        $this->assertStringContainsString('Currency: USD', $html);
        $this->assertStringContainsString('Reservations', $html);
        // Hostile text is literal: no element, no URL fetch, no page-number field.
        $this->assertStringNotContainsString('<img src="http', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString('{PAGENO}', $html);
        $this->assertStringContainsString('&lt;img src=&quot;http://evil.test/p.png&quot;&gt;', $html);
    }

    public function test_pdf_lists_the_employee_breakdown_per_currency_and_names_the_phase_c_filters(): void
    {
        $filters = $this->filters(['creator' => '7', 'payment' => 'installment', 'finance' => 'failed']);
        $html = implode('', (new ReservationReportPdf)->html(new ReservationReportTable('en', false), $this->export(), $filters));
        $this->assertSame(2, substr_count($html, '<h3>By employee and currency</h3>'), 'One breakdown per section.');
        // One row per employee and currency; the two ticket currencies stay apart and nothing is added across them.
        $this->assertSame(3, substr_count($html, '<tr data-creator="7">'));
        $this->assertStringContainsString('<td>Head</td><td class="figure">AED</td><td class="figure">1</td>', $html);
        $this->assertStringContainsString('<td>Head</td><td class="figure">USD</td><td class="figure">2</td>', $html);
        $this->assertStringContainsString('<td>Head</td><td class="figure">IQD</td><td class="figure">1</td>', $html);
        $this->assertStringContainsString(e('Created by: Head · Payment: Installment · Finance notice: Needs attention (latest notice failed or its result is unknown)'), $html);

        $outside = implode('', (new ReservationReportPdf)->html(new ReservationReportTable('ar', false), $this->export(), $this->filters(['creator' => '99'])));
        $this->assertStringContainsString('المنشئ: #99', $outside, 'An ID outside the scoped list never resolves to a name.');
    }

    public function test_bounded_pdf_states_matched_listed_and_omitted_counts_in_both_languages(): void
    {
        $tickets = array_map(fn (int $id): object => self::ticket($id), range(5, 1));
        $totals = ['USD' => ['records' => 5, 'ordinary' => 5, 'refunds' => 0, 'corrected' => 0, 'sale' => '500.000', 'cost' => '400.000', 'profit' => '100.000',
            'refund_to' => '0.000', 'refund_from' => '0.000', 'refund_result' => '0.000']];
        $export = $this->export($tickets, [], $totals);
        foreach (['en' => ['Air tickets: the PDF lists the newest 2 of 5 matching records and omits 3.', 'Matching records: 5 · Listed in this file: 2 · Omitted: 3', 'Currency USD — 2 listed of 5 records'],
            'ar' => ['تذاكر الطيران: يعرض PDF أحدث 2 من أصل 5 سجلاً مطابقاً ويحذف 3.', 'السجلات المطابقة: 5 · المعروضة في هذا الملف: 2 · المحذوفة: 3', 'العملة USD — 2 معروضة من أصل 5 سجلاً']] as $locale => $texts) {
            $html = implode('', (new ReservationReportPdf(2))->html(new ReservationReportTable($locale, false), $export, $this->filters()));
            foreach ($texts as $text) {
                $this->assertStringContainsString(e($text), $html, $locale);
            }
            $this->assertSame(1, substr_count($html, 'class="omitted"'), $locale);
            $this->assertStringContainsString('TKT-2026-000005', $html);
            $this->assertStringContainsString('TKT-2026-000004', $html);
            $this->assertStringNotContainsString('TKT-2026-000003', $html, 'Only the newest rows are listed.');
            // The totals are still the whole selection's.
            $this->assertStringContainsString('500.000', $html);
        }
    }

    public function test_pdf_without_any_result_says_so_for_both_sections(): void
    {
        $empty = ['tickets' => LazyCollection::empty(), 'ground' => LazyCollection::empty(), 'ticket_totals' => [], 'ground_totals' => []] + $this->export();
        $html = implode('', (new ReservationReportPdf)->html(new ReservationReportTable('ar', false), $empty, $this->filters()));
        $this->assertSame(2, substr_count($html, e(__('reservation_report.empty_filtered', [], 'ar'))));
        $this->assertStringNotContainsString('<table class="data"', $html);
    }

    #[RequiresPhpExtension('gd')]
    #[RequiresFunction('imagecreatefromwebp')]
    public function test_pdf_renders_in_both_languages_with_the_bundled_arabic_font_and_no_fetch(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $raw = (new ReservationReportPdf)->render($this->export(), $this->filters(), $locale);
            $this->assertStringStartsWith('%PDF-', $raw);
            $this->assertMatchesRegularExpression('/%%EOF\s*\z/', $raw);
            $this->assertStringContainsString('IBMPlexSansArabic', $raw);
            $this->assertSame(2, substr_count($raw, '/Subtype /Image'), 'Only the logo (colour and alpha planes).');
            $this->assertStringNotContainsString('evil.test', $raw);
        }
    }

    public function test_filenames_come_from_the_period_only(): void
    {
        $period = ['from' => '2026-11-01', 'to' => '2026-11-30'];
        $this->assertSame('reservation-report-tickets-2026-11-01-2026-11-30.csv', ReservationReportTable::filename('tickets', $period, 'csv'));
        $this->assertSame('reservation-report-all-2026-11-01-2026-11-30.pdf', ReservationReportTable::filename('all', $period, 'pdf'));
    }
}
