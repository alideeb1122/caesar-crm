<?php

namespace App\Reservations;

/**
 * TKT-PDF-INTAKE: suggested ticket fields from the text rows of a ticket PDF (TicketPdfText), for the employee to check before
 * the normal save. Three label families cover the five initial layouts:
 * - itinerary: "RESERVATION NUMBER (PNR)" with "TRAVEL SEGMENTS" (templates 1, 2 and 5: with or without the browser print
 *   header, a ticket issue date, and one or more segments laid out in either column order);
 * - summary: "PNR :" with "Status :" and an "OUTBOUND" block (template 3);
 * - airline_booking: "Airline PNR:" with "Booking REF:" (template 4), the only layout that prints a booking reference.
 * A field is read only from its own label or block, and stays empty when it is absent, repeated with different values or not
 * in the expected shape. A booking reference is never derived from the PNR, a file name or any other reference; supplier,
 * prices and other values are never suggested. Departure is the first segment's printed date and time; booking and issue
 * dates never stand in for it, and numeric day/month dates are not read.
 */
final class TicketPdfSuggestions
{
    public const FIELDS = ['pnr', 'booking_reference', 'passenger_name', 'flight_datetime'];

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    private const MONTH_NAMES = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

    private const PNR = '/\A[A-Z0-9]{5,10}\z/';

    private const TITLE = '/\A(?:MR|MRS|MS|MISS|MSTR|MASTER|DR|CHD|INF)\.?\s+\S/i';

    /** Weekday, day, month name, year and time: "Sun, 15 Nov 2026   10:30". */
    private const SEGMENT_DATETIME = '/\b(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)[a-z]*\.?,?\s+([0-9]{1,2})\s+([A-Za-z]{3,9})\.?,?\s+([0-9]{4})\s+([0-9]{1,2}):([0-9]{2})\b/';

    /** A cell holding only a day, month name and year, optionally with a trailing weekday: "20 Nov 2026, Fri", "21 Nov, 2026". */
    private const DATE_CELL = '/\A([0-9]{1,2})\s+([A-Za-z]{3,9})\.?,?\s+([0-9]{4})(?:,\s*[A-Za-z]{3,9}\.?)?\z/';

    /** Anything printed like a date, named or numeric; the first one in a departure column decides whether it is read. */
    private const DATE_LIKE = '/\b[0-9]{1,2}(?:\s+[A-Za-z]{3,9}\.?,?\s+|[\/.-][0-9]{1,2}[\/.-])[0-9]{2,4}\b/';

    /** The heading that ends a segment block. */
    private const BLOCK_END = '/\A\s*(?:INBOUND|OUTBOUND|RETURN|Passenger Name)\b/i';

    /**
     * fields holds only reliable values; missing maps each other field to not_found, ambiguous or not_in_layout. An unknown
     * layout has no format and suggests nothing.
     *
     * @param  list<string>  $lines
     * @return array{format: ?string, fields: array<string, string>, missing: array<string, string>}
     */
    public function suggest(array $lines): array
    {
        $lines = array_values(array_map(fn (string $line): string => rtrim(str_replace("\u{00A0}", ' ', $line)), $lines));
        $has = fn (string $pattern): bool => preg_grep($pattern, $lines) !== [];
        $format = match (true) {
            $has('/\bAirline PNR\s*:/i') && $has('/\bBooking REF\s*:/i') => 'airline_booking',
            $has('/\bRESERVATION NUMBER\s*\(PNR\)/i') && $has('/\A\s*TRAVEL SEGMENTS\s*\z/i') => 'itinerary',
            $has('/\A\s*PNR\s*:/i') && $has('/\A\s*Status\s*:/i') && $has('/\A\s*OUTBOUND\b/i') => 'summary',
            default => null,
        };
        if ($format === null) {
            return ['format' => null, 'fields' => [], 'missing' => []];
        }
        $found = match ($format) {
            'itinerary' => [
                'pnr' => $this->single($this->labelled($lines, '/\bRESERVATION NUMBER\s*\(PNR\)\s*(.*)\z/i'), self::PNR),
                'booking_reference' => 'not_in_layout',
                'passenger_name' => $this->passenger($lines, '/\APassenger Name(?:\(s\))?\z/i', '/\A(?:PASSENGER\b|AGENCY\b|TRAVEL SEGMENTS|E[ -]?TICKET)/'),
                'flight_datetime' => $this->segmentDeparture($lines),
            ],
            'summary' => [
                'pnr' => $this->single($this->labelled($lines, '/\A\s*PNR\s*:\s*(.*)\z/i'), self::PNR),
                'booking_reference' => 'not_in_layout',
                'passenger_name' => $this->passenger($lines, '/\APassenger Name\z/i'),
                'flight_datetime' => $this->blockDeparture($lines, '/\A([0-9]{1,2}):([0-9]{2})\z/', false),
            ],
            'airline_booking' => [
                'pnr' => $this->single($this->labelled($lines, '/\bAirline PNR\s*:\s*(\S*)/i'), '/\A(?:[A-Z0-9]{2}-)?[A-Z0-9]{5,8}\z/'),
                'booking_reference' => $this->single($this->labelled($lines, '/\bBooking REF\s*:\s*(\S*)/i'), '/\A[A-Z0-9][A-Z0-9-]{3,19}\z/'),
                'passenger_name' => $this->passenger($lines, '/\APassenger Name\z/i'),
                'flight_datetime' => $this->blockDeparture($lines, '/\A[A-Z]{3}\s+([0-9]{1,2}):([0-9]{2})\z/', true),
            ],
        };
        $fields = [];
        $missing = [];
        foreach (self::FIELDS as $field) {
            if (is_array($found[$field])) {
                $fields[$field] = $found[$field][0];
            } else {
                $missing[$field] = $found[$field];
            }
        }

        return ['format' => $format, 'fields' => $fields, 'missing' => $missing];
    }

    /** @return list<string> the trimmed text captured after a label on every line that has it */
    private function labelled(array $lines, string $pattern): array
    {
        $values = [];
        foreach ($lines as $line) {
            if (preg_match($pattern, $line, $match) === 1) {
                $values[] = trim($match[1]);
            }
        }

        return $values;
    }

    /** [value] when the label's values agree on one value of the expected shape; otherwise the reason it is left empty. */
    private function single(array $values, string $shape): array|string
    {
        $valid = array_values(array_unique(array_filter($values, fn (string $value): bool => preg_match($shape, $value) === 1)));

        return match (count($valid)) {
            0 => 'not_found',
            1 => [$valid[0]],
            default => 'ambiguous',
        };
    }

    /**
     * The one passenger listed under the "Passenger Name" heading: lines whose first cell starts with a title, until a line
     * that is neither a title row nor detail (or $stop for layouts with passport/birth detail lines). A trailing passenger type
     * such as "(Adult)" is not part of the name. More than one listed name is ambiguous: one ticket keeps one typed name.
     */
    private function passenger(array $lines, string $heading, ?string $stop = null): array|string
    {
        $start = null;
        foreach ($lines as $index => $line) {
            if (preg_match($heading, $this->cells($line)[0]) === 1) {
                $start = $index;
                break;
            }
        }
        if ($start === null) {
            return 'not_found';
        }
        $names = [];
        foreach (array_slice($lines, $start + 1, 40) as $line) {
            $cell = $this->cells($line)[0];
            if ($cell === '') {
                continue;
            }
            if (preg_match(self::TITLE, $cell) !== 1) {
                if ($stop === null ? $names !== [] : preg_match($stop, $cell) === 1) {
                    break;
                }

                continue;
            }
            $name = trim(preg_replace('/\s+/u', ' ', preg_replace('/\s*\((?:Adult|Child|Infant)\)\z/i', '', $cell)));
            if (mb_strlen($name, 'UTF-8') > TicketInput::NAME_MAX || preg_match('/\A\p{L}[\p{L}\p{M} .\'\/-]*\z/u', $name) !== 1) {
                return 'not_found';
            }
            $names[] = $name;
        }
        $names = array_values(array_unique($names));

        return match (count($names)) {
            0 => 'not_found',
            1 => [$names[0]],
            default => 'ambiguous',
        };
    }

    /**
     * The first date printed after "TRAVEL SEGMENTS" is the first segment's departure; it is read only as a full weekday,
     * named-month date and time at that very place. Otherwise the field stays empty: a later check-in or arrival time is never
     * taken instead.
     */
    private function segmentDeparture(array $lines): array|string
    {
        $start = array_key_first(preg_grep('/\A\s*TRAVEL SEGMENTS\s*\z/i', $lines));
        foreach (array_slice($lines, $start + 1, 30) as $line) {
            if (preg_match(self::DATE_LIKE, $line, $first, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            if (preg_match(self::SEGMENT_DATETIME, $line, $match, PREG_OFFSET_CAPTURE) === 1 && $match[1][1] === $first[0][1]) {
                return $this->datetime($match[1][0], $match[2][0], $match[3][0], $match[4][0], $match[5][0]);
            }

            return 'not_found';
        }

        return 'not_found';
    }

    /**
     * The first "OUTBOUND" block's departure column, read from the first cell of each filled row up to the next block heading:
     * the first date cell then a time cell on the next row (summary), or a "CODE hh:mm" cell then the first date within four
     * rows (airline_booking). The first date-like cell decides; one not in the named-month shape leaves the field empty.
     */
    private function blockDeparture(array $lines, string $time, bool $timeFirst): array|string
    {
        $start = array_key_first(preg_grep('/\A\s*OUTBOUND\b/i', $lines));
        $cells = [];
        foreach (array_slice($lines, $start + 1, 12) as $line) {
            if (preg_match(self::BLOCK_END, $line) === 1) {
                break;
            }
            if (trim($line) !== '') {
                $cells[] = $this->cells($line)[0];
            }
        }
        $date = fn (string $cell): array|string|null => preg_match(self::DATE_LIKE, $cell) !== 1 ? null
            : (preg_match(self::DATE_CELL, $cell, $match) === 1 ? $match : 'not_found');
        foreach ($cells as $index => $cell) {
            if ($timeFirst ? preg_match($time, $cell, $clock) !== 1 : ($day = $date($cell)) === null) {
                continue;
            }
            if ($timeFirst) {
                foreach (array_slice($cells, $index + 1, 4) as $next) {
                    if (($day = $date($next)) !== null) {
                        break;
                    }
                }
            } elseif (is_array($day) && preg_match($time, $cells[$index + 1] ?? '', $clock) !== 1) {
                $day = 'not_found';
            }

            return is_array($day ?? null) ? $this->datetime($day[1], $day[2], $day[3], $clock[1], $clock[2]) : 'not_found';
        }

        return 'not_found';
    }

    /** A real calendar date and time with a named month, as the form's YYYY-MM-DDTHH:MM; anything else is not read. */
    private function datetime(string $day, string $month, string $year, string $hour, string $minute): array|string
    {
        $key = strtolower(substr($month, 0, 3));
        $known = isset(self::MONTHS[$key]) && (strlen($month) === 3 || in_array(strtolower($month), [...self::MONTH_NAMES, 'sept'], true));
        if (! $known || ! checkdate(self::MONTHS[$key], (int) $day, (int) $year) || (int) $year < 2000 || (int) $year > 2100 || (int) $hour > 23 || (int) $minute > 59) {
            return 'not_found';
        }

        return [sprintf('%04d-%02d-%02dT%02d:%02d', $year, self::MONTHS[$key], $day, $hour, $minute)];
    }

    /** @return non-empty-list<string> the row's cells: text separated by two or more spaces */
    private function cells(string $line): array
    {
        return preg_split('/ {2,}/', trim($line));
    }
}
