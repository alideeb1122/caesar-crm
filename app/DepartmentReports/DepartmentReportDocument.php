<?php

namespace App\DepartmentReports;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * The official Word document of one sent department report, written once from the frozen payload alone (DOCX, Office Open
 * XML through ZipArchive; no template, macro, link or external reference). The layout follows the earlier Caesar reports
 * system's exporter: A4 portrait, right-to-left Arabic paragraphs and tables, the Caesar logo and name in the page header,
 * navy and gold headings, a navy table header row repeated on every page, and "page X of Y" in the footer.
 *
 * The document holds the title, the department, the writer, the business date, the sending time, the narrative, the
 * obstacles and the facts summary (note and counts). The detail rows are in the spreadsheet; the document says how many
 * there are. Every text is XML-escaped and stripped of characters XML cannot hold, and the finished package is reopened
 * and every part parsed before it is accepted.
 */
final class DepartmentReportDocument
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    private const LOGO = 'brand/caesar-logo.png';

    private const NAVY = '10203F';

    private const GOLD = '7F5E21';

    private const MUTED = '596274';

    private const BORDER = 'DDCFAE';

    private const FONT = 'Arial';

    /** A4 text width in twips with the margins below (11906 - 2 x 850). */
    private const WIDTH = 10206;

    private const NS = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
        .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
        .'xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" '
        .'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
        .'xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"';

    private bool $rtl = true;

    /** Writes the document of $payload in $locale to $path (an existing empty private file). */
    public function render(array $payload, string $locale, string $path): void
    {
        $this->rtl = $locale === 'ar';
        $parts = [
            '[Content_Types].xml' => $this->contentTypes(),
            '_rels/.rels' => $this->rootRelationships(),
            'docProps/core.xml' => $this->core($payload, $locale),
            'docProps/app.xml' => $this->app($locale),
            'word/document.xml' => $this->document($payload, $locale),
            'word/styles.xml' => $this->styles($locale),
            'word/settings.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:settings '.self::NS.'>'
                .'<w:defaultTabStop w:val="720"/><w:compat><w:compatSetting w:name="compatibilityMode" w:uri="http://schemas.microsoft.com/office/word" w:val="15"/></w:compat></w:settings>',
            'word/_rels/document.xml.rels' => $this->documentRelationships(),
            'word/header1.xml' => $this->header($locale),
            'word/_rels/header1.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rIdLogo" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/caesar-logo.png"/></Relationships>',
            'word/footer1.xml' => $this->footer($locale),
        ];
        $logo = resource_path(self::LOGO);
        if (! is_file($logo)) {
            throw new RuntimeException('The report logo is missing.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The report document could not be opened for writing.');
        }
        try {
            foreach ($parts as $name => $xml) {
                $zip->addFromString($name, $xml);
            }
            $zip->addFile($logo, 'word/media/caesar-logo.png');
        } catch (Throwable $error) {
            $zip->close();
            throw $error;
        }
        if (! $zip->close()) {
            throw new RuntimeException('The report document could not be written.');
        }
        self::assertPackage($path);
    }

    /** Reopens a written document: every expected part is present and every XML part parses. */
    public static function assertPackage(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('The report document is not a readable package.');
        }
        try {
            foreach (['[Content_Types].xml', '_rels/.rels', 'word/document.xml', 'word/styles.xml', 'word/header1.xml', 'word/footer1.xml', 'word/media/caesar-logo.png'] as $part) {
                if ($zip->locateName($part) === false) {
                    throw new RuntimeException('The report document lacks '.$part.'.');
                }
            }
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);
                if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) {
                    $previous = libxml_use_internal_errors(true);
                    $valid = (new DOMDocument)->loadXML((string) $zip->getFromIndex($index), LIBXML_NONET);
                    libxml_clear_errors();
                    libxml_use_internal_errors($previous);
                    if (! $valid) {
                        throw new RuntimeException('The report document part '.$name.' is not well-formed.');
                    }
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function document(array $payload, string $locale): string
    {
        $t = fn (string $key, array $replace = []): string => trans('department_reports.document.'.$key, $replace, $locale);
        $facts = DepartmentReportFacts::present($payload['facts'], $locale);
        $body = $this->paragraph($t('kicker'), ['color' => self::GOLD, 'bold' => true, 'size' => 20], 'center')
            .$this->paragraph($payload['title'], [], 'center', 'ReportTitle')
            .$this->table([22, 78], array_map(fn (array $line): array => [[$line[0], true], [$line[1], false]], DepartmentReportPayload::lines($payload, $locale)), false);
        $body .= $this->paragraph(trans('department_reports.fields.summary', [], $locale), [], null, 'ReportHeading');
        foreach (DepartmentReportPayload::paragraphs($payload['summary']) as $line) {
            $body .= $this->paragraph($line);
        }
        $body .= $this->paragraph(trans('department_reports.fields.obstacles', [], $locale), [], null, 'ReportHeading');
        $obstacles = DepartmentReportPayload::paragraphs($payload['obstacles']);
        foreach ($obstacles === [] ? [$t('no_obstacles')] : $obstacles as $line) {
            $body .= $this->paragraph($line, $obstacles === [] ? ['color' => self::MUTED] : []);
        }
        $body .= $this->paragraph(trans('department_reports.fields.facts', [], $locale), [], null, 'ReportHeading');
        $body .= $this->paragraph($facts['note'], ['color' => self::MUTED, 'size' => 20]);
        if ($facts['counts'] !== []) {
            $body .= $this->table([70, 30], [[[$t('measure'), true], [$t('value'), true]],
                ...array_map(fn (array $count): array => [[$count[0], false], [(string) $count[1], false]], $facts['counts'])], true);
        }
        $rows = array_sum(array_map(fn (array $table): int => count($table['rows']), $facts['tables']));
        if ($rows > 0) {
            $body .= $this->paragraph($t('details_attached', ['count' => $rows]), ['color' => self::MUTED, 'size' => 20]);
        }
        $body .= $this->paragraph($t('frozen'), ['color' => self::MUTED, 'size' => 18]);
        $section = '<w:sectPr><w:headerReference w:type="default" r:id="rIdHeader"/><w:footerReference w:type="default" r:id="rIdFooter"/>'
            .'<w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1300" w:right="850" w:bottom="1100" w:left="850" w:header="400" w:footer="450" w:gutter="0"/>'
            .($this->rtl ? '<w:bidi/>' : '').'</w:sectPr>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document '.self::NS.'><w:body>'.$body.$section.'</w:body></w:document>';
    }

    private function header(string $locale): string
    {
        $size = 571500; // 60 px in EMU
        $logo = '<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="'.$size.'" cy="'.$size.'"/><wp:docPr id="1" name="Caesar logo" descr="'
            .$this->escape(trans('caesar_ui.brand', [], $locale)).'"/><wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            .'<pic:pic><pic:nvPicPr><pic:cNvPr id="0" name="caesar-logo.png"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed="rIdLogo"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            .'<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$size.'" cy="'.$size.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:hdr '.self::NS.'>'
            .'<w:p><w:pPr>'.($this->rtl ? '<w:bidi/>' : '').'<w:spacing w:after="0"/><w:jc w:val="center"/></w:pPr>'.$logo.'</w:p>'
            .'<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="4" w:color="'.self::BORDER.'"/></w:pBdr>'.($this->rtl ? '<w:bidi/>' : '').'<w:spacing w:after="0"/><w:jc w:val="center"/></w:pPr>'
            .$this->run(trans('caesar_ui.brand', [], $locale), ['color' => self::GOLD, 'bold' => true, 'size' => 20]).'</w:p></w:hdr>';
    }

    private function footer(string $locale): string
    {
        [$before, $middle, $after] = explode('|', trans('department_reports.document.page', [], $locale)) + ['', '', ''];
        $style = ['color' => self::MUTED, 'size' => 18];
        $field = fn (string $code): string => '<w:fldSimple w:instr=" '.$code.' \* MERGEFORMAT ">'.$this->run('1', $style).'</w:fldSimple>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:ftr '.self::NS.'><w:p><w:pPr>'.($this->rtl ? '<w:bidi/>' : '').'<w:jc w:val="center"/></w:pPr>'
            .$this->run($before, $style).$field('PAGE').$this->run($middle, $style).$field('NUMPAGES').$this->run($after, $style).'</w:p></w:ftr>';
    }

    /**
     * A full-width table; $widths are the column percentages. Each cell is [text, bold]. With $headed the first row is the navy header
     * row, repeated on every page.
     *
     * @param  list<int>  $widths
     */
    private function table(array $widths, array $rows, bool $headed): string
    {
        $columns = array_map(fn (int $percent): int => intdiv(self::WIDTH * $percent, 100), $widths);
        $border = fn (string $side): string => '<w:'.$side.' w:val="single" w:sz="4" w:space="0" w:color="'.self::BORDER.'"/>';
        $xml = '<w:tbl><w:tblPr>'.($this->rtl ? '<w:bidiVisual/>' : '').'<w:tblW w:w="'.self::WIDTH.'" w:type="dxa"/><w:tblBorders>'
            .implode('', array_map($border, ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'])).'</w:tblBorders><w:tblLayout w:type="fixed"/>'
            .'<w:tblCellMar><w:top w:w="60" w:type="dxa"/><w:left w:w="100" w:type="dxa"/><w:bottom w:w="60" w:type="dxa"/><w:right w:w="100" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>'
            .implode('', array_map(fn (int $width): string => '<w:gridCol w:w="'.$width.'"/>', $columns)).'</w:tblGrid>';
        foreach ($rows as $index => $cells) {
            $header = $headed && $index === 0;
            $xml .= '<w:tr><w:trPr><w:cantSplit/>'.($header ? '<w:tblHeader/>' : '').'</w:trPr>';
            foreach ($cells as $column => [$text, $bold]) {
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="'.$columns[$column].'" w:type="dxa"/>'.($header ? '<w:shd w:val="clear" w:color="auto" w:fill="'.self::NAVY.'"/>' : '')
                    .(! $headed && $column === 0 ? '<w:shd w:val="clear" w:color="auto" w:fill="F7F3EA"/>' : '').'</w:tcPr>'
                    .$this->paragraph($text, ['bold' => $bold || $header, 'color' => $header ? 'FFFFFF' : null], $header ? 'center' : null, null, true).'</w:tc>';
            }
            $xml .= '</w:tr>';
        }

        return $xml.'</w:tbl>'.$this->paragraph('', ['size' => 8]);
    }

    /** @param array{bold?: bool, color?: ?string, size?: int} $style */
    private function paragraph(string $text, array $style = [], ?string $align = null, ?string $styleId = null, bool $tight = false): string
    {
        return '<w:p><w:pPr>'.($styleId === null ? '' : '<w:pStyle w:val="'.$styleId.'"/>').($this->rtl ? '<w:bidi/>' : '')
            .($tight ? '<w:spacing w:before="0" w:after="0"/>' : '').($align === null ? '' : '<w:jc w:val="'.$align.'"/>').'</w:pPr>'
            .($text === '' ? '' : $this->run($text, $style)).'</w:p>';
    }

    /**
     * One run; Arabic text is marked right-to-left so Word shapes and orders it, while a purely Latin or numeric value
     * (a reference, a date, a code) stays a left-to-right run inside the right-to-left paragraph and keeps its order.
     */
    private function run(string $text, array $style = []): string
    {
        $text = $this->clean($text);
        $size = $style['size'] ?? null;
        $properties = '<w:rFonts w:ascii="'.self::FONT.'" w:hAnsi="'.self::FONT.'" w:cs="'.self::FONT.'"/>'
            .(($style['bold'] ?? false) ? '<w:b/><w:bCs/>' : '').(($style['color'] ?? null) !== null ? '<w:color w:val="'.$style['color'].'"/>' : '')
            .($size === null ? '' : '<w:sz w:val="'.$size.'"/><w:szCs w:val="'.$size.'"/>').(preg_match('/\p{Arabic}/u', $text) === 1 ? '<w:rtl/>' : '');

        return '<w:r><w:rPr>'.$properties.'</w:rPr><w:t xml:space="preserve">'.$this->escape($text).'</w:t></w:r>';
    }

    private function styles(string $locale): string
    {
        $language = $locale === 'ar' ? '<w:lang w:val="ar-SY" w:bidi="ar-SY"/>' : '<w:lang w:val="en-US" w:bidi="ar-SY"/>';
        $heading = fn (string $id, string $name, int $size, string $color, string $extra): string => '<w:style w:type="paragraph" w:customStyle="1" w:styleId="'.$id.'"><w:name w:val="'.$name.'"/>'
            .'<w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/><w:pPr><w:keepNext/>'.$extra.'</w:pPr><w:rPr><w:b/><w:bCs/><w:color w:val="'.$color.'"/>'
            .'<w:sz w:val="'.$size.'"/><w:szCs w:val="'.$size.'"/></w:rPr></w:style>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles '.self::NS.'><w:docDefaults><w:rPrDefault><w:rPr>'
            .'<w:rFonts w:ascii="'.self::FONT.'" w:hAnsi="'.self::FONT.'" w:eastAsia="'.self::FONT.'" w:cs="'.self::FONT.'"/><w:sz w:val="22"/><w:szCs w:val="22"/>'.$language
            .'</w:rPr></w:rPrDefault><w:pPrDefault><w:pPr>'.($this->rtl ? '<w:bidi/>' : '').'<w:spacing w:after="120" w:line="300" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            .'<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            .$heading('ReportTitle', 'Report Title', 34, self::NAVY, '<w:spacing w:before="120" w:after="240"/><w:outlineLvl w:val="0"/>')
            .$heading('ReportHeading', 'Report Heading', 26, self::GOLD, '<w:pBdr><w:bottom w:val="single" w:sz="4" w:space="2" w:color="'.self::BORDER.'"/></w:pBdr><w:spacing w:before="280" w:after="100"/><w:outlineLvl w:val="1"/>')
            .'</w:styles>';
    }

    private function contentTypes(): string
    {
        $main = 'application/vnd.openxmlformats-officedocument.wordprocessingml.';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            .'<Default Extension="png" ContentType="image/png"/>'
            .'<Override PartName="/word/document.xml" ContentType="'.$main.'document.main+xml"/><Override PartName="/word/styles.xml" ContentType="'.$main.'styles+xml"/>'
            .'<Override PartName="/word/settings.xml" ContentType="'.$main.'settings+xml"/><Override PartName="/word/header1.xml" ContentType="'.$main.'header+xml"/>'
            .'<Override PartName="/word/footer1.xml" ContentType="'.$main.'footer+xml"/>'
            .'<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            .'<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>';
    }

    private function rootRelationships(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>';
    }

    private function documentRelationships(): string
    {
        $type = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rIdStyles" Type="'.$type.'styles" Target="styles.xml"/><Relationship Id="rIdSettings" Type="'.$type.'settings" Target="settings.xml"/>'
            .'<Relationship Id="rIdHeader" Type="'.$type.'header" Target="header1.xml"/><Relationship Id="rIdFooter" Type="'.$type.'footer" Target="footer1.xml"/></Relationships>';
    }

    private function core(array $payload, string $locale): string
    {
        $brand = $this->escape(trans('caesar_ui.brand', [], $locale));
        $created = (new DateTimeImmutable($payload['submitted_at'], new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '
            .'xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .'<dc:title>'.$this->escape($this->clean($payload['title'])).'</dc:title><dc:creator>'.$brand.'</dc:creator><cp:lastModifiedBy>'.$brand.'</cp:lastModifiedBy>'
            .'<dc:language>'.($locale === 'ar' ? 'ar-SY' : 'en-US').'</dc:language>'
            .'<dcterms:created xsi:type="dcterms:W3CDTF">'.$created.'</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">'.$created.'</dcterms:modified></cp:coreProperties>';
    }

    private function app(string $locale): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            .'<Application>'.$this->escape(trans('caesar_ui.brand', [], $locale)).'</Application></Properties>';
    }

    /** Removes what XML 1.0 cannot carry (control characters other than tab and line breaks). */
    private function clean(string $text): string
    {
        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
