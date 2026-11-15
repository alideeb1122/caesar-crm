<?php

namespace App\Reservations;

use App\Attendance\Exports\DeniedPdfAssets;
use Mpdf\Container\SimpleContainer;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use RuntimeException;

/**
 * S18-RES-REPORTS B: the reservations report as an A4 landscape PDF, returned as bytes for a private download: the company
 * logo and name, scope, period and filters, then air tickets and ground transport as separate sections, each with its
 * per-currency totals over every matching record and its rows grouped by currency. A section lists at most $maxRows rows
 * (newest first, the page's order); its matched, listed and omitted counts are always printed, with a warning when rows are
 * omitted, so a bounded PDF never reads as complete. The CSV holds every row. Same rendering guards as the visa report PDF:
 * all text escaped, every mPDF fetch refused (DeniedPdfAssets), the logo passed as bytes, fonts from constant brand paths.
 */
final class ReservationReportPdf
{
    public const MAX_ROWS = 1000;

    private const FONT = 'ibmplexarabic';

    private const ROWS_PER_TABLE = 100;

    private const LOGO_PIXELS = 240;

    private const DIRECTORY = 'private/reservation-report-export';

    private const NAVY = '#0b2545';

    private const GOLD = '#c8a24a';

    private const PEARL = '#f7f4ee';

    public function __construct(private readonly int $maxRows = self::MAX_ROWS) {}

    /** @param array $export ReservationReport::exportFor*() */
    public function render(array $export, array $filters, string $locale): string
    {
        $table = new ReservationReportTable($locale, $export['departments']->count() > 1);
        $assets = new DeniedPdfAssets;
        $pdf = null;
        try {
            $pdf = new Mpdf([
                'mode' => 'utf-8', 'format' => 'A4-L', 'default_font' => self::FONT, 'default_font_size' => 7,
                'fontDir' => [public_path('ui/vuexy/brand')],
                'fontdata' => [self::FONT => ['R' => 'IBMPlexSansArabic-Regular.ttf', 'B' => 'IBMPlexSansArabic-Bold.ttf', 'useOTL' => 0xFF]],
                'tempDir' => $this->scratch(), 'whitelistStreamWrappers' => [], 'showImageErrors' => true,
                'shrink_tables_to_fit' => 1, 'margin_left' => 8, 'margin_right' => 8, 'margin_top' => 10, 'margin_bottom' => 14, 'margin_footer' => 6,
            ], new SimpleContainer(['assetFetcher' => $assets, 'httpClient' => $assets, 'localContentLoader' => $assets]));
            $direction = $locale === 'ar' ? 'rtl' : 'ltr';
            $pdf->SetDirectionality($direction);
            // Unguessable page-count aliases, so no name in the report can turn into a page figure.
            $total = '{n'.bin2hex(random_bytes(8)).'}';
            $pdf->AliasNbPages($total);
            $pdf->AliasNbPageGroups('{g'.bin2hex(random_bytes(8)).'}');
            $pdf->SetTitle($table->t('reservation_report.title'));
            $pdf->SetAuthor($table->t('caesar_ui.brand'));
            $pdf->SetCreator($table->t('caesar_ui.brand'));
            $pdf->imageVars['logo'] = $this->logo();
            $pdf->WriteHTML($this->css($direction), HTMLParserMode::HEADER_CSS);
            $pdf->SetHTMLFooter('<table class="footer"><tr><td>'.$this->e($table->t('caesar_ui.brand').' · '.$table->t('reservation_report.title')).'</td><td class="end">'
                .$this->escape($table->t('reservation_report.page', ['page' => '{PAGENO}', 'pages' => $total])).'</td></tr></table>');
            foreach ($this->html($table, $export, $filters) as $html) {
                $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);
            }
            $bytes = $pdf->Output('', Destination::STRING_RETURN);
            if ($assets->refused !== []) {
                throw new RuntimeException('A reservations report PDF tried to fetch an asset.');
            }

            return $bytes;
        } finally {
            // mPDF and its services reference each other; release the document now rather than at the next GC run.
            $pdf = null;
            gc_collect_cycles();
        }
    }

    /**
     * The body as bounded HTML chunks: heading and facts, then each section's counts, totals by currency and rows by currency
     * in tables of at most ROWS_PER_TABLE lines with a repeated header.
     *
     * @return list<string>
     */
    public function html(ReservationReportTable $table, array $export, array $filters): array
    {
        $facts = '';
        foreach ($table->facts($export, $filters) as [$label, $value]) {
            $facts .= '<tr><td class="label">'.$this->e($label).'</td><td>'.$this->e($value).'</td></tr>';
        }
        $chunks = ['<table class="brand"><tr><td class="logo"><img src="var:logo" height="13mm"></td><td><div class="company">'.$this->e($table->t('caesar_ui.brand'))
            .'</div><h1>'.$this->e($table->t('reservation_report.title')).'</h1></td></tr></table><table class="facts">'.$facts.'</table>'
            .'<p class="note">'.$this->e($table->t('reservation_report.time_note').' '.$table->t('reservation_report.correction_note').' '.$table->t('reservation_report.totals_note')).'</p>'];

        foreach (['tickets' => [ReservationReportTable::TICKET_TOTALS, $table->ticketColumns(false), ReservationReportTable::TICKET_MONEY],
            'ground' => [ReservationReportTable::GROUND_TOTALS, $table->groundColumns(), ReservationReportTable::GROUND_MONEY]] as $section => [$fields, $columns, $money]) {
            $totals = $export[$section === 'tickets' ? 'ticket_totals' : 'ground_totals'];
            $rows = collect($export[$section]->take($this->maxRows)->all());
            $matched = ReservationReportTable::matched($totals);
            $omitted = $matched - $rows->count();
            $chunks[] = '<h2>'.$this->e($table->t('reservation_report.'.$section.'_title')).'</h2><p class="counts" data-section="'.$section.'">'
                .$this->e($table->t('reservation_report.counts', ['matched' => $matched, 'exported' => $rows->count(), 'omitted' => $omitted])).'</p>'
                .($omitted > 0 ? '<p class="omitted">'.$this->e($table->t('reservation_report.pdf_omitted', ['section' => $table->t('reservation_report.'.$section.'_title'),
                    'matched' => $matched, 'exported' => $rows->count(), 'omitted' => $omitted])).'</p>' : '');
            if ($matched === 0) {
                $chunks[] = '<p>'.$this->e($table->t('reservation_report.empty_filtered')).'</p>';

                continue;
            }
            $html = '<table class="data"><thead><tr><th>'.$this->e($table->t('reservation_report.currency')).'</th>'
                .implode('', array_map(fn (string $field): string => '<th>'.$this->e($table->heading($field)).'</th>', $fields)).'</tr></thead><tbody>';
            foreach ($totals as $currency => $total) {
                $html .= '<tr><td class="figure">'.$this->e($currency).'</td>'
                    .implode('', array_map(fn (string $field): string => '<td class="figure">'.$this->e((string) $total[$field]).'</td>', $fields)).'</tr>';
            }
            $chunks[] = $html.'</tbody></table>';
            // Phase C: the same totals per employee then currency, over every matching record like the totals above.
            $html = '<h3>'.$this->e($table->t('reservation_report.creators_title')).'</h3><table class="data" repeat_header="1"><thead><tr><th>'
                .$this->e($table->heading('creator')).'</th><th>'.$this->e($table->t('reservation_report.currency')).'</th>'
                .implode('', array_map(fn (string $field): string => '<th>'.$this->e($table->heading($field)).'</th>', $fields)).'</tr></thead><tbody>';
            foreach ($export[$section === 'tickets' ? 'ticket_creators' : 'ground_creators'] as $total) {
                $html .= '<tr data-creator="'.$total['creator_id'].'"><td>'.$this->e($table->creator($total)).'</td><td class="figure">'.$this->e($total['currency']).'</td>'
                    .implode('', array_map(fn (string $field): string => '<td class="figure">'.$this->e((string) $total[$field]).'</td>', $fields)).'</tr>';
            }
            $chunks[] = $html.'</tbody></table>';

            foreach ($rows->groupBy('currency') as $currency => $lines) {
                $chunks[] = '<h3>'.$this->e($table->t('reservation_report.currency_rows', ['currency' => $currency, 'count' => $lines->count(), 'records' => $totals[$currency]['records']])).'</h3>';
                foreach ($lines->chunk(self::ROWS_PER_TABLE) as $part) {
                    $html = '<table class="data" repeat_header="1"><thead><tr>'.implode('', array_map(fn (string $column): string => '<th>'.$this->e($table->heading($column)).'</th>', $columns)).'</tr></thead><tbody>';
                    foreach ($part->values() as $index => $row) {
                        $cells = $section === 'tickets' ? $table->ticket($row) : $table->ground($row);
                        $html .= '<tr'.($index % 2 === 1 ? ' class="alt"' : '').'>';
                        foreach ($columns as $column) {
                            $html .= '<td'.(in_array($column, [...$money, 'reference', 'created_at', 'travel_at', 'pnr', 'currency'], true) ? ' class="figure"' : '').'>'
                                .$this->e($cells[$column] ?? $table->t('reservation_report.none')).'</td>';
                        }
                        $html .= '</tr>';
                    }
                    $chunks[] = $html.'</tbody></table>';
                }
            }
        }

        return $chunks;
    }

    private function css(string $direction): string
    {
        $end = $direction === 'rtl' ? 'left' : 'right';

        return 'body { font-family: '.self::FONT.'; font-size: 7pt; color: #1d2433; }
            table.brand { width: 100%; border-bottom: 1.2pt solid '.self::GOLD.'; margin-bottom: 3mm; }
            td.logo { width: 17mm; }
            .company { color: '.self::GOLD.'; font-weight: bold; font-size: 10pt; }
            h1 { color: '.self::NAVY.'; font-size: 14pt; margin: 0; }
            h2 { color: '.self::NAVY.'; font-size: 11pt; margin: 5mm 0 1mm 0; border-bottom: 0.8pt solid '.self::GOLD.'; }
            h3 { color: '.self::NAVY.'; font-size: 9pt; margin: 3mm 0 1mm 0; }
            table.facts { margin-bottom: 2mm; }
            table.facts td { padding: 0.5mm 2mm 0.5mm 0; }
            td.label { color: #5b6475; }
            table.data { width: 100%; border-collapse: collapse; margin: 0 0 2mm 0; }
            table.data th { background-color: '.self::NAVY.'; color: #ffffff; font-weight: bold; padding: 1mm; border-bottom: 1pt solid '.self::GOLD.'; }
            table.data td { padding: 0.8mm 1mm; border-bottom: 0.3pt solid #ddd6c6; }
            tr.alt td { background-color: '.self::PEARL.'; }
            td.figure { direction: ltr; white-space: nowrap; }
            p.note { font-size: 7pt; color: #5b6475; margin: 1mm 0 2mm 0; }
            p.counts { font-weight: bold; margin: 1mm 0; }
            p.omitted { font-weight: bold; color: #8a4b00; background-color: #fff3cd; padding: 1.5mm; border: 0.6pt solid #e0b000; margin: 1mm 0 2mm 0; }
            table.footer { width: 100%; font-size: 7pt; color: #5b6475; border-top: 0.5pt solid '.self::GOLD.'; }
            td.end { text-align: '.$end.'; }';
    }

    /** A private, git-ignored directory for mPDF's temporary files. */
    private function scratch(): string
    {
        $directory = storage_path('app/'.self::DIRECTORY);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The reservations report export scratch directory could not be created.');
        }

        return $directory;
    }

    /** The trusted brand logo as PNG bytes for mPDF's imageVars, converted in memory (same asset as the other exports). */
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
