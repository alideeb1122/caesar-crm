<?php

namespace Tests\Unit;

use App\Reservations\TicketPdfText;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TicketPdfFixtures;

/** TKT-PDF-INTAKE: local text rows from synthetic PDFs only; no real ticket and no external program are involved. */
class TicketPdfTextTest extends TestCase
{
    private function failure(string $pdf): int
    {
        try {
            (new TicketPdfText)->lines($pdf);
        } catch (RuntimeException $error) {
            return $error->getCode();
        }
        $this->fail('Expected the PDF to be refused.');
    }

    /** One page with the given raw content stream and font F1 (WinAnsi Helvetica unless given). */
    private function page(string $content, bool $compress = true, string $font = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'): string
    {
        $data = $compress ? gzcompress($content) : $content;
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
            4 => '<< /Length '.strlen($data).($compress ? ' /Filter /FlateDecode' : '')." >>\nstream\n".$data."\nendstream",
            5 => $font,
        ];
        $pdf = "%PDF-1.4\n";
        foreach ($objects as $number => $body) {
            $pdf .= $number." 0 obj\n".$body."\nendobj\n";
        }

        return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\n%%EOF\n";
    }

    public function test_both_writers_give_the_same_visual_rows_with_cell_breaks(): void
    {
        $expected = ['PNR   :7Q4XKD', 'Date   :12 Nov 2026, Thu', 'Status   :Confirmed', 'OUTBOUND   Example Air', '20 Nov 2026, Fri   20 Nov 2026, Fri   Economy', '08:15   11:30',
            'Passenger Name   Type   Ticket No', 'MR TESTER CHARLIE   Adult   4401234567890'];
        foreach (['simple', 'composite'] as $style) {
            $lines = (new TicketPdfText)->lines(TicketPdfFixtures::$style(TicketPdfFixtures::template(3)));
            $this->assertSame($expected, array_values(array_intersect($lines, $expected)), $style);
            $this->assertSame('PNR   :7Q4XKD', $lines[0], $style);
        }
    }

    public function test_composite_codes_are_read_only_through_to_unicode_never_guessed(): void
    {
        $this->assertContains('Airline PNR: ZQ-4KXQZT   Booking REF: 731905', (new TicketPdfText)->lines(TicketPdfFixtures::composite(TicketPdfFixtures::template(4))));
        $this->assertSame([], (new TicketPdfText)->lines(TicketPdfFixtures::composite(TicketPdfFixtures::template(4), false)));
    }

    public function test_pages_follow_the_page_tree_and_stop_at_the_page_limit(): void
    {
        $pages = array_map(fn (int $number): array => [[[40, 'Page '.$number]]], range(1, TicketPdfText::MAX_PAGES + 2));
        $this->assertSame(array_map(fn (int $number): string => 'Page '.$number, range(1, TicketPdfText::MAX_PAGES)),
            (new TicketPdfText)->lines(TicketPdfFixtures::simple($pages)));
    }

    public function test_string_escapes_kerning_gaps_matrices_and_leading_are_honoured(): void
    {
        // Octal and paired-parenthesis escapes; a large TJ offset is a cell gap, a small one joins; T* and ' move down by TL.
        $content = 'BT /F1 10 Tf 14 TL 50 700 Td (RESERVATION NUMBER \\050PNR\\051) Tj [(   )-3000(AB12CD)] TJ T* (DATE \\(OF\\) BOOKING) Tj'
            ." (Passenger) ' [(Na) -20 (me)] TJ ET\n"
            .'q 2 0 0 2 0 0 cm BT /F1 5 Tf 25 300 Td (Scaled row) Tj ET Q';
        $this->assertSame(['RESERVATION NUMBER (PNR)   AB12CD', 'DATE (OF) BOOKING', 'PassengerName', 'Scaled row'], (new TicketPdfText)->lines($this->page($content)));
        $this->assertSame(['Plain'], (new TicketPdfText)->lines($this->page('BT /F1 9 Tf 10 10 Td (Plain) Tj ET', false)));
    }

    public function test_inline_images_and_unknown_operators_do_not_break_the_text(): void
    {
        $content = "BI /W 2 /H 1 /BPC 8 /CS /G ID \x00\xFF(Tj) EI\nBT /F1 9 Tf 10 700 Td /Span << /MCID 0 >> BDC (Shown) Tj EMC ET";
        $this->assertSame(['Shown'], (new TicketPdfText)->lines($this->page($content)));
    }

    public function test_image_only_pdf_has_no_lines(): void
    {
        $this->assertSame([], (new TicketPdfText)->lines(TicketPdfFixtures::imageOnly()));
    }

    public function test_encrypted_malformed_and_over_limit_files_are_refused_with_a_reason(): void
    {
        $this->assertSame(TicketPdfText::ENCRYPTED, $this->failure(TicketPdfFixtures::simple(TicketPdfFixtures::template(3), true)));
        $this->assertSame(TicketPdfText::MALFORMED, $this->failure("\x89PNG\r\n\x1a\n not a pdf"));
        $this->assertSame(TicketPdfText::MALFORMED, $this->failure("%PDF-1.7\n1 0 obj << /Type /Catalog"));
        $this->assertSame(TicketPdfText::MALFORMED, $this->failure(substr(TicketPdfFixtures::simple(TicketPdfFixtures::template(3)), 0, 60)));
        // 17 MiB of spaces compress to a few KiB: inflating stops at the fixed limit instead of exhausting memory.
        $this->assertSame(TicketPdfText::TOO_COMPLEX, $this->failure($this->page(str_repeat(' ', 17 * 1024 * 1024))));
        // A font declaring an enormous width range is refused before any table is built.
        $this->assertSame(TicketPdfText::TOO_COMPLEX, $this->failure($this->page('BT /F1 9 Tf 10 10 Td <0001> Tj ET', true,
            '<< /Type /Font /Subtype /Type0 /BaseFont /X /Encoding /Identity-H /DescendantFonts [<< /Type /Font /Subtype /CIDFontType2 /W [0 900000 500] >>] >>')));
    }
}
