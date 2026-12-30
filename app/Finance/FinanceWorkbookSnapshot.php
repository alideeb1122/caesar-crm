<?php

namespace App\Finance;

use Illuminate\Validation\ValidationException;
use JsonException;

/**
 * FIN-V5-29: the server's check of a workbook the browser sends (the spreadsheet editor's JSON snapshot). The browser
 * already refuses unsafe imports (tools/finance-lab/app/load.js); this check never trusts that and repeats the parts that
 * matter for storage: a size limit, the workbook shape, the sheet and cell limits of the importer, and the same formula
 * rules, so no stored workbook can reach another workbook, a URL, a file, DDE or a macro-like function. The accepted text is
 * stored byte for byte; nothing is rewritten.
 */
final class FinanceWorkbookSnapshot
{
    public const SHEETS = 64;

    public const CELLS = 500000;

    public const SOURCES = ['blank', 'xlsx', 'xlsm', 'xls', 'xlsb', 'ods', 'csv', 'tsv'];

    public const TITLE_MAX = 120;

    private const NOTES = 60;

    private const NOTE_MAX = 400;

    // The same rules as load.js EXT_REF and UNSAFE_FN, applied with string literals removed.
    private const EXTERNAL = '/\[[^\[\]]+\][^\[\]!(),]*!|(?:file|https?|ftp):/i';

    private const UNSAFE = '/(?:^|[^\w.])(?:RTD|WEBSERVICE|CALL|REGISTER(?:\.ID)?|EXEC|IMAGE|STOCKHISTORY)\s*\(/i';

    /** @return array{json: string, sheets: int, ids: list<string>} the accepted snapshot text and its sheet IDs */
    public static function check(mixed $json): array
    {
        $max = (int) config('finance_workspace.max_snapshot_bytes');
        if (! is_string($json) || $json === '') {
            throw self::refuse('snapshot', 'snapshot_invalid');
        }
        if (strlen($json) > $max) {
            throw self::refuse('snapshot', 'snapshot_too_large', ['size' => (int) ceil($max / 1048576)]);
        }
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::refuse('snapshot', 'snapshot_invalid');
        }
        $order = $data['sheetOrder'] ?? null;
        $sheets = $data['sheets'] ?? null;
        if (! is_array($data) || ! is_array($order) || ! array_is_list($order) || ! is_array($sheets)
            || $order === [] || count($order) > self::SHEETS || count($order) !== count($sheets)) {
            throw self::refuse('snapshot', 'snapshot_invalid');
        }
        $names = [];
        $cells = 0;
        foreach ($order as $id) {
            $sheet = is_string($id) ? ($sheets[$id] ?? null) : null;
            $name = is_array($sheet) ? ($sheet['name'] ?? null) : null;
            if (! is_array($sheet) || ! is_string($name) || trim($name) === '' || mb_strlen($name) > 100 || isset($names[mb_strtolower($name)])) {
                throw self::refuse('snapshot', 'snapshot_invalid');
            }
            $names[mb_strtolower($name)] = true;
            foreach (is_array($sheet['cellData'] ?? null) ? $sheet['cellData'] : [] as $row) {
                foreach (is_array($row) ? $row : [] as $cell) {
                    if (++$cells > self::CELLS) {
                        throw self::refuse('snapshot', 'snapshot_too_many_cells');
                    }
                    if (is_array($cell) && isset($cell['f']) && ! self::safe($cell['f'])) {
                        throw self::refuse('snapshot', 'snapshot_unsafe');
                    }
                }
            }
        }

        return ['json' => $json, 'sheets' => count($order), 'ids' => array_values($order)];
    }

    /** Whether one formula stays inside its own workbook, as load.js decides when a file is imported. */
    public static function safe(mixed $formula): bool
    {
        if (! is_string($formula)) {
            return false;
        }
        $text = preg_replace('/"(?:[^"]|"")*"/', '""', $formula) ?? '';

        return preg_match(self::EXTERNAL, $text) !== 1 && preg_match(self::UNSAFE, $text) !== 1
            && ! str_contains(preg_replace("/'(?:[^']|'')*'/", "''", $text) ?? '|', '|');
    }

    /** A trimmed single-line title of 1 to TITLE_MAX characters. */
    public static function title(mixed $title): string
    {
        $title = is_string($title) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $title)) : '';
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX || ! mb_check_encoding($title, 'UTF-8')) {
            throw self::refuse('title', 'title_invalid', ['max' => self::TITLE_MAX]);
        }

        return $title;
    }

    public static function source(mixed $source): string
    {
        if (! is_string($source) || ! in_array($source, self::SOURCES, true)) {
            throw self::refuse('source', 'source_invalid');
        }

        return $source;
    }

    /** The importer's notes shown again when the workbook is reopened: a short list of short texts, or null. */
    public static function notes(mixed $notes): ?string
    {
        if ($notes === null || $notes === '' || $notes === []) {
            return null;
        }
        if (! is_array($notes) || ! array_is_list($notes) || count($notes) > self::NOTES) {
            throw self::refuse('notes', 'notes_invalid');
        }
        $clean = [];
        foreach ($notes as $note) {
            if (! is_string($note) || mb_strlen($note) > self::NOTE_MAX || ! mb_check_encoding($note, 'UTF-8')) {
                throw self::refuse('notes', 'notes_invalid');
            }
            $clean[] = trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $note));
        }

        return json_encode(array_values(array_filter($clean, fn (string $note): bool => $note !== '')), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** A sheet ID of the accepted snapshot to reopen on, or null when none is given or it is not one of its sheets. */
    public static function sheet(mixed $sheet, array $ids): ?string
    {
        return is_string($sheet) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $sheet) === 1 && in_array($sheet, $ids, true) ? $sheet : null;
    }

    private static function refuse(string $field, string $reason, array $replace = []): ValidationException
    {
        return ValidationException::withMessages([$field => __('finance_workspace.errors.'.$reason, $replace)]);
    }
}
