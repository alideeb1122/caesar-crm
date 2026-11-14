<?php

namespace App\Visa;

use OpenSpout\Common\Entity\Cell;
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
 * VR2-B: the visa financial report as XLSX bytes for a private download. A summary sheet holds the facts and the totals by
 * currency; each currency then has its own sheet (named by its code) with the screen's columns and its own total last, so no
 * cell ever adds two currencies. Every text, name and identifier is an explicit string cell, so nothing a person typed
 * becomes a formula; an exact amount that a spreadsheet number can hold is a number, a longer one stays exact text, and an
 * unknown refund is the screen's text, never zero. No formula, hyperlink, image or external part is written. The file is
 * built in a private scratch directory outside every served disk and removed before returning.
 */
final class VisaFinanceReportXlsx
{
    private const FONT = 'IBM Plex Sans Arabic';

    private const NAVY = '0B2545';

    private const PEARL = 'F7F4EE';

    private const DIRECTORY = 'visa-finance-export-private';

    /** Digits a spreadsheet double keeps exactly. */
    private const EXACT_DIGITS = 15;

    /** The private scratch directory shared with the PDF renderer's mPDF temporary files. */
    public static function scratch(): string
    {
        $directory = storage_path('app/'.self::DIRECTORY);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The visa finance export scratch directory could not be created.');
        }

        return $directory;
    }

    /** @param array $export VisaFinanceReport::exportFor*() */
    public function render(array $export, array $filters, string $reader, string $locale): string
    {
        $table = new VisaFinanceReportTable($locale, $export['departments']->count() > 1);
        $base = new Style(fontSize: 10, fontName: self::FONT, cellVerticalAlignment: CellVerticalAlignment::TOP);
        $styles = [
            'text' => $base->withShouldWrapText(true), 'label' => $base->withFontColor('5B6475'),
            'title' => $base->withFontBold(true)->withFontSize(14)->withFontColor(self::NAVY),
            'header' => $base->withFontBold(true)->withFontColor(Color::WHITE)->withBackgroundColor(self::NAVY)->withShouldWrapText(true),
            'money' => $base->withFormat('#,##0.000'), 'count' => $base->withFormat('0'),
        ];
        $output = self::scratch().'/'.bin2hex(random_bytes(16)).'.xlsx';
        $writer = new Writer(new Options(
            FALLBACK_STYLE: $base, tempFolder: self::scratch(),
            pageSetup: new PageSetup(PageOrientation::LANDSCAPE, PaperSize::A4, fitToHeight: 0, fitToWidth: 1),
            properties: new Properties(title: $table->t('visa_finance_report.title'), application: $table->t('caesar_ui.brand'), creator: $table->t('caesar_ui.brand'),
                lastModifiedBy: $table->t('caesar_ui.brand'), language: $locale),
        ));
        $opened = false;
        try {
            $writer->openToFile($output);
            $opened = true;
            $rtl = $locale === 'ar';
            $money = fn (?string $value, Style $style): Cell => $this->money($table, $value, $style);

            $sheet = $writer->getCurrentSheet();
            $sheet->setName($table->t('visa_finance_report.sheet_summary'));
            $sheet->setSheetView(new SheetView(rightToLeft: $rtl, tabSelected: true));
            foreach ([24, 16, 16, 16, 16, 18, 18, 18, 40] as $index => $width) {
                $sheet->setColumnWidth($width, $index + 1);
            }
            $writer->addRow(new Row([new StringCell($table->t('caesar_ui.brand').' · '.$table->t('visa_finance_report.title'), $styles['title'])]));
            foreach ($table->facts($export, $filters, $reader) as [$label, $value]) {
                $writer->addRow(new Row([new StringCell($label, $styles['label']), new StringCell($value, $styles['text'])]));
            }
            $writer->addRow(new Row([new StringCell($table->notes(), $styles['label']->withShouldWrapText(true))]));
            $writer->addRow(new Row([new StringCell($table->t('visa_finance_report.totals_title'), $styles['title'])]));
            $columns = array_map(fn (string $field): string => $table->t('visa_finance_report.columns.'.$field), VisaFinanceReportTable::MONEY);
            $writer->addRow(new Row(array_map(fn (string $heading): Cell => new StringCell($heading, $styles['header']),
                [$table->t('visa_finance_report.currency'), $table->t('visa_finance_report.lines'), ...$columns, $table->t('visa_finance_report.unknown')])));
            foreach ($export['totals'] as $currency => $total) {
                $writer->addRow(new Row([new StringCell($currency, $styles['text']), new NumericCell($total['lines'], $styles['count']),
                    ...array_map(fn (string $field): Cell => $money($total[$field], $styles['money']), VisaFinanceReportTable::MONEY),
                    new StringCell($this->unknown($table, $total), $styles['text'])]));
            }
            if ($export['lines'] === []) {
                $writer->addRow(new Row([new StringCell($table->t('visa_finance_report.empty_filtered'), $styles['text'])]));
            }

            $headings = $table->headings();
            foreach (collect($export['lines'])->groupBy('currency') as $currency => $section) {
                $sheet = $writer->addNewSheetAndMakeItCurrent();
                // Sheet names are the validated three-letter codes of the frozen records.
                $sheet->setName((string) $currency);
                $sheet->setSheetView(new SheetView(rightToLeft: $rtl, freezeRow: 2));
                foreach ([17, 15, 44, ...(count($headings) > 8 + count(VisaFinanceReportTable::MONEY) ? [18] : []), 16, 18, 20, 16, 20, 14, 14, 14, 16, 16, 16] as $index => $width) {
                    $sheet->setColumnWidth($width, $index + 1);
                }
                $writer->addRow(new Row(array_map(fn (string $heading): Cell => new StringCell($heading, $styles['header']), $headings)));
                foreach ($section->values() as $row => $line) {
                    $cells = array_map(fn (array $cell): Cell => $cell[0] === 'money' ? $money($cell[1], $styles['money']) : new StringCell((string) $cell[1], $styles['text']), $table->cells($line));
                    if ($row % 2 === 1) {
                        $cells = array_map(fn (Cell $cell): Cell => $cell->withStyle(($cell->style ?? $base)->withBackgroundColor(self::PEARL)), $cells);
                    }
                    $writer->addRow(new Row($cells));
                }
                $total = $export['totals'][$currency];
                $label = array_fill(0, count($headings) - count(VisaFinanceReportTable::MONEY), new StringCell('', $styles['header']));
                $label[0] = new StringCell($table->t('visa_finance_report.section_total', ['currency' => $currency]), $styles['header']);
                $writer->addRow(new Row([...$label, ...array_map(fn (string $field): Cell => $money($total[$field], $styles['money']->withFontBold(true)), VisaFinanceReportTable::MONEY)]));
                if (($unknown = $this->unknown($table, $total)) !== '') {
                    $writer->addRow(new Row([new StringCell($unknown, $styles['label'])]));
                }
            }
            $writer->close();
            $opened = false;
            $bytes = file_get_contents($output);
            if (! is_string($bytes) || $bytes === '') {
                throw new RuntimeException('The visa finance report XLSX could not be read back.');
            }

            return $bytes;
        } catch (Throwable $error) {
            if ($opened) {
                try {
                    $writer->close();
                } catch (Throwable $closing) {
                    throw new RuntimeException('A visa finance report XLSX failed and could not be closed: '.$closing->getMessage(), 0, $error);
                }
            }
            throw $error;
        } finally {
            if (is_file($output)) {
                unlink($output);
            }
        }
    }

    /** An exact amount as a number when a double holds it exactly, otherwise as its exact text; unknown and none as text. */
    private function money(VisaFinanceReportTable $table, ?string $value, Style $style): Cell
    {
        if ($value === null || $value === VisaFinanceReportLedger::UNKNOWN || strlen(ltrim(str_replace(['-', '.'], '', $value), '0')) > self::EXACT_DIGITS) {
            return new StringCell($table->money($value), $style);
        }

        return new NumericCell((float) $value, $style);
    }

    /** The unknown refund counts of one currency's total, as one text, or '' when every refund is known. */
    private function unknown(VisaFinanceReportTable $table, array $total): string
    {
        $parts = [];
        foreach (['refund_to', 'refund_from', 'refund_result'] as $field) {
            if (($total['unknown'][$field] ?? 0) > 0) {
                $parts[] = $table->t('visa_finance_report.columns.'.$field).': '.$table->t('visa_finance_report.unknown_count', ['count' => $total['unknown'][$field]]);
            }
        }

        return implode(' · ', $parts);
    }
}
