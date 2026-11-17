<?php

namespace Tests\Unit;

use App\Reservations\TicketPdfSuggestions;
use App\Reservations\TicketPdfText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TicketPdfFixtures;

/** TKT-PDF-INTAKE: the five template-shaped synthetic tickets and the cases where a field must stay empty. */
class TicketPdfSuggestionsTest extends TestCase
{
    private function suggest(array $lines): array
    {
        return (new TicketPdfSuggestions)->suggest($lines);
    }

    public static function templates(): array
    {
        $cases = [];
        foreach ([1 => 'itinerary', 2 => 'itinerary', 3 => 'summary', 4 => 'airline_booking', 5 => 'itinerary'] as $number => $format) {
            foreach (['simple', 'composite'] as $style) {
                $cases["template $number $style"] = [$number, $style, $format];
            }
        }

        return $cases;
    }

    #[DataProvider('templates')]
    public function test_each_template_suggests_only_its_own_labelled_values(int $number, string $style, string $format): void
    {
        $result = $this->suggest((new TicketPdfText)->lines(TicketPdfFixtures::$style(TicketPdfFixtures::template($number))));

        $this->assertSame($format, $result['format']);
        $expected = TicketPdfFixtures::VALUES[$number];
        ksort($expected);
        $fields = $result['fields'];
        ksort($fields);
        $this->assertSame($expected, $fields);
        // Only template 4 prints a booking reference; the others never get one from the PNR, URL, order or agency numbers.
        $this->assertSame($number === 4 ? [] : ['booking_reference' => 'not_in_layout'], $result['missing']);
    }

    public function test_template_four_maps_airline_pnr_and_booking_reference_independently(): void
    {
        $lines = (new TicketPdfText)->lines(TicketPdfFixtures::simple(TicketPdfFixtures::template(4)));
        $this->assertSame(['ZQ-4KXQZT', '731905'], [$this->suggest($lines)['fields']['pnr'], $this->suggest($lines)['fields']['booking_reference']]);

        // Swapping the printed positions swaps nothing: each value follows its own label.
        $swapped = str_replace('Airline PNR: ZQ-4KXQZT   Booking REF: 731905', 'Booking REF: 731905   Airline PNR: ZQ-4KXQZT', $lines);
        $this->assertSame(['ZQ-4KXQZT', '731905'], [$this->suggest($swapped)['fields']['pnr'], $this->suggest($swapped)['fields']['booking_reference']]);

        // A missing booking reference stays empty instead of repeating the PNR, and the PNR is kept.
        $blank = str_replace('Booking REF: 731905', 'Booking REF:', $lines);
        $this->assertSame(['ZQ-4KXQZT', 'not_found'], [$this->suggest($blank)['fields']['pnr'], $this->suggest($blank)['missing']['booking_reference']]);
    }

    public function test_booking_and_issue_dates_never_stand_in_for_the_departure(): void
    {
        $itinerary = (new TicketPdfText)->lines(TicketPdfFixtures::simple(TicketPdfFixtures::template(5)));
        // Segments printed without times: only the booking, issue and ticket issue dates remain, so no departure.
        $withoutTimes = array_map(fn (string $line): string => preg_replace('/(\b20[0-9]{2})\s+[0-9]{2}:[0-9]{2}\b/', '$1', $line), $itinerary);
        $this->assertSame('not_found', $this->suggest($withoutTimes)['missing']['flight_datetime']);
        $this->assertSame('ZXKQ7T', $this->suggest($withoutTimes)['fields']['pnr']);

        $summary = (new TicketPdfText)->lines(TicketPdfFixtures::simple(TicketPdfFixtures::template(3)));
        $noOutboundTime = array_values(array_filter($summary, fn (string $line): bool => $line !== '08:15   11:30'));
        $this->assertSame('not_found', $this->suggest($noOutboundTime)['missing']['flight_datetime'], 'the header Date: is the booking date');
        $noOutboundDate = str_replace('20 Nov 2026, Fri   20 Nov 2026, Fri', 'Date to be confirmed', $summary);
        $this->assertSame('not_found', $this->suggest($noOutboundDate)['missing']['flight_datetime'], 'the inbound block is not the departure');

        $booking = (new TicketPdfText)->lines(TicketPdfFixtures::simple(TicketPdfFixtures::template(4)));
        $noDate = array_map(fn (string $line): string => str_replace('21 Nov, 2026', 'TBA', $line), $booking);
        $this->assertSame('not_found', $this->suggest($noDate)['missing']['flight_datetime']);
    }

    public function test_numeric_or_impossible_dates_are_left_empty(): void
    {
        $itinerary = (new TicketPdfText)->lines(TicketPdfFixtures::simple(TicketPdfFixtures::template(1)));
        foreach (['Sun, 15/11/2026 10:30', 'Sun, 31 Nov 2026 10:30', 'Sun, 15 Nov 2026 25:10', 'Sun, 15 Novx 2026 10:30'] as $printed) {
            $changed = array_map(fn (string $line): string => str_replace(['Sun, 15 Nov 2026   10:30', 'Sun, 15 Nov 2026 10:30'], $printed, $line), $itinerary);
            // The next printed date-time is check-in, not departure: with an unreadable departure the field stays empty.
            $this->assertSame('not_found', $this->suggest($changed)['missing']['flight_datetime'] ?? null, $printed);
        }
        $this->assertSame('2026-11-15T10:30', $this->suggest($itinerary)['fields']['flight_datetime']);
    }

    public function test_several_passengers_or_conflicting_pnrs_are_ambiguous_not_guessed(): void
    {
        $itinerary = (new TicketPdfText)->lines(TicketPdfFixtures::simple(TicketPdfFixtures::template(2)));
        $two = [];
        foreach ($itinerary as $line) {
            $two[] = $line;
            if ($line === 'MR TESTER BRAVO') {
                $two[] = 'MRS TESTER BRAVO';
            }
        }
        $this->assertSame('ambiguous', $this->suggest($two)['missing']['passenger_name']);
        $this->assertSame('40817263', $this->suggest($two)['fields']['pnr']);

        $conflict = [...$itinerary, 'RESERVATION NUMBER (PNR)   ZZ9999'];
        $this->assertSame('ambiguous', $this->suggest($conflict)['missing']['pnr']);
        // The same value printed twice is still one PNR.
        $this->assertSame('40817263', $this->suggest([...$itinerary, 'RESERVATION NUMBER (PNR)   40817263'])['fields']['pnr']);

        $summary = (new TicketPdfText)->lines(TicketPdfFixtures::simple(TicketPdfFixtures::template(3)));
        $children = str_replace('MR TESTER CHARLIE   Adult   4401234567890', "MR TESTER CHARLIE   Adult   4401234567890\nMSTR TESTER JUNIOR   Child   4401234567891", $summary);
        $this->assertSame('ambiguous', $this->suggest(explode("\n", implode("\n", $children)))['missing']['passenger_name']);
    }

    public function test_unknown_layouts_and_malformed_values_suggest_nothing(): void
    {
        $this->assertSame(['format' => null, 'fields' => [], 'missing' => []], $this->suggest(['Invoice 2026-0012', 'PNR AB12CD', 'Passenger Name', 'MR SOMEONE']));
        $this->assertSame(['format' => null, 'fields' => [], 'missing' => []], $this->suggest([]));

        $summary = (new TicketPdfText)->lines(TicketPdfFixtures::simple(TicketPdfFixtures::template(3)));
        $badPnr = str_replace('PNR   :7Q4XKD', 'PNR   :see email', $summary);
        $this->assertSame('not_found', $this->suggest($badPnr)['missing']['pnr']);
        $badName = str_replace('MR TESTER CHARLIE', 'MR TESTER <b>', $summary);
        $this->assertSame('not_found', $this->suggest($badName)['missing']['passenger_name']);
    }
}
