<?php

namespace App\Finance;

use DateTimeImmutable;
use DateTimeZone;
use DOMElement;
use RuntimeException;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * FIN-DAILY-REPORT metric-cell contract and its reader, pure and without a database. The approved workbook names its headline
 * outputs with workbook-level defined names (CRM_CASH_USD, CRM_BANK_LOCAL, ...); the reader resolves each name to one cell and
 * takes the value the spreadsheet application last calculated and stored there. It never evaluates a formula, never sums cells
 * on its own and never turns a missing, empty, text or error result into zero. Only the parts it needs are read, each under a
 * size bound, from a package the caller has already proven (D-210 intake, size and hash); a DTD, an entity declaration, an
 * external link or a connection makes the workbook unusable for figures. FIN-ANNUAL-WORKBOOK reads one day row of a yearly
 * workbook the same way (readDay), identified by the workbook's own date on that row.
 */
final class FinanceDailyReportWorkbook
{
    /**
     * Bumped whenever the reading rules change, so a figure frozen under older rules is read again rather than trusted.
     */
    public const CONTRACT_VERSION = 1;

    /** Metric => defined-name stem; each metric is named per currency, e.g. CRM_CASH_USD and CRM_CASH_LOCAL. */
    public const METRICS = ['cash' => 'CRM_CASH', 'bank' => 'CRM_BANK', 'profit' => 'CRM_PROFIT'];

    /**
     * FIN-ANNUAL-WORKBOOK: metrics a template may name but approval never requires. Revenue is its own dated input of the
     * workbook, shown with its source date (REVENUE_DATE_NAME, the day before the report day); it is not profit and not a
     * cash movement, and no difference is computed for it.
     */
    public const OPTIONAL_METRICS = ['revenue' => 'CRM_REVENUE'];

    /** LOCAL remains readable for earlier templates. Named currencies are kept separate from it and from one another. */
    public const CURRENCIES = ['USD', 'SYP', 'IQD', 'AED', 'LOCAL'];

    /** Optional: the workbook's own business date; when approved, a different date withholds every figure. */
    public const DATE_NAME = 'CRM_REPORT_DATE';

    /** Optional: the source date of the revenue figures; when approved it must be the day before the report day. */
    public const REVENUE_DATE_NAME = 'CRM_REVENUE_DATE';

    /** The last worksheet row; a day row beyond it cannot exist. */
    private const MAX_ROW = 1048576;

    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const SMALL_PART = 1048576;

    private const SHEET_PART = 16777216;

    /** Beyond any real balance; a larger cached number is treated as a broken result, never shown. */
    private const MAX_ABS = 1.0E13;

    private const REFERENCE = '/\A(?:\'((?:[^\']|\'\')+)\'|([^\'!:,\[\]()"\s][^\'!:,\[\]()"]*))!\$?([A-Z]{1,3})\$?([1-9][0-9]{0,6})\z/u';

    /** Every defined name of the contract, in display order. */
    public static function names(): array
    {
        $names = [];
        foreach (self::METRICS + self::OPTIONAL_METRICS as $stem) {
            foreach (self::CURRENCIES as $currency) {
                $names[] = $stem.'_'.$currency;
            }
        }

        return [...$names, self::DATE_NAME, self::REVENUE_DATE_NAME];
    }

    /**
     * The contract names a workbook defines and where each points, for provisioning. 'refusal' is set when the package cannot
     * be used for figures at all; 'cells' holds each name that resolves to one cell of an existing sheet, 'problems' each
     * contract name that is defined but unusable.
     *
     * @return array{refusal: ?string, cells: array<string, array{sheet: string, cell: string}>, problems: array<string, string>}
     */
    public function mapping(string $path): array
    {
        $book = $this->guarded(fn (): array|string => $this->open($path));
        if (is_string($book)) {
            return ['refusal' => $book, 'cells' => [], 'problems' => []];
        }
        try {
            $cells = [];
            $problems = [];
            foreach (self::names() as $name) {
                if (! isset($book['names'][$name])) {
                    continue;
                }
                $target = $this->target($book, $book['names'][$name]);
                is_string($target) ? $problems[$name] = $target : $cells[$name] = ['sheet' => $target['sheet'], 'cell' => $target['cell']];
            }

            return ['refusal' => null, 'cells' => $cells, 'problems' => $problems];
        } finally {
            $book['zip']->close();
        }
    }

    /**
     * The headline figures of one persisted workbook under the approved mapping. The outcome is 'values' with each approved
     * metric and currency as ['state' => 'ok', 'value' => '1234.50'] or ['state' => <reason>], or 'unavailable' with a
     * workbook-level reason when no figure of this workbook can be trusted.
     *
     * @param  array<string, array{sheet: string, cell: string}>  $approved
     * @return array{outcome: string, reason?: string, values?: array<string, array<string, array{state: string, value?: string}>>}
     */
    public function read(string $path, array $approved, string $businessDate): array
    {
        return $this->guardedFigures($path, $approved, $businessDate, null);
    }

    /**
     * FIN-ANNUAL-WORKBOOK: one business day of an annual workbook. The approved names mark the January 1 row of the day
     * sheet; the row of $businessDate is that row plus the day of the year, in the same columns. The day's identity is the
     * workbook's own date cell on that row, which must hold $businessDate, so a sorted, shifted or overwritten row is never
     * read as another day. Every approved name must still point at exactly its approved cell. Otherwise as read().
     */
    public function readDay(string $path, array $approved, string $businessDate): array
    {
        if (! isset($approved[self::DATE_NAME])) {
            return ['outcome' => 'unavailable', 'reason' => 'date_unreadable'];
        }

        return $this->guardedFigures($path, $approved, $businessDate, (int) (new DateTimeImmutable($businessDate, new DateTimeZone('UTC')))->format('z'));
    }

    /**
     * FIN-ANNUAL-WORKBOOK provisioning check of a template for $year. 'refusal' is set when the package cannot be used, when
     * the date name is missing, when a contract name is off the day row of the date name, or when any day row of the year
     * does not hold its own stored date (and, if named, the day before as the revenue date). 'sheet' and 'row' are the day
     * sheet and its January 1 row; 'cells' and 'problems' are as in mapping().
     *
     * @return array{refusal: ?string, sheet?: string, row?: int, cells: array<string, array{sheet: string, cell: string}>, problems: array<string, string>}
     */
    public function annual(string $path, int $year): array
    {
        $mapping = $this->mapping($path);
        $anchor = $mapping['cells'][self::DATE_NAME] ?? null;
        if ($mapping['refusal'] !== null || $anchor === null) {
            return ['refusal' => $mapping['refusal'] ?? 'date_name_missing'] + $mapping;
        }
        preg_match('/\A([A-Z]{1,3})([0-9]+)\z/', $anchor['cell'], $match);
        [$column, $row] = [$match[1], (int) $match[2]];
        $days = (int) (new DateTimeImmutable($year.'-12-31', new DateTimeZone('UTC')))->format('z') + 1;
        foreach ($mapping['cells'] as $name => $cell) {
            if ($cell['sheet'] !== $anchor['sheet'] || (int) preg_replace('/\A[A-Z]+/', '', $cell['cell']) !== $row) {
                return ['refusal' => 'off_day_row:'.$name] + $mapping;
            }
        }
        if ($row + $days - 1 > self::MAX_ROW) {
            return ['refusal' => 'off_day_row:'.self::DATE_NAME] + $mapping;
        }
        $revenue = isset($mapping['cells'][self::REVENUE_DATE_NAME]) ? preg_replace('/[0-9]+\z/', '', $mapping['cells'][self::REVENUE_DATE_NAME]['cell']) : null;
        $result = $this->guarded(function () use ($path, $anchor, $column, $revenue, $row, $days, $year): array|string {
            $book = $this->open($path);
            if (is_string($book)) {
                return $book;
            }
            try {
                if ($book['stale']) {
                    return 'stale_cache';
                }
                $target = $this->target($book, "'".str_replace("'", "''", $anchor['sheet'])."'!\$A\$1");
                $wanted = [];
                for ($day = 0; $day < $days; $day++) {
                    $wanted[] = $column.($row + $day);
                    $revenue !== null && $wanted[] = $revenue.($row + $day);
                }
                $cells = is_string($target) ? $target : $this->cells($book['zip'], $target['part'], $wanted);
                if (is_string($cells)) {
                    return $cells;
                }
                $first = new DateTimeImmutable($year.'-01-01', new DateTimeZone('UTC'));
                for ($day = 0; $day < $days; $day++) {
                    $date = $first->modify('+'.$day.' days');
                    if (! $this->holds($cells[$column.($row + $day)] ?? null, $date->format('Y-m-d'), $book['date1904'])) {
                        return 'day_date_mismatch:'.$date->format('Y-m-d');
                    }
                    if ($revenue !== null && ! $this->holds($cells[$revenue.($row + $day)] ?? null, $date->modify('-1 day')->format('Y-m-d'), $book['date1904'])) {
                        return 'revenue_date_mismatch:'.$date->format('Y-m-d');
                    }
                }

                return [];
            } finally {
                $book['zip']->close();
            }
        });

        return is_string($result) ? ['refusal' => $result] + $mapping : ['sheet' => $anchor['sheet'], 'row' => $row] + $mapping;
    }

    /** Whether one stored cell is the whole-day date $date. */
    private function holds(?array $cell, string $date, bool $date1904): bool
    {
        $value = $this->value($cell);

        return $value['state'] === 'ok' && $this->date((float) $value['value'], $date1904) === $date;
    }

    /** read() and readDay(); $dayOffset null reads the named cells themselves, an int reads that many rows below them. */
    private function guardedFigures(string $path, array $approved, string $businessDate, ?int $dayOffset): array
    {
        $result = $this->guarded(function () use ($path, $approved, $businessDate, $dayOffset): array|string {
            $book = $this->open($path);

            return is_string($book) ? $book : $this->figures($book, $approved, $businessDate, $dayOffset);
        });

        return is_string($result) ? ['outcome' => 'unavailable', 'reason' => $result] : $result;
    }

    private function figures(array $book, array $approved, string $businessDate, ?int $dayOffset): array|string
    {
        try {
            if ($book['stale']) {
                return 'stale_cache';
            }
            // Resolve every approved name first, so each sheet is read once for all of its cells. An annual day must find each
            // name exactly where it was approved: a moved column would otherwise read another currency on the right row.
            $targets = [];
            foreach ($approved as $name => $cell) {
                $target = isset($book['names'][$name]) ? $this->target($book, $book['names'][$name]) : 'name_missing';
                if (is_array($target) && ($target['sheet'] !== $cell['sheet'] || ($dayOffset !== null && $target['cell'] !== $cell['cell']))) {
                    $target = 'mapping_changed';
                }
                if (is_array($target) && $dayOffset !== null) {
                    preg_match('/\A([A-Z]+)([0-9]+)\z/', $target['cell'], $match);
                    $target['cell'] = $match[1].((int) $match[2] + $dayOffset);
                }
                $targets[$name] = $target;
            }
            if ($dayOffset !== null && ! is_array($targets[self::DATE_NAME])) {
                return 'date_unreadable';
            }
            $found = [];
            foreach (array_unique(array_column(array_filter($targets, 'is_array'), 'part')) as $part) {
                $wanted = array_column(array_filter($targets, fn ($target): bool => is_array($target) && $target['part'] === $part), 'cell');
                $cells = $this->cells($book['zip'], $part, $wanted);
                if (is_string($cells)) {
                    return $cells;
                }
                $found[$part] = $cells;
            }
            $results = [];
            foreach ($targets as $name => $target) {
                $results[$name] = is_string($target) ? ['state' => $target] : $this->value($found[$target['part']][$target['cell']] ?? null);
            }
            if (isset($results[self::DATE_NAME])) {
                $date = $results[self::DATE_NAME];
                if ($date['state'] !== 'ok') {
                    return 'date_unreadable';
                }
                if ($this->date((float) $date['value'], $book['date1904']) !== $businessDate) {
                    return 'date_mismatch';
                }
            }
            if (isset($results[self::REVENUE_DATE_NAME])) {
                $before = (new DateTimeImmutable($businessDate, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
                if ($results[self::REVENUE_DATE_NAME]['state'] !== 'ok' || $this->date((float) $results[self::REVENUE_DATE_NAME]['value'], $book['date1904']) !== $before) {
                    return 'revenue_date_mismatch';
                }
            }
            $values = [];
            foreach (self::METRICS + self::OPTIONAL_METRICS as $metric => $stem) {
                foreach (self::CURRENCIES as $currency) {
                    if (isset($results[$stem.'_'.$currency])) {
                        $values[$metric][$currency] = $results[$stem.'_'.$currency];
                    }
                }
            }

            return ['outcome' => 'values', 'values' => $values];
        } finally {
            $book['zip']->close();
        }
    }

    /**
     * The package's workbook facts, or a refusal reason. The defined names are workbook-level only; a name scoped to one sheet
     * never stands in for the contract name.
     */
    private function open(string $path): array|string
    {
        if (! class_exists(ZipArchive::class) || ! class_exists(XMLReader::class)) {
            return 'unreadable';
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return 'unreadable';
        }
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = strtolower((string) $zip->getNameIndex($index));
            if (str_starts_with($entry, 'xl/externallinks/') || $entry === 'xl/connections.xml') {
                $zip->close();

                return 'external_links';
            }
        }
        $workbook = $this->part($zip, 'xl/workbook.xml', self::SMALL_PART);
        $relations = $this->refused($workbook) ? $workbook : $this->part($zip, 'xl/_rels/workbook.xml.rels', self::SMALL_PART);
        if ($this->refused($relations)) {
            $zip->close();

            return $relations;
        }
        $book = ['zip' => $zip, 'sheets' => [], 'names' => [], 'parts' => [], 'stale' => false, 'date1904' => false];
        $reader = $this->reader($workbook);
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->namespaceURI !== self::MAIN) {
                continue;
            }
            if ($reader->localName === 'sheet') {
                $book['sheets'][(string) $reader->getAttribute('name')] = (string) $reader->getAttributeNs('id', self::RELATIONSHIPS);
            } elseif ($reader->localName === 'definedName' && $reader->getAttribute('localSheetId') === null) {
                $book['names'][(string) $reader->getAttribute('name')] = trim($reader->readString());
            } elseif ($reader->localName === 'calcPr') {
                // A producer that asks for a full recalculation on load says its stored results may be out of date.
                $book['stale'] = in_array($reader->getAttribute('fullCalcOnLoad'), ['1', 'true'], true);
            } elseif ($reader->localName === 'workbookPr') {
                $book['date1904'] = in_array($reader->getAttribute('date1904'), ['1', 'true'], true);
            }
        }
        $reader->close();
        $reader = $this->reader($relations);
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'Relationship' && $reader->getAttribute('TargetMode') !== 'External') {
                $target = (string) $reader->getAttribute('Target');
                $book['parts'][(string) $reader->getAttribute('Id')] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
            }
        }
        $reader->close();

        return $book;
    }

    /** One defined name as its sheet, worksheet part and single cell, or the reason it cannot be a contract output. */
    private function target(array $book, string $reference): array|string
    {
        if (preg_match(self::REFERENCE, $reference, $match) !== 1) {
            return 'name_invalid';
        }
        $sheet = $match[1] !== '' ? str_replace("''", "'", $match[1]) : $match[2];
        $part = $book['parts'][$book['sheets'][$sheet] ?? ''] ?? null;
        if (! isset($book['sheets'][$sheet]) || $part === null || ! str_starts_with($part, 'xl/worksheets/') || str_contains($part, '..')) {
            return 'sheet_missing';
        }

        return ['sheet' => $sheet, 'part' => $part, 'cell' => $match[3].$match[4]];
    }

    /**
     * The wanted cells of one worksheet, read in a single forward pass that stops once all are seen: each as its type, whether
     * it holds a formula and its stored value. A cell absent from the sheet is simply not returned.
     */
    private function cells(ZipArchive $zip, string $part, array $wanted): array|string
    {
        $xml = $this->part($zip, $part, self::SHEET_PART);
        if ($this->refused($xml)) {
            return $xml;
        }
        $wanted = array_fill_keys($wanted, true);
        $cells = [];
        $reader = $this->reader($xml);
        while (count($cells) < count($wanted) && $reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'c' || $reader->namespaceURI !== self::MAIN
                || ! isset($wanted[(string) $reader->getAttribute('r')])) {
                continue;
            }
            $node = $reader->expand();
            if (! $node instanceof DOMElement) {
                return 'unreadable';
            }
            $cell = ['type' => $node->getAttribute('t') ?: 'n', 'formula' => false, 'value' => null];
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->namespaceURI === self::MAIN) {
                    $child->localName === 'f' && $cell['formula'] = true;
                    $child->localName === 'v' && $cell['value'] = $child->textContent;
                }
            }
            $cells[(string) $reader->getAttribute('r')] = $cell;
        }
        $reader->close();

        return $cells;
    }

    /** One stored cell as a figure, or the reason it is not one; nothing missing ever becomes zero. */
    private function value(?array $cell): array
    {
        if ($cell === null || ($cell['value'] === null && ! $cell['formula'])) {
            return ['state' => 'empty'];
        }
        if ($cell['type'] === 'e') {
            return ['state' => 'formula_error'];
        }
        if ($cell['value'] === null) {
            return ['state' => 'missing_cache'];
        }
        if ($cell['type'] !== 'n') {
            return ['state' => 'not_numeric'];
        }
        $text = trim($cell['value']);
        if (preg_match('/\A-?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]{1,3})?\z/', $text) !== 1 || ! is_finite((float) $text) || abs((float) $text) > self::MAX_ABS) {
            return ['state' => 'not_numeric'];
        }
        $value = number_format(round((float) $text, 2), 2, '.', '');

        return ['state' => 'ok', 'value' => $value === '-0.00' ? '0.00' : $value];
    }

    /** The Y-m-d date of an Excel serial in the workbook's date system (whole days only). */
    private function date(float $serial, bool $date1904): ?string
    {
        if ($serial < 1 || $serial > 2958465) {
            return null;
        }
        // 1900 system: serial 61 is 1900-03-01; day 0 is 1899-12-30 for every serial after the fictitious 1900-02-29.
        $base = new DateTimeImmutable($date1904 ? '1904-01-01' : '1899-12-30', new DateTimeZone('UTC'));

        return $base->modify('+'.(int) floor($serial).' days')->format('Y-m-d');
    }

    /** One package part as text under its size bound, refusing a DTD or entity declaration before any parser sees it. */
    private function part(ZipArchive $zip, string $name, int $limit): string
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            return 'unreadable';
        }
        if ((int) $stat['size'] > $limit) {
            return 'too_large';
        }
        $xml = $zip->getFromName($name);
        if (! is_string($xml) || strlen($xml) > $limit) {
            return 'unreadable';
        }
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return 'unsafe_xml';
        }

        return $xml;
    }

    /** Whether part() answered with a refusal reason instead of the part's text. */
    private function refused(string $part): bool
    {
        return in_array($part, ['too_large', 'unsafe_xml', 'unreadable'], true);
    }

    private function reader(string $xml): XMLReader
    {
        $reader = new XMLReader;
        if (! $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('The workbook part could not be parsed.');
        }

        return $reader;
    }

    /**
     * Runs one read with libxml errors collected instead of raised: any parser error, or any failure at all, makes the workbook
     * 'unreadable', so a half-parsed part can never pass for a part without the wanted name or cell.
     */
    private function guarded(callable $read): array|string
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $result = $read();
            if (libxml_get_errors() !== []) {
                if (is_array($result) && isset($result['zip']) && $result['zip'] instanceof ZipArchive) {
                    $result['zip']->close();
                }

                return 'unreadable';
            }

            return $result;
        } catch (Throwable) {
            return 'unreadable';
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
