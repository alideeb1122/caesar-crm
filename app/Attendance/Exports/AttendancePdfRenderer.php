<?php

namespace App\Attendance\Exports;

use Mpdf\Container\SimpleContainer;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use RuntimeException;

/**
 * The PDF of one verified snapshot: A4 (landscape for the wide daily table), the company logo and name, the report facts,
 * the screen's columns with a repeated header row, and page numbers. All text is escaped; the only markup is this class's
 * own. Rows are written in bounded tables so no single giant table is laid out, though mPDF keeps the whole document in
 * memory until it is written: how many rows one direct export may hold is a later budget decision, not assumed here.
 * Nothing is fetched (DeniedPdfAssets); the logo bytes and the font paths are constant trusted assets.
 */
final class AttendancePdfRenderer
{
    private const FONT = 'ibmplexarabic';

    private const ROWS_PER_TABLE = 100;

    private const LOGO_PIXELS = 240;

    private const NAVY = '#0b2545';

    private const GOLD = '#c8a24a';

    private const PEARL = '#f7f4ee';

    public function __construct(private readonly AttendanceExportSnapshot $snapshots, private readonly AttendanceExportFiles $files) {}

    /**
     * Renders $snapshot in $locale into a new private PDF file and returns its path; a failure leaves no PDF behind. $key is an
     * export attempt's file key (AttendanceExportFiles::reserve).
     */
    public function render(string $snapshot, string $locale, ?string $key = null): string
    {
        $table = new AttendanceExportTable($locale);
        $meta = $this->snapshots->meta($snapshot);
        $kind = $meta['kind'];
        $output = $this->files->reserve('pdf', $key);
        $complete = false;
        try {
            $assets = new DeniedPdfAssets;
            $pdf = new Mpdf([
                'mode' => 'utf-8', 'format' => $kind === 'daily' ? 'A4-L' : 'A4', 'default_font' => self::FONT, 'default_font_size' => 9,
                'fontDir' => [public_path('ui/vuexy/brand')],
                'fontdata' => [self::FONT => ['R' => 'IBMPlexSansArabic-Regular.ttf', 'B' => 'IBMPlexSansArabic-Bold.ttf', 'useOTL' => 0xFF]],
                'tempDir' => $this->files->scratch(), 'whitelistStreamWrappers' => [], 'showImageErrors' => true,
                'shrink_tables_to_fit' => 1, 'packTableData' => true, 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 12, 'margin_bottom' => 16, 'margin_footer' => 7,
            ], new SimpleContainer(['assetFetcher' => $assets, 'httpClient' => $assets, 'localContentLoader' => $assets]));
            $direction = $locale === 'ar' ? 'rtl' : 'ltr';
            $pdf->SetDirectionality($direction);
            // Unguessable page-count aliases, so no name in the report can turn into a page figure.
            $total = '{n'.bin2hex(random_bytes(8)).'}';
            $pdf->AliasNbPages($total);
            $pdf->AliasNbPageGroups('{g'.bin2hex(random_bytes(8)).'}');
            $pdf->SetTitle($table->title($kind));
            $pdf->SetAuthor($table->t('caesar_ui.brand'));
            $pdf->SetCreator($table->t('caesar_ui.brand'));
            $pdf->imageVars['logo'] = $this->logo();
            $pdf->WriteHTML($this->css($direction), HTMLParserMode::HEADER_CSS);
            $pdf->SetHTMLFooter('<table class="footer"><tr><td>'.$this->e($table->t('caesar_ui.brand').' · '.$table->title($kind)).'</td><td class="end">'
                .$this->escape($table->t('attendance_exports.page', ['page' => '{PAGENO}', 'pages' => $total])).'</td></tr></table>');
            $pdf->WriteHTML($this->heading($table, $meta), HTMLParserMode::HTML_BODY);

            $rows = [];
            $written = 0;
            foreach ($this->snapshots->rows($snapshot, $meta['sha256']) as $row) {
                $rows[] = $table->cells($kind, $row);
                if (count($rows) === self::ROWS_PER_TABLE) {
                    $pdf->WriteHTML($this->rows($table, $kind, $rows, $written), HTMLParserMode::HTML_BODY);
                    $written += count($rows);
                    $rows = [];
                }
            }
            if ($rows !== [] || $written === 0) {
                $pdf->WriteHTML($rows === [] ? '<p>'.$this->e($table->empty($kind)).'</p>' : $this->rows($table, $kind, $rows, $written), HTMLParserMode::HTML_BODY);
            }
            $pdf->WriteHTML('<p class="note">'.$this->e($table->note($kind)).'</p>', HTMLParserMode::HTML_BODY);
            $pdf->Output($output, Destination::FILE);
            if ($assets->refused !== []) {
                throw new RuntimeException('An attendance export PDF tried to fetch an asset.');
            }
            $this->files->seal($output);
            $complete = true;

            return $output;
        } finally {
            // mPDF and its services reference each other; release the document now rather than at the next GC run, so
            // consecutive exports in one process do not pile up whole documents.
            $pdf = null;
            gc_collect_cycles();
            if (! $complete) {
                $this->files->discard($output);
            }
        }
    }

    private function heading(AttendanceExportTable $table, array $meta): string
    {
        $facts = '';
        foreach ($table->facts($meta) as [$label, $value]) {
            $facts .= '<tr><td class="label">'.$this->e($label).'</td><td>'.$this->e($value).'</td></tr>';
        }
        $html = '<table class="brand"><tr><td class="logo"><img src="var:logo" height="14mm"></td><td><div class="company">'.$this->e($table->t('caesar_ui.brand'))
            .'</div><h1>'.$this->e($table->title($meta['kind'])).'</h1></td></tr></table><table class="facts">'.$facts.'</table>';
        if ($meta['kind'] === 'monthly' && $meta['rows'] > 0) {
            $summary = '';
            foreach ($table->summary($meta) as [$label, $cell]) {
                $summary .= '<tr><td class="label">'.$this->e($label).'</td><td>'.$this->e($table->text($cell)).'</td></tr>';
            }
            $html .= '<h2>'.$this->e($table->t('attendance_exports.summary')).'</h2><table class="facts summary">'.$summary.'</table>';
        }

        return $html;
    }

    /** One bounded table of rows, with the header row mPDF repeats on every page the table spans. */
    private function rows(AttendanceExportTable $table, string $kind, array $rows, int $offset): string
    {
        $html = '<table class="data" repeat_header="1"><thead><tr>';
        foreach ($table->headings($kind) as $heading) {
            $html .= '<th>'.$this->e($heading).'</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $index => $cells) {
            $html .= '<tr'.(($offset + $index) % 2 === 1 ? ' class="alt"' : '').'>';
            foreach ($cells as $cell) {
                $html .= '<td'.(in_array($cell[0], ['date', 'time', 'count', 'duration'], true) ? ' class="figure"' : '').'>'.$this->e($table->text($cell)).'</td>';
            }
            $html .= '</tr>';
        }

        return $html.'</tbody></table>';
    }

    private function css(string $direction): string
    {
        $end = $direction === 'rtl' ? 'left' : 'right';

        return 'body { font-family: '.self::FONT.'; font-size: 9pt; color: #1d2433; }
            table.brand { width: 100%; border-bottom: 1.2pt solid '.self::GOLD.'; margin-bottom: 3mm; }
            td.logo { width: 18mm; }
            .company { color: '.self::GOLD.'; font-weight: bold; font-size: 10pt; }
            h1 { color: '.self::NAVY.'; font-size: 15pt; margin: 0; }
            h2 { color: '.self::NAVY.'; font-size: 11pt; margin: 4mm 0 1mm 0; }
            table.facts { margin-bottom: 3mm; }
            table.facts td { padding: 0.6mm 2mm 0.6mm 0; }
            td.label { color: #5b6475; }
            table.data { width: 100%; border-collapse: collapse; margin: 0; }
            table.data th { background-color: '.self::NAVY.'; color: #ffffff; font-weight: bold; padding: 1.4mm 1.2mm; border-bottom: 1pt solid '.self::GOLD.'; }
            table.data td { padding: 1.1mm 1.2mm; border-bottom: 0.3pt solid #ddd6c6; }
            tr.alt td { background-color: '.self::PEARL.'; }
            td.figure { direction: ltr; white-space: nowrap; }
            p.note { font-size: 7.5pt; color: #5b6475; margin-top: 3mm; }
            table.footer { width: 100%; font-size: 7.5pt; color: #5b6475; border-top: 0.5pt solid '.self::GOLD.'; }
            td.end { text-align: '.$end.'; }';
    }

    /** The trusted logo as PNG bytes for mPDF's imageVars, converted in memory; no file is read but the brand asset. */
    private function logo(): string
    {
        $image = @imagecreatefromwebp(public_path('ui/vuexy/brand/logo.webp'));
        if ($image === false) {
            throw new RuntimeException('The company logo could not be read.');
        }
        // The brand asset is 1080 px; 14 mm at print resolution needs a fraction of that, and mPDF splits alpha per pixel.
        $scaled = imagescale($image, self::LOGO_PIXELS, -1, IMG_BICUBIC);
        if ($scaled === false) {
            throw new RuntimeException('The company logo could not be scaled.');
        }
        $image = $scaled;
        imagesavealpha($image, true);
        ob_start();
        $written = imagepng($image);
        $png = ob_get_clean();
        if (! $written || ! is_string($png) || $png === '') {
            throw new RuntimeException('The company logo could not be converted.');
        }

        return $png;
    }

    /**
     * Body text, escaped. mPDF replaces "{PAGENO}" (and the page-count aliases) anywhere in a finished page's text, so each
     * brace is written as its own text run: a name such as "{PAGENO}" stays literal and never becomes a page number.
     */
    private function e(string $text): string
    {
        return str_replace('{', '<span style="letter-spacing: 0.01pt">{</span>', $this->escape($text));
    }

    /** Trusted footer text, escaped, whose page aliases mPDF must still replace. */
    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
