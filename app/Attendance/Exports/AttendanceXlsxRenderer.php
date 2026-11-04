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
 * never zero. No formula, hyperlink, image, macro or external relationship is written. Rows stream from the snapshot.
 */
final class AttendanceXlsxRenderer
{
    private const FONT = 'IBM Plex Sans Arabic';

    private const NAVY = '0B2545';

    private const PEARL = 'F7F4EE';

    /** Column widths of the details sheet, in heading order. */
    private const WIDTHS = ['daily' => [34, 24, 17, 17, 9, 12, 14, 14, 12, 30], 'monthly' => [13, 30, 12, 14, 12, 9]];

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

            $sheet = $writer->getCurrentSheet();
            $sheet->setName($table->t('attendance_exports.sheets.summary'));
            $sheet->setSheetView(new SheetView(rightToLeft: $rtl, tabSelected: true));
            $sheet->setColumnWidth(36, 1);
            $sheet->setColumnWidth(70, 2);
            $writer->addRow(new Row([new StringCell($table->t('caesar_ui.brand').' · '.$table->title($kind), $styles['title'])]));
            foreach ($table->facts($meta) as [$label, $value]) {
                $writer->addRow(new Row([new StringCell($label, $styles['label']), new StringCell($value, $styles['text'])]));
            }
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
