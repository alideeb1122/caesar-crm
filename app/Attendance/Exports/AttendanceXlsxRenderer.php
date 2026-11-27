<?php

namespace App\Attendance\Exports;

use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Options\PageOrientation;
use OpenSpout\Writer\XLSX\Options\PageSetup;
use OpenSpout\Writer\XLSX\Options\PaperSize;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Throwable;

/**
 * The XLSX of one verified snapshot: a summary sheet (the report facts, and the month screen's summary for a month) and a
 * details sheet with the screen's columns, a frozen header row and right-to-left sheets in Arabic. Every text, name and
 * identifier is an explicit string cell, so nothing a person typed becomes a formula; counts are numbers, durations are
 * day fractions shown as [h]:mm, dates and Damascus times are real dates, and an undetermined figure is the screen's text,
 * never zero. No formula, hyperlink, image, macro or external relationship is written. Rows stream from the snapshot. The
 * HR-ATT-WORKBOOK company workbook is a summary sheet then one sheet per department, with the same cells (workbook()).
 */
final class AttendanceXlsxRenderer
{
    private const FONT = 'IBM Plex Sans Arabic';

    private const NAVY = '0B2545';

    private const PEARL = 'F7F4EE';

    /** Column widths of the details sheet, in heading order; a workbook's summary sheet and its department tabs. */
    private const WIDTHS = ['daily' => [34, 24, 17, 17, 9, 12, 14, 14, 12, 30], 'monthly' => [13, 30, 12, 14, 12, 9],
        'workbook_summary' => [36, 40, 10, 10, 12, 12, 14, 14, 11, 11, 11, 11, 11, 11, 13, 13, 11, 11], 'workbook' => [16, 34, 24, 17, 17, 9, 12, 14, 14, 12, 30]];

    public function __construct(private readonly AttendanceExportSnapshot $snapshots, private readonly AttendanceExportFiles $files) {}

    /**
     * Renders $snapshot in $locale into a new private XLSX file and returns its path; a failure leaves no XLSX behind. $key is
     * an export attempt's file key (AttendanceExportFiles::reserve).
     */
    public function render(string $snapshot, string $locale, ?string $key = null): string
    {
        $table = new AttendanceExportTable($locale);
        $meta = $this->snapshots->meta($snapshot);
        $kind = $meta['kind'];
        $base = new Style(fontSize: 10, fontName: self::FONT, cellVerticalAlignment: CellVerticalAlignment::TOP);
        $styles = [
            'text' => $base->withShouldWrapText(true), 'label' => $base->withFontColor('5B6475'),
            'title' => $base->withFontBold(true)->withFontSize(14)->withFontColor(self::NAVY),
            'header' => $base->withFontBold(true)->withFontColor(Color::WHITE)->withBackgroundColor(self::NAVY)->withShouldWrapText(true),
            'count' => $base->withFormat('0'), 'duration' => $base->withFormat('[h]:mm'),
            'date' => $base->withFormat('yyyy-mm-dd'), 'time' => $base->withFormat('yyyy-mm-dd hh:mm'),
        ];
        $output = $this->files->reserve('xlsx', $key);
        $writer = new Writer(new Options(
            FALLBACK_STYLE: $base, tempFolder: $this->files->scratch(),
            pageSetup: new PageSetup(PageOrientation::LANDSCAPE, PaperSize::A4, fitToHeight: 0, fitToWidth: 1),
            properties: new Properties(title: $table->title($kind), application: $table->t('caesar_ui.brand'), creator: $table->t('caesar_ui.brand'),
                lastModifiedBy: $table->t('caesar_ui.brand'), language: $locale),
        ));
        $opened = false;
        $complete = false;
        try {
            $writer->openToFile($output);
            $opened = true;
            $rtl = $locale === 'ar';
            if ($kind === 'workbook') {
                $this->workbook($writer, $table, $meta, $this->snapshots->rows($snapshot, $meta['sha256']), $styles, $rtl);
            } else {
                $this->report($writer, $table, $meta, $snapshot, $styles, $base, $rtl);
            }
            $writer->close();
            $opened = false;
            $this->files->seal($output);
            $complete = true;

            return $output;
        } catch (Throwable $error) {
            // Closing removes OpenSpout's own temporary parts; the half-written file is discarded below either way.
            if ($opened) {
                try {
                    $writer->close();
                } catch (Throwable $closing) {
                    throw new RuntimeException('An attendance export XLSX failed and could not be closed: '.$closing->getMessage(), 0, $error);
                }
            }
            throw $error;
        } finally {
            if (! $complete) {
                $this->files->discard($output);
            }
        }
    }

    /**
     * The daily or month file: the summary sheet and the details sheet.
     *
     * @param  array<string, Style>  $styles
     */
    private function report(Writer $writer, AttendanceExportTable $table, array $meta, string $snapshot, array $styles, Style $base, bool $rtl): void
    {
        $kind = $meta['kind'];
        $sheet = $writer->getCurrentSheet();
        $sheet->setName($table->t('attendance_exports.sheets.summary'));
        $sheet->setSheetView(new SheetView(rightToLeft: $rtl, tabSelected: true));
        $sheet->setColumnWidth(36, 1);
        $sheet->setColumnWidth(70, 2);
        $this->facts($writer, $table, $meta, $styles);
        if ($kind === 'monthly' && $meta['rows'] > 0) {
            $writer->addRow(new Row([new StringCell($table->t('attendance_exports.summary'), $styles['title'])]));
            foreach ($table->summary($meta) as [$label, $cell]) {
                $writer->addRow(new Row([new StringCell($label, $styles['label']), $this->cell($table, $cell, $styles)]));
            }
        }
        $writer->addRow(new Row([new StringCell($table->note($kind), $styles['label']->withShouldWrapText(true))]));

        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName($table->t('attendance_exports.sheets.details'));
        $sheet->setSheetView(new SheetView(rightToLeft: $rtl, freezeRow: 2));
        foreach (self::WIDTHS[$kind] as $index => $width) {
            $sheet->setColumnWidth($width, $index + 1);
        }
        $writer->addRow(new Row(array_map(fn (string $heading): Cell => new StringCell($heading, $styles['header']), $table->headings($kind))));
        $count = 0;
        foreach ($this->snapshots->rows($snapshot, $meta['sha256']) as $row) {
            $cells = array_map(fn (array $cell): Cell => $this->cell($table, $cell, $styles), $table->cells($kind, $row));
            if ($count++ % 2 === 1) {
                $cells = array_map(fn (Cell $cell): Cell => $cell->withStyle(($cell->style ?? $base)->withBackgroundColor(self::PEARL)), $cells);
            }
            $writer->addRow(new Row($cells));
        }
        if ($count === 0) {
            $writer->addRow(new Row([new StringCell($table->empty($kind), $styles['text'])]));
        }
    }

    /**
     * HR-ATT-WORKBOOK: the company workbook. Its employee-days are grouped by department tab (AttendanceExportTable::
     * workbookDepartment) and by person within it, in the report's person order and date order; the first sheet summarizes
     * every tab and the whole period, each tab lists every person's days followed by that person's totals. Grouping needs the
     * whole period, so the rows are held once in memory; the capture bounds them (AttendanceWorkbookExport::MAX_ROWS).
     *
     * @param  iterable<array>  $rows
     * @param  array<string, Style>  $styles
     */
    private function workbook(Writer $writer, AttendanceExportTable $table, array $meta, iterable $rows, array $styles, bool $rtl): void
    {
        $groups = [];
        foreach ($rows as $row) {
            $id = $table->workbookDepartment($row['day']);
            $groups[$id] ??= ['department' => null, 'people' => []];
            $groups[$id]['department'] ??= $id === 0 ? null : ($row['names']['departments'][$id] ?? null);
            $person = &$groups[$id]['people'][$row['day']['user_id']];
            $person ??= ['user' => $row['names']['user'], 'rows' => []];
            $person['user'] ??= $row['names']['user'];
            $person['rows'][] = $row;
            unset($person);
        }
        $tabs = [];
        foreach ($groups as $id => $group) {
            $people = $group['people'];
            uksort($people, fn (int $a, int $b): int => [$people[$a]['user']['account_code'] ?? '', $a] <=> [$people[$b]['user']['account_code'] ?? '', $b]);
            $days = array_merge(...array_map(fn (array $person): array => array_column($person['rows'], 'day'), array_values($people)));
            $tabs[] = ['id' => $id, 'label' => $table->workbookDepartmentLabel($id, $group['department']), 'people' => $people, 'days' => $days,
                'totals' => $table->tally($days)];
        }
        usort($tabs, fn (array $a, array $b): int => [$a['id'] === 0, $a['label'], $a['id']] <=> [$b['id'] === 0, $b['label'], $b['id']]);
        $summaryName = $table->t('attendance_exports.sheets.summary');
        $names = self::sheetNames($summaryName, array_map(fn (array $tab): array => [$tab['id'], $tab['label']], $tabs));
        $bold = array_map(fn (Style $style): Style => $style->withFontBold(true)->withBackgroundColor(self::PEARL), $styles);

        $sheet = $writer->getCurrentSheet();
        $sheet->setName($summaryName);
        $sheet->setSheetView(new SheetView(rightToLeft: $rtl, tabSelected: true));
        foreach (self::WIDTHS['workbook_summary'] as $index => $width) {
            $sheet->setColumnWidth($width, $index + 1);
        }
        $this->facts($writer, $table, $meta, $styles);
        if ($tabs === []) {
            $writer->addRow(new Row([new StringCell($table->empty('workbook'), $styles['text'])]));
        } else {
            $writer->addRow(new Row([new StringCell($table->t('attendance_exports.summary'), $styles['title'])]));
            $writer->addRow(new Row(array_map(fn (string $heading): Cell => new StringCell($heading, $styles['header']), $table->workbookSummaryHeadings())));
            $everyone = [];
            foreach ($tabs as $index => $tab) {
                $everyone += $tab['people'];
                $writer->addRow(new Row(array_map(fn (array $cell): Cell => $this->cell($table, $cell, $styles),
                    $table->workbookSummaryCells($tab['label'], $names[$index], count($tab['people']), $tab['totals']))));
            }
            $all = $table->tally(array_merge(...array_column($tabs, 'days')));
            $writer->addRow(new Row(array_map(fn (array $cell): Cell => $this->cell($table, $cell, $bold),
                $table->workbookSummaryCells($table->t('attendance_exports.workbook.all_departments'), '', count($everyone), $all))));
        }
        $writer->addRow(new Row([new StringCell($table->note('workbook'), $styles['label']->withShouldWrapText(true))]));

        foreach ($tabs as $index => $tab) {
            $sheet = $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($names[$index]);
            $sheet->setSheetView(new SheetView(rightToLeft: $rtl, freezeRow: 2));
            foreach (self::WIDTHS['workbook'] as $column => $width) {
                $sheet->setColumnWidth($width, $column + 1);
            }
            $writer->addRow(new Row(array_map(fn (string $heading): Cell => new StringCell($heading, $styles['header']), $table->workbookHeadings())));
            foreach ($tab['people'] as $person) {
                foreach ($person['rows'] as $row) {
                    $writer->addRow(new Row(array_map(fn (array $cell): Cell => $this->cell($table, $cell, $styles), $table->workbookCells($row))));
                }
                $writer->addRow(new Row(array_map(fn (array $cell): Cell => $this->cell($table, $cell, $bold),
                    $table->workbookTotalCells($person['user'], $table->tally(array_column($person['rows'], 'day'))))));
            }
        }
    }

    /**
     * Deterministic, valid and unique sheet names for the tabs [id, label], in order, after the summary's: spaces collapse,
     * Excel's forbidden characters become "-", control and direction characters are removed, no leading or trailing
     * apostrophe, at most 31 characters, never blank or "History". A name already taken (case-insensitively, as Excel
     * compares) gets its department identifier appended, then a counter.
     *
     * @param  list<array{int, string}>  $tabs
     * @return list<string>
     */
    public static function sheetNames(string $summary, array $tabs): array
    {
        $used = [mb_strtolower($summary) => true, 'history' => true];
        $names = [];
        foreach ($tabs as [$id, $label]) {
            $base = preg_replace(['/\s+/u', '/[\\\\\/?*:\[\]]/u', '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u'], [' ', '-', ''], $label) ?? '';
            $base = self::fit($base, 31);
            if ($base === '') {
                $base = '#'.$id;
            }
            $name = $base;
            for ($attempt = 0; isset($used[mb_strtolower($name)]); $attempt++) {
                $suffix = ' ('.$id.($attempt === 0 ? '' : '-'.$attempt).')';
                $name = self::fit($base, 31 - mb_strlen($suffix)).$suffix;
            }
            $used[mb_strtolower($name)] = true;
            $names[] = $name;
        }

        return $names;
    }

    /** At most $length characters, without surrounding spaces or apostrophes. */
    private static function fit(string $name, int $length): string
    {
        return trim(mb_substr(trim($name, " '"), 0, $length), " '");
    }

    /** @param array<string, Style> $styles */
    private function facts(Writer $writer, AttendanceExportTable $table, array $meta, array $styles): void
    {
        $writer->addRow(new Row([new StringCell($table->t('caesar_ui.brand').' · '.$table->title($meta['kind']), $styles['title'])]));
        foreach ($table->facts($meta) as [$label, $value]) {
            $writer->addRow(new Row([new StringCell($label, $styles['label']), new StringCell($value, $styles['text'])]));
        }
    }

    /** @param array<string, Style> $styles */
    private function cell(AttendanceExportTable $table, array $cell, array $styles): Cell
    {
        return match ($cell[0]) {
            'text' => new StringCell($cell[1], $styles['text']),
            'count' => new NumericCell($cell[1], $styles['count']),
            'duration' => $cell[1] === null ? new StringCell($table->undetermined(), $styles['text']) : new NumericCell($cell[1] / 86400, $styles['duration']),
            'date' => new DateTimeCell(new DateTimeImmutable($cell[1]), $styles['date']),
            'time' => $cell[1] === null ? new StringCell($cell[2], $styles['text']) : new DateTimeCell($table->instant($cell[1]), $styles['time']),
        };
    }
}
