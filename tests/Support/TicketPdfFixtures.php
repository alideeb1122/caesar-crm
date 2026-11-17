<?php

namespace Tests\Support;

/**
 * TKT-PDF-INTAKE synthetic ticket PDFs. The five layouts follow the masked structural samples (labels, row and column order);
 * every value is invented, none is copied from a real ticket. Two writers cover what generators emit: "simple" (one WinAnsi
 * font, a classic cross-reference table, Flate content) and "composite" (a browser-like Identity-H font with ToUnicode and
 * widths, a flipped page matrix, words drawn one by one, objects in an object stream and a cross-reference stream).
 *
 * A page is a list of rows from the top; a row is a list of [x in points, text] cells; an empty row leaves a gap.
 */
final class TicketPdfFixtures
{
    public const VALUES = [
        1 => ['pnr' => 'Q7K2ZD', 'passenger_name' => 'MR TESTER ALPHA', 'flight_datetime' => '2026-11-15T10:30'],
        2 => ['pnr' => '40817263', 'passenger_name' => 'MR TESTER BRAVO', 'flight_datetime' => '2026-11-18T09:40'],
        3 => ['pnr' => '7Q4XKD', 'passenger_name' => 'MR TESTER CHARLIE', 'flight_datetime' => '2026-11-20T08:15'],
        4 => ['pnr' => 'ZQ-4KXQZT', 'booking_reference' => '731905', 'passenger_name' => 'Mr TESTER DELTA', 'flight_datetime' => '2026-11-21T14:20'],
        5 => ['pnr' => 'ZXKQ7T', 'passenger_name' => 'MR TESTER ECHO', 'flight_datetime' => '2026-11-25T23:55'],
    ];

    /** @return list<list<list<array{0: float, 1: string}>>> */
    public static function template(int $number): array
    {
        return match ($number) {
            1 => self::itinerary('Q7K2ZD', 'MR TESTER ALPHA', [
                ['Sun, 15 Nov 2026', '10:30', 'Sun, 15 Nov 2026', '07:30', 'Sun, 15 Nov 2026', '12:45', 'ZQ481'],
            ], printed: true, ticketIssue: false, departureFirst: true),
            2 => self::itinerary('40817263', 'MR TESTER BRAVO', [
                ['Wed, 18 Nov 2026', '09:40', 'Wed, 18 Nov 2026', '06:40', 'Wed, 18 Nov 2026', '11:10', 'ZQ211'],
                ['Fri, 27 Nov 2026', '18:05', 'Fri, 27 Nov 2026', '15:05', 'Fri, 27 Nov 2026', '19:35', 'ZQ212'],
            ], printed: false, ticketIssue: true, departureFirst: false),
            3 => self::summary(),
            4 => self::airlineBooking(),
            5 => self::itinerary('ZXKQ7T', 'MR TESTER ECHO', [
                ['Wed, 25 Nov 2026', '23:55', 'Wed, 25 Nov 2026', '20:55', 'Thu, 26 Nov 2026', '02:10', 'ZQ735'],
                ['Tue, 01 Dec 2026', '04:20', 'Tue, 01 Dec 2026', '01:20', 'Tue, 01 Dec 2026', '06:35', 'ZQ736'],
            ], printed: true, ticketIssue: true, departureFirst: true),
        };
    }

    /**
     * Templates 1, 2 and 5: booking, issue and optional ticket issue dates before the segments; a segment either prints its
     * departure alone on the origin row with check-in on the next row (departureFirst) or departure and check-in side by side.
     */
    private static function itinerary(string $pnr, string $name, array $segments, bool $printed, bool $ticketIssue, bool $departureFirst): array
    {
        $page = [];
        if ($printed) {
            $page[] = [[20, '11/17/26, 9:05 AM'], [330, ':: Air Travel Itinerary']];
        }
        array_push($page, [[460, 'Example Travel']], [[460, 'Tel: +000 (00) 0000']], [], [[230, 'RESERVATION CONFIRMED']], [],
            [[40, 'RESERVATION NUMBER (PNR)'], [220, $pnr]], [[40, 'DATE OF BOOKING'], [220, '02 Nov 2026']], [[40, 'DATE OF ISSUE'], [220, '03 Nov 2026']]);
        if ($ticketIssue) {
            $page[] = [[40, 'TICKET ISSUE DATE'], [220, '03 Nov 2026']];
        }
        array_push($page, [[40, 'PASSENGER DETAILS']], [[120, 'Passenger Name(s)']], [[20, $name]], [[20, 'Passport No.'], [100, '-'], [120, 'P00000000']],
            [[20, 'Date Of Birth'], [100, '-'], [120, '01 Jan 1990']], [[40, 'PASSENGER CONTACT DETAILS']],
            [[20, 'TESTER, CONTACT'], [200, 'contact@example.test'], [400, '000-000-0000000']],
            [[40, 'AGENCY DETAILS']], [[20, 'Example Agency (EXA)'], [210, 'IATA Code: 0/0'], [320, '9988776655443']],
            [[40, 'TRAVEL SEGMENTS']], [[60, 'FLIGHT'], [140, 'ORIGIN /'], [250, 'DEPARTURE /'], [390, 'CHECK-IN FROM'], [510, 'CLASS OF'], [565, 'STATUS']],
            [[140, 'DESTINATION'], [250, 'ARRIVAL'], [510, 'SERVICE']]);
        foreach ($segments as [$departureDay, $departureTime, $checkinDay, $checkinTime, $arrivalDay, $arrivalTime, $flight]) {
            if ($departureFirst) {
                array_push($page, [[140, 'Origin International'], [250, $departureDay], [345, $departureTime]],
                    [[140, 'Airport'], [390, $checkinDay], [480, $checkinTime], [510, 'Economy'], [565, 'OK']],
                    [[60, $flight], [140, 'Destination Airport'], [250, $arrivalDay], [345, $arrivalTime], [520, 'Y']]);
            } else {
                array_push($page, [[140, 'Origin Airport'], [250, $departureDay], [345, $departureTime], [390, $checkinDay], [480, $checkinTime], [510, 'Economy']],
                    [[60, $flight], [520, 'Y'], [565, 'OK']], [[140, 'Destination'], [250, $arrivalDay], [345, $arrivalTime]]);
            }
            array_push($page, [[140, 'Duration:'], [200, '01:30'], [250, 'Baggage:'], [310, '30 KG']], []);
        }
        array_push($page, [[40, 'E TICKET DETAILS']], [[160, 'Passenger Name(s)'], [380, 'Sector'], [440, 'Flight'], [490, 'E TICKET NUMBER']],
            [[20, $name], [380, 'AAA/BBB'], [440, $segments[0][6]], [490, '4400000000001/1']]);
        $pages = [$page, [[[20, 'GENERAL ITINERARY TERMS AND CONDITIONS']], [[40, 'Passengers must arrive at the airport three hours before the flight departure time.']]]];
        if ($printed) {
            $pages[0][] = [[20, 'https://booking.example.test/itinerary?pnr='.$pnr.'&lang=en'], [540, '1/2']];
        }

        return $pages;
    }

    /** Template 3: right-hand header with PNR, an order reference and the booking date; outbound and inbound blocks. */
    private static function summary(): array
    {
        return [[
            [[300, 'PNR'], [350, ':7Q4XKD']], [[300, 'Order ID'], [350, ':ORD8812345']], [[300, 'Date'], [350, ':12 Nov 2026, Thu']], [[300, 'Status'], [350, ':Confirmed']], [],
            [[40, 'OUTBOUND'], [330, 'Example Air']], [],
            [[20, '20 Nov 2026, Fri'], [250, '20 Nov 2026, Fri'], [380, 'Economy']], [[20, '08:15'], [250, '11:30']], [[20, 'AAA'], [250, 'BBB'], [380, '481']],
            [[20, "Origin Int'l Airport"], [140, '3 hrs 15 min'], [250, "Destination Int'l"]], [[250, 'Terminal: 1'], [380, '30 Kg, 7 Kg']], [],
            [[40, 'INBOUND'], [330, 'Example Air']], [],
            [[20, '27 Nov 2026, Fri'], [250, '27 Nov 2026, Fri'], [380, 'Economy']], [[20, '18:40'], [250, '21:55']], [[20, 'BBB'], [250, 'AAA'], [380, '482']],
            [[20, "Destination Int'l"], [140, '3 hrs 15 min'], [250, "Origin Int'l Airport"]], [],
            [[60, 'Passenger Name'], [260, 'Type'], [370, 'Ticket No']], [[65, 'MR TESTER CHARLIE'], [260, 'Adult'], [370, '4401234567890']], [],
            [[30, 'TESTER - EXAMPLE - CONTACT'], [190, 'contact@example.test'], [380, '000000000000000']],
        ]];
    }

    /** Template 4: the airline PNR and the booking reference side by side, then fares and a two-column outbound block. */
    private static function airlineBooking(): array
    {
        return [[
            [[340, '000000000000000']], [[340, 'contact@example.test']], [],
            [[20, 'Airline PNR: ZQ-4KXQZT'], [400, 'Booking REF: 731905']], [],
            [[25, 'Passenger Name'], [230, 'Ticket No.'], [360, 'Price']], [[25, 'Mr TESTER DELTA (Adult)'], [230, '4405556667778'], [360, '$ 412.50']], [],
            [[30, 'OUTBOUND'], [520, '-']], [[460, '-']],
            [[25, 'DXB 14:20'], [230, 'BEY 16:05']], [[460, 'Economy']],
            [[25, 'Origin City'], [140, 'Example Air'], [230, 'Destination Int'], [460, 'Business']],
            [[25, '21 Nov, 2026'], [140, 'Flight No: 412'], [230, '21 Nov, 2026']], [[25, 'Terminal: 1'], [230, 'Terminal: 2'], [460, '30 KG']], [],
            [[180, 'Duration: 1h 45min to BEY']], [[460, '-']],
            [[25, 'BEY 09:00'], [230, 'DXB 13:10'], [460, 'Economy']],
            [[25, 'Destination Int'], [140, 'Example Air'], [230, 'Origin City'], [460, 'Business']],
            [[25, '28 Nov, 2026'], [140, 'Flight No: 413'], [230, '28 Nov, 2026']],
        ]];
    }

    /** One WinAnsi Type1 font (no Widths), a classic xref table and Flate content; optional /Encrypt in the trailer. */
    public static function simple(array $pages, bool $encrypted = false): string
    {
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'];
        $kids = [];
        $next = 4;
        foreach ($pages as $rows) {
            $content = '';
            foreach ($rows as $index => $row) {
                foreach ($row as [$x, $text]) {
                    $escaped = strtr(mb_convert_encoding($text, 'Windows-1252', 'UTF-8'), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
                    $content .= sprintf("BT /F1 9 Tf %.2F %.2F Td (%s) Tj ET\n", $x, 800 - 13 * $index, $escaped);
                }
            }
            $stream = gzcompress($content);
            $objects[$next] = '<< /Length '.strlen($stream)." /Filter /FlateDecode >>\nstream\n".$stream."\nendstream";
            $objects[$next + 1] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents '.$next.' 0 R >>';
            $kids[] = ($next + 1).' 0 R';
            $next += 2;
        }
        // Resources are inherited from the page tree.
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' /Resources << /Font << /F1 3 0 R >> >> >>';
        if ($encrypted) {
            $objects[$next] = '<< /Filter /Standard /V 1 /R 2 /O <00> /U <00> /P -4 >>';
        }
        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(max(array_keys($objects)) + 1)."\n0000000000 65535 f \n";
        foreach (range(1, max(array_keys($objects))) as $number) {
            $pdf .= isset($offsets[$number]) ? sprintf("%010d 00000 n \n", $offsets[$number]) : "0000000000 65535 f \n";
        }

        return $pdf.'trailer'."\n<< /Size ".(max(array_keys($objects)) + 1).' /Root 1 0 R'.($encrypted ? ' /Encrypt '.$next.' 0 R' : '')." /ID [<01> <01>] >>\nstartxref\n".$xref."\n%%EOF\n";
    }

    /**
     * Browser-like output: CTM "0.75 0 0 -0.75 0 842", each word placed by its own Tm and drawn with two-byte glyph codes
     * that only the ToUnicode CMap maps back to text (codes are not Unicode; without it nothing is readable), widths from W;
     * dictionaries packed in an object stream, and a real cross-reference stream instead of a table.
     */
    public static function composite(array $pages, bool $toUnicode = true): string
    {
        $glyphs = [];
        $code = function (string $char) use (&$glyphs): int {
            return $glyphs[$char] ??= 3 + count($glyphs);
        };
        $streams = [];
        foreach ($pages as $rows) {
            $content = "q 0.75 0 0 -0.75 0 842 cm\n";
            foreach ($rows as $index => $row) {
                $y = (842 - (800 - 13 * $index)) / 0.75;
                foreach ($row as [$x, $text]) {
                    // Words of a cell are separate runs, one space glyph (600/1000 of 12) apart, like a browser's text runs.
                    $cursor = $x / 0.75;
                    foreach (explode(' ', $text) as $word) {
                        if ($word !== '') {
                            $hex = implode('', array_map(fn (string $char): string => sprintf('%04X', $code($char)), mb_str_split($word)));
                            $content .= sprintf("BT /F1 12 Tf 1 0 0 -1 %.3F %.3F Tm <%s> Tj ET\n", $cursor, $y, $hex);
                        }
                        $cursor += (mb_strlen($word) + 1) * 0.6 * 12;
                    }
                }
            }
            $streams[] = $content."Q\n";
        }
        $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CMapName /Synthetic-UCS def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
            .count($glyphs)." beginbfchar\n";
        foreach ($glyphs as $char => $glyph) {
            $cmap .= sprintf("<%04X> <%s>\n", $glyph, strtoupper(bin2hex(mb_convert_encoding((string) $char, 'UTF-16BE', 'UTF-8'))));
        }
        $cmap .= "endbfchar\nendcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";

        // Direct objects: content streams, the CMap, the object stream and the cross-reference stream.
        $packed = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type0 /BaseFont /SyntheticSans /Encoding /Identity-H /DescendantFonts [4 0 R]'.($toUnicode ? ' /ToUnicode 5 0 R' : '').' >>',
            4 => '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /SyntheticSans /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /DW 1000 /W [3 ['
                .implode(' ', array_fill(0, count($glyphs), 600)).']] >>'];
        $direct = [5 => $cmap];
        $kids = [];
        $next = 6;
        foreach ($streams as $content) {
            $direct[$next] = $content;
            $packed[$next + 1] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$next.' 0 R >>';
            $kids[] = ($next + 1).' 0 R';
            $next += 2;
        }
        $packed[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($packed);
        $objectStream = $next;
        $header = '';
        $body = '';
        foreach ($packed as $number => $dictionary) {
            $header .= $number.' '.strlen($body).' ';
            $body .= $dictionary."\n";
        }
        $compressed = gzcompress($header.$body);
        $pdf = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($direct as $number => $data) {
            $stream = gzcompress($data);
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n<< /Length ".strlen($stream)." /Filter /FlateDecode >>\nstream\n".$stream."\nendstream\nendobj\n";
        }
        $offsets[$objectStream] = strlen($pdf);
        $pdf .= $objectStream." 0 obj\n<< /Type /ObjStm /N ".count($packed).' /First '.strlen($header).' /Length '.strlen($compressed)." /Filter /FlateDecode >>\nstream\n".$compressed."\nendstream\nendobj\n";
        $xrefNumber = $objectStream + 1;
        $offsets[$xrefNumber] = strlen($pdf);
        $rows = pack('CNn', 0, 0, 65535);
        $index = array_flip(array_keys($packed));
        foreach (range(1, $xrefNumber) as $number) {
            $rows .= isset($offsets[$number]) ? pack('CNn', 1, $offsets[$number], 0) : pack('CNn', 2, $objectStream, $index[$number]);
        }
        $xref = gzcompress($rows);
        $pdf .= $xrefNumber." 0 obj\n<< /Type /XRef /Size ".($xrefNumber + 1).' /W [1 4 2] /Root 1 0 R /ID [<02> <02>] /Length '.strlen($xref)
            ." /Filter /FlateDecode >>\nstream\n".$xref."\nendstream\nendobj\n";

        return $pdf."startxref\n".$offsets[$xrefNumber]."\n%%EOF\n";
    }

    /** A scanned ticket: one page that only paints an image, no text operators. */
    public static function imageOnly(): string
    {
        $content = "q 595 0 0 842 0 0 cm /Im1 Do Q\n";
        $pixels = gzcompress(str_repeat("\x80", 4));
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /XObject << /Im1 5 0 R >> >> /Contents 4 0 R >>',
            4 => '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream",
            5 => '<< /Type /XObject /Subtype /Image /Width 2 /Height 2 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length '.strlen($pixels)." >>\nstream\n".$pixels."\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        foreach ($objects as $number => $body) {
            $pdf .= $number." 0 obj\n".$body."\nendobj\n";
        }

        return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\n%%EOF\n";
    }
}
