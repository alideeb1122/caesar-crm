<?php

namespace App\Reservations;

use RuntimeException;
use Throwable;

/**
 * S18-RES-REPORTS B: one section (air tickets or ground transport) as an RFC 4180 CSV of every matching row, in the page
 * language, for a spreadsheet. UTF-8 with a BOM so Arabic opens correctly; CRLF lines. Amounts are the exact DECIMAL text with
 * their own currency column, never a float; references are written as read. A text cell that a spreadsheet would run as a
 * formula (= + - @ or a full-width form, even after leading spaces or control characters, or a leading tab/CR) is prefixed
 * with an apostrophe; only an amount that is a plain decimal keeps its sign and stays a number. Rows are read lazily from the
 * export in chunks and written straight to a private temporary file, so memory stays bounded whatever the row count.
 */
final class ReservationReportCsv
{
    private const DIRECTORY = 'private/reservation-report-export';

    private const FORMULA = '/^(?:[\t\r]|[\s\p{Z}\p{Cc}\p{Cf}]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}])/u';

    /**
     * The complete CSV in a new private temporary file; the caller sends and deletes it. On any failure the file is removed.
     *
     * @param  array  $export  ReservationReport::exportFor*()
     */
    public function file(array $export, string $section, string $locale): string
    {
        $directory = storage_path('app/'.self::DIRECTORY);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The reservations report export directory could not be created.');
        }
        $path = tempnam($directory, 'csv');
        if ($path === false) {
            throw new RuntimeException('The reservations report CSV could not be created.');
        }
        try {
            $stream = fopen($path, 'wb');
            if ($stream === false) {
                throw new RuntimeException('The reservations report CSV could not be opened.');
            }
            try {
                $this->write($export, $section, $locale, $stream);
            } finally {
                fclose($stream);
            }

            return $path;
        } catch (Throwable $error) {
            @unlink($path);

            throw $error;
        }
    }

    /**
     * @param  array  $export  ReservationReport::exportFor*()
     * @param  resource  $stream
     */
    public function write(array $export, string $section, string $locale, $stream): void
    {
        $table = new ReservationReportTable($locale, $export['departments']->count() > 1);
        $columns = $section === 'tickets' ? $table->ticketColumns(true) : $table->groundColumns();
        $money = $section === 'tickets' ? ReservationReportTable::TICKET_MONEY : ReservationReportTable::GROUND_MONEY;
        if (fwrite($stream, "\u{FEFF}") === false) {
            throw new RuntimeException('The reservations report CSV could not be written.');
        }
        $this->line($stream, array_map(fn (string $column): string => self::text($table->heading($column)), $columns));
        foreach ($export[$section] as $row) {
            $cells = $section === 'tickets' ? $table->ticket($row) : $table->ground($row);
            $this->line($stream, array_map(fn (string $column): string => in_array($column, $money, true) ? self::amount($cells[$column]) : self::text($cells[$column]), $columns));
        }
    }

    /** Text a spreadsheet keeps literal; text the pattern cannot read (invalid UTF-8) is guarded too. */
    public static function text(?string $value): string
    {
        $value ??= '';

        return $value !== '' && preg_match(self::FORMULA, $value) !== 0 ? "'".$value : $value;
    }

    /** A plain DECIMAL keeps its sign so it stays a number; anything else is treated as text. */
    public static function amount(?string $value): string
    {
        return $value !== null && preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $value) === 1 ? $value : self::text($value);
    }

    /** @param resource $stream */
    private function line($stream, array $cells): void
    {
        if (fputcsv($stream, $cells, ',', '"', '', "\r\n") === false) {
            throw new RuntimeException('The reservations report CSV could not be written.');
        }
    }
}
