<?php

namespace App\Attendance;

use App\Attendance\Exports\AttendanceExportFiles;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;
use Throwable;

/**
 * HR-WORKSPACE: the XLSX of one frozen day summary (AttendanceDaySummaries), rendered again from the stored payload alone:
 * a summary sheet, the people on duty at the capture instant and today's sessions. An open session's end is the text
 * "the shift is open", never a time. Every name and code is an explicit string cell, so nothing typed becomes a formula;
 * no formula, link, image or macro is written. The file is transient in the private export directory and the caller
 * removes it once it has been downloaded or mailed.
 */
final class AttendanceDaySummaryRenderer
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const FONT = 'IBM Plex Sans Arabic';

    private const NAVY = '0B2545';

    public function __construct(private readonly AttendanceExportFiles $files) {}

    public static function filename(array $payload): string
    {
        return 'caesar-attendance-summary-'.$payload['work_date'].'-'.str_replace([' ', ':'], ['-', ''], AttendanceToday::local($payload['captured_at'])).'.xlsx';
    }

    /** A new private XLSX of $payload in $locale; a failure leaves no file behind. */
    public function render(array $payload, string $locale): string
    {
        $t = fn (string $key, array $replace = []): string => trans('hr_workspace.file.'.$key, $replace, $locale);
        $base = new Style(fontSize: 10, fontName: self::FONT, cellVerticalAlignment: CellVerticalAlignment::TOP);
        $styles = ['text' => $base->withShouldWrapText(true), 'label' => $base->withFontColor('5B6475'),
            'title' => $base->withFontBold(true)->withFontSize(14)->withFontColor(self::NAVY), 'count' => $base->withFormat('0'),
            'header' => $base->withFontBold(true)->withFontColor(Color::WHITE)->withBackgroundColor(self::NAVY)->withShouldWrapText(true),
            'open' => $base->withFontBold(true)->withFontColor('8A5300')];
        $output = $this->files->reserve('xlsx');
        $writer = new Writer(new Options(FALLBACK_STYLE: $base, tempFolder: $this->files->scratch(),
            properties: new Properties(title: $t('title', ['date' => $payload['work_date']]), application: trans('caesar_ui.brand', [], $locale),
                creator: trans('caesar_ui.brand', [], $locale), lastModifiedBy: trans('caesar_ui.brand', [], $locale), language: $locale)));
        $rtl = $locale === 'ar';
        $complete = false;
        $opened = false;
        try {
            $writer->openToFile($output);
            $opened = true;
            $sheet = $writer->getCurrentSheet();
            $sheet->setName($t('sheet_summary'));
            $sheet->setSheetView(new SheetView(rightToLeft: $rtl, tabSelected: true));
            $sheet->setColumnWidth(34, 1);
            $sheet->setColumnWidth(48, 2);
            $writer->addRow(new Row([new StringCell($t('title', ['date' => $payload['work_date']]), $styles['title'])]));
            $requester = is_array($payload['requested_by'] ?? null) ? AttendanceToday::name($payload['requested_by'], 'name', $locale) : '';
            foreach ([['work_date', $payload['work_date']], ['captured_at', AttendanceToday::local($payload['captured_at']).' '.$t('damascus')],
                ['requested_by', $requester]] as [$label, $value]) {
                $writer->addRow(new Row([new StringCell($t('facts.'.$label), $styles['label']), new StringCell($value, $styles['text'])]));
            }
            foreach (['on_duty', 'people_today', 'open_today', 'closed_today', 'review_today'] as $count) {
                $writer->addRow(new Row([new StringCell($t('counts.'.$count), $styles['label']), new NumericCell((int) $payload['counts'][$count], $styles['count'])]));
            }
            $writer->addRow(new Row([new StringCell($t('open_note'), $styles['text'])]));
            if ($payload['truncated']) {
                $writer->addRow(new Row([new StringCell($t('truncated', ['max' => AttendanceToday::MAX_SESSIONS]), $styles['open'])]));
            }

            $this->sheet($writer, $t('sheet_on_duty'), $rtl, ['code', 'name', 'department', 'type', 'started', 'work_date', 'note'], [12, 30, 24, 12, 18, 12, 30],
                $payload['on_duty'], $t('none_on_duty'), $styles, fn (array $row): array => [
                    new StringCell($row['account_code'], $styles['text']), new StringCell(AttendanceToday::name($row, 'name', $locale), $styles['text']),
                    new StringCell(AttendanceToday::name($row, 'department', $locale), $styles['text']), new StringCell($t('types.'.$row['type']), $styles['text']),
                    new StringCell(AttendanceToday::local($row['start_utc']), $styles['text']), new StringCell($row['work_date'], $styles['text']),
                    new StringCell(implode(' ', array_filter([$row['work_date'] !== $payload['work_date'] ? $t('earlier_day') : null, $row['overdue'] ? $t('overdue') : null])), $styles['text']),
                ]);
            $this->sheet($writer, $t('sheet_today'), $rtl, ['code', 'name', 'department', 'type', 'start', 'end', 'status'], [12, 30, 24, 12, 18, 18, 24],
                $payload['today'], $t('none_today'), $styles, fn (array $row): array => [
                    new StringCell($row['account_code'], $styles['text']), new StringCell(AttendanceToday::name($row, 'name', $locale), $styles['text']),
                    new StringCell(AttendanceToday::name($row, 'department', $locale), $styles['text']), new StringCell($t('types.'.$row['type']), $styles['text']),
                    new StringCell(AttendanceToday::local($row['start_utc']), $styles['text']),
                    $row['end_utc'] === null ? new StringCell($t('shift_open'), $styles['open']) : new StringCell(AttendanceToday::local($row['end_utc']), $styles['text']),
                    new StringCell($t('states.'.$row['state']).($row['auto_closed'] ? ' — '.$t('auto_closed') : ''), $row['state'] === 'open' ? $styles['open'] : $styles['text']),
                ]);
            $writer->close();
            $opened = false;
            $this->files->seal($output);
            $complete = true;

            return $output;
        } catch (Throwable $error) {
            if ($opened) {
                try {
                    $writer->close();
                } catch (Throwable) {
                    // The original failure is the one reported; the half-written file is removed below.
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
    private function sheet(Writer $writer, string $name, bool $rtl, array $headings, array $widths, array $rows, string $empty, array $styles, callable $cells): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName($name);
        $sheet->setSheetView(new SheetView(rightToLeft: $rtl, freezeRow: 2));
        foreach ($widths as $index => $width) {
            $sheet->setColumnWidth($width, $index + 1);
        }
        $locale = $rtl ? 'ar' : 'en';
        $writer->addRow(new Row(array_map(fn (string $heading): StringCell => new StringCell(trans('hr_workspace.file.columns.'.$heading, [], $locale), $styles['header']), $headings)));
        if ($rows === []) {
            $writer->addRow(new Row([new StringCell($empty, $styles['text'])]));
        }
        foreach ($rows as $row) {
            $writer->addRow(new Row($cells($row)));
        }
    }
}
