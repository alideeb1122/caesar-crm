<?php

namespace App\Visa;

use App\Attendance\Exports\DeniedPdfAssets;
use Mpdf\Container\SimpleContainer;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use RuntimeException;

/**
 * VR2-B: the visa financial report as an A4 landscape PDF, returned as bytes for a private download: the company logo and
 * name, the facts and filters, the per-currency totals, then one section per currency with the screen's columns. All text is
 * escaped and the only markup is this class's own; every mPDF fetch is refused (DeniedPdfAssets), the logo is passed as
 * bytes and the fonts come from constant brand paths. Rows are written in bounded tables; the line count is bounded by
 * VisaFinanceReport::EXPORT_MAX_LINES before rendering starts.
 */
final class VisaFinanceReportPdf
{
    private const FONT = 'ibmplexarabic';

    private const ROWS_PER_TABLE = 100;

    private const LOGO_PIXELS = 240;

    private const NAVY = '#0b2545';

    private const GOLD = '#c8a24a';

    private const PEARL = '#f7f4ee';

    /** @param array $export VisaFinanceReport::exportFor*() */
    public function render(array $export, array $filters, string $reader, string $locale): string
    {
        $table = new VisaFinanceReportTable($locale, $export['departments']->count() > 1);
        $assets = new DeniedPdfAssets;
        $pdf = null;
        try {
            $pdf = new Mpdf([
                'mode' => 'utf-8', 'format' => 'A4-L', 'default_font' => self::FONT, 'default_font_size' => 8,
                'fontDir' => [public_path('ui/vuexy/brand')],
                'fontdata' => [self::FONT => ['R' => 'IBMPlexSansArabic-Regular.ttf', 'B' => 'IBMPlexSansArabic-Bold.ttf', 'useOTL' => 0xFF]],
                'tempDir' => VisaFinanceReportXlsx::scratch(), 'whitelistStreamWrappers' => [], 'showImageErrors' => true,
                'shrink_tables_to_fit' => 1, 'packTableData' => true, 'margin_left' => 8, 'margin_right' => 8, 'margin_top' => 10, 'margin_bottom' => 14, 'margin_footer' => 6,
            ], new SimpleContainer(['assetFetcher' => $assets, 'httpClient' => $assets, 'localContentLoader' => $assets]));
            $direction = $locale === 'ar' ? 'rtl' : 'ltr';
            $pdf->SetDirectionality($direction);
            // Unguessable page-count aliases, so no name in the report can turn into a page figure.
            $total = '{n'.bin2hex(random_bytes(8)).'}';
            $pdf->AliasNbPages($total);
            $pdf->AliasNbPageGroups('{g'.bin2hex(random_bytes(8)).'}');
            $pdf->SetTitle($table->t('visa_finance_report.title'));
            $pdf->SetAuthor($table->t('caesar_ui.brand'));
            $pdf->SetCreator($table->t('caesar_ui.brand'));
            $pdf->imageVars['logo'] = $this->logo();
            $pdf->WriteHTML($this->css($direction), HTMLParserMode::HEADER_CSS);
            $pdf->SetHTMLFooter('<table class="footer"><tr><td>'.$this->e($table->t('caesar_ui.brand').' · '.$table->t('visa_finance_report.title')).'</td><td class="end">'
                .$this->escape($table->t('visa_finance_report.page', ['page' => '{PAGENO}', 'pages' => $total])).'</td></tr></table>');
            foreach ($this->html($table, $export, $filters, $reader) as $html) {
                $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);
            }
            $bytes = $pdf->Output('', Destination::STRING_RETURN);
            if ($assets->refused !== []) {
                throw new RuntimeException('A visa finance report PDF tried to fetch an asset.');
            }

            return $bytes;
        } finally {
            // mPDF and its services reference each other; release the document now rather than at the next GC run.
            $pdf = null;
            gc_collect_cycles();
        }
    }

    /**
     * The body as bounded HTML chunks: heading and facts, totals by currency, then each currency section in tables of at most
     * ROWS_PER_TABLE lines with a repeated header and the section's own total last.
     *
     * @return list<string>
     */
    public function html(VisaFinanceReportTable $table, array $export, array $filters, string $reader): array
    {
        $facts = '';
        foreach ($table->facts($export, $filters, $reader) as [$label, $value]) {
            $facts .= '<tr><td class="label">'.$this->e($label).'</td><td>'.$this->e($value).'</td></tr>';
        }
        $chunks = ['<table class="brand"><tr><td class="logo"><img src="var:logo" height="13mm"></td><td><div class="company">'.$this->e($table->t('caesar_ui.brand'))
            .'</div><h1>'.$this->e($table->t('visa_finance_report.title')).'</h1></td></tr></table><table class="facts">'.$facts.'</table>'
            .'<p class="note">'.$this->e($table->notes()).'</p>'];
        if ($export['lines'] === []) {
            $chunks[] = '<p>'.$this->e($table->t('visa_finance_report.empty_filtered')).'</p>';

            return $chunks;
        }
        $money = array_map(fn (string $field): string => $table->t('visa_finance_report.columns.'.$field), VisaFinanceReportTable::MONEY);
        $totals = '<h2>'.$this->e($table->t('visa_finance_report.totals_title')).'</h2><table class="data"><thead><tr><th>'.$this->e($table->t('visa_finance_report.currency')).'</th><th>'
            .$this->e($table->t('visa_finance_report.lines')).'</th>'.implode('', array_map(fn (string $label): string => '<th>'.$this->e($label).'</th>', $money)).'</tr></thead><tbody>';
        foreach ($export['totals'] as $currency => $total) {
            $totals .= '<tr><td class="figure">'.$this->e($currency).'</td><td class="figure">'.$total['lines'].'</td>'
                .implode('', array_map(fn (string $field): string => '<td class="figure">'.$this->e($table->total($total, $field)).'</td>', VisaFinanceReportTable::MONEY)).'</tr>';
        }
        $chunks[] = $totals.'</tbody></table>';

        $headings = $table->headings();
        foreach (collect($export['lines'])->groupBy('currency') as $currency => $section) {
            $chunks[] = '<h2>'.$this->e($table->t('visa_finance_report.section', ['currency' => $currency])).'</h2>';
            foreach ($section->chunk(self::ROWS_PER_TABLE) as $index => $lines) {
                $html = '<table class="data" repeat_header="1"><thead><tr>'.implode('', array_map(fn (string $heading): string => '<th>'.$this->e($heading).'</th>', $headings)).'</tr></thead><tbody>';
                foreach ($lines->values() as $row => $line) {
                    $html .= '<tr'.($row % 2 === 1 ? ' class="alt"' : '').'>';
                    foreach ($table->cells($line) as [$kind, $value]) {
                        $html .= $kind === 'money' ? '<td class="figure">'.$this->e($table->money($value)).'</td>' : '<td>'.$this->e((string) $value).'</td>';
                    }
                    $html .= '</tr>';
                }
                if ($index === intdiv($section->count() - 1, self::ROWS_PER_TABLE)) {
                    $total = $export['totals'][$currency];
                    $html .= '<tr class="total"><td colspan="'.(count($headings) - count(VisaFinanceReportTable::MONEY)).'">'.$this->e($table->t('visa_finance_report.section_total', ['currency' => $currency])).'</td>'
                        .implode('', array_map(fn (string $field): string => '<td class="figure">'.$this->e($table->total($total, $field)).'</td>', VisaFinanceReportTable::MONEY)).'</tr>';
                }
                $chunks[] = $html.'</tbody></table>';
            }
        }

        return $chunks;
    }

    private function css(string $direction): string
    {
        $end = $direction === 'rtl' ? 'left' : 'right';

        return 'body { font-family: '.self::FONT.'; font-size: 8pt; color: #1d2433; }
            table.brand { width: 100%; border-bottom: 1.2pt solid '.self::GOLD.'; margin-bottom: 3mm; }
            td.logo { width: 17mm; }
            .company { color: '.self::GOLD.'; font-weight: bold; font-size: 10pt; }
            h1 { color: '.self::NAVY.'; font-size: 14pt; margin: 0; }
            h2 { color: '.self::NAVY.'; font-size: 10.5pt; margin: 4mm 0 1mm 0; }
            table.facts { margin-bottom: 2mm; }
            table.facts td { padding: 0.5mm 2mm 0.5mm 0; }
            td.label { color: #5b6475; }
            table.data { width: 100%; border-collapse: collapse; margin: 0; }
            table.data th { background-color: '.self::NAVY.'; color: #ffffff; font-weight: bold; padding: 1.2mm 1mm; border-bottom: 1pt solid '.self::GOLD.'; }
            table.data td { padding: 1mm; border-bottom: 0.3pt solid #ddd6c6; }
            tr.alt td { background-color: '.self::PEARL.'; }
            tr.total td { font-weight: bold; border-top: 1pt solid '.self::GOLD.'; }
            td.figure { direction: ltr; white-space: nowrap; }
            p.note { font-size: 7pt; color: #5b6475; margin: 1mm 0 2mm 0; }
            table.footer { width: 100%; font-size: 7pt; color: #5b6475; border-top: 0.5pt solid '.self::GOLD.'; }
            td.end { text-align: '.$end.'; }';
    }

    /** The trusted brand logo as PNG bytes for mPDF's imageVars, converted in memory (same asset as the attendance exports). */
    private function logo(): string
    {
        $image = @imagecreatefromwebp(public_path('ui/vuexy/brand/logo.webp'));
        $scaled = $image === false ? false : imagescale($image, self::LOGO_PIXELS, -1, IMG_BICUBIC);
        if ($scaled === false) {
            throw new RuntimeException('The company logo could not be read.');
        }
        imagesavealpha($scaled, true);
        ob_start();
        $written = imagepng($scaled);
        $png = ob_get_clean();
        if (! $written || ! is_string($png) || $png === '') {
            throw new RuntimeException('The company logo could not be converted.');
        }

        return $png;
    }

    /**
     * Body text, escaped. mPDF replaces "{PAGENO}" (and the page-count aliases) anywhere in a finished page's text, so each
     * brace is written as its own text run and a name such as "{PAGENO}" stays literal.
     */
    private function e(string $text): string
    {
        return str_replace('{', '<span style="letter-spacing: 0.01pt">{</span>', $this->escape($text));
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
