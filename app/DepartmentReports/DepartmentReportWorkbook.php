<?php

namespace App\DepartmentReports;

use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;
use Throwable;

/**
 * The spreadsheet of one sent department report, written once from the frozen payload and only when the facts hold detail
 * rows (DepartmentReportFacts::hasRows); a report without rows has no spreadsheet at all. A summary sheet (title, writer,
 * date, sending time, the facts note and counts) is followed by one sheet per detail table with a navy header row, frozen
 * header, auto-filter and right-to-left view in Arabic. Every value is an explicit string cell except the counts, so no
 * typed text becomes a formula; no formula, link, image or macro is written.
 */
final class DepartmentReportWorkbook
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const FONT = 'Arial';

    private const NAVY = '10203F';

    /** Writes the workbook of $payload in $locale to $path (an existing empty private file). */
    public function render(array $payload, string $locale, string $path, string $scratch): void
    {
        $t = fn (string $key, array $replace = []): string => trans('department_reports.workbook.'.$key, $replace, $locale);
        $brand = trans('caesar_ui.brand', [], $locale);
        $base = new Style(fontSize: 10, fontName: self::FONT, cellVerticalAlignment: CellVerticalAlignment::TOP);
        $styles = ['text' => $base->withShouldWrapText(true), 'label' => $base->withFontBold(true)->withFontColor('596274'),
            'title' => $base->withFontBold(true)->withFontSize(14)->withFontColor(self::NAVY), 'count' => $base->withFormat('0'),
            'header' => $base->withFontBold(true)->withFontColor(Color::WHITE)->withBackgroundColor(self::NAVY)->withShouldWrapText(true)];
        $facts = DepartmentReportFacts::present($payload['facts'], $locale);
        $rtl = $locale === 'ar';
        $writer = new Writer(new Options(FALLBACK_STYLE: $base, tempFolder: $scratch, properties: new Properties(title: $payload['title'],
            application: $brand, creator: $brand, lastModifiedBy: $brand, language: $locale)));
        $opened = false;
        try {
            $writer->openToFile($path);
            $opened = true;
            $sheet = $writer->getCurrentSheet();
            $sheet->setName($t('summary_sheet'));
            $sheet->setSheetView(new SheetView(rightToLeft: $rtl, tabSelected: true));
            $sheet->setColumnWidth(34, 1);
            $sheet->setColumnWidth(60, 2);
            $writer->addRow(new Row([new StringCell($payload['title'], $styles['title'])]));
            foreach (DepartmentReportPayload::lines($payload, $locale) as [$label, $value]) {
                $writer->addRow(new Row([new StringCell($label, $styles['label']), new StringCell($value, $styles['text'])]));
            }
            $writer->addRow(new Row([new StringCell($facts['note'], $styles['text'])]));
            foreach ($facts['counts'] as [$label, $value]) {
                $writer->addRow(new Row([new StringCell($label, $styles['label']), new NumericCell($value, $styles['count'])]));
            }
            $writer->addRow(new Row([new StringCell($t('narrative_in_document'), $styles['text'])]));
            foreach ($facts['tables'] as $table) {
                if ($table['rows'] === []) {
                    continue;
                }
                $sheet = $writer->addNewSheetAndMakeItCurrent();
                // Excel sheet names: at most 31 characters, none of []:*?/\.
                $sheet->setName(mb_substr(str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $table['title']), 0, 31));
                $sheet->setSheetView(new SheetView(rightToLeft: $rtl, freezeRow: 2));
                foreach ($table['headings'] as $index => $heading) {
                    $sheet->setColumnWidth(in_array($index, [0, 4], true) ? 18 : 26, $index + 1);
                }
                $sheet->setAutoFilter(new AutoFilter(0, 1, count($table['headings']) - 1, count($table['rows']) + 1));
                $writer->addRow(new Row(array_map(fn (string $heading): StringCell => new StringCell($heading, $styles['header']), $table['headings'])));
                foreach ($table['rows'] as $cells) {
                    $writer->addRow(new Row(array_map(fn (string $cell): StringCell => new StringCell($cell, $styles['text']), $cells)));
                }
            }
            $writer->close();
            $opened = false;
        } catch (Throwable $error) {
            if ($opened) {
                try {
                    $writer->close();
                } catch (Throwable) {
                    // The original failure is the one reported; the caller removes the half-written file.
                }
            }
            throw $error;
        }
    }
}
