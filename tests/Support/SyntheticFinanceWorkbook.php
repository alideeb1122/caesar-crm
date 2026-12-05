<?php

namespace Tests\Support;

use RuntimeException;
use ZipArchive;

/**
 * FIN-DAILY-REPORT synthetic workbook, never derived from the real Finance file: a plain XLSX package with named sheets,
 * workbook-level defined names and cells written exactly as a spreadsheet application stores them (formula with or without a
 * cached <v>, error results, strings). Amounts are invented. Cells are given as 'Sheet' => ['C60' => cell spec].
 *
 * A cell spec is ['v' => '123.4'] (a literal number), ['f' => 'SUM(C56:C59)', 'v' => '123.4'] (formula with cache),
 * ['f' => 'SUM(C56:C59)'] (no cache), ['f' => 'X!A1', 'v' => '#REF!', 't' => 'e'] (error) or ['t' => 'str', 'v' => 'text'].
 */
final class SyntheticFinanceWorkbook
{
    /** The default sheets: a leading-space ARGO tab and an Arabic summary, as in the structural evidence, with invented data. */
    public const SUMMARY = 'المبالغ الاجمالية';

    public static function contractNames(string $sheet = self::SUMMARY): array
    {
        return [
            'CRM_CASH_USD' => "'$sheet'!\$E\$6", 'CRM_CASH_LOCAL' => "'$sheet'!\$H\$6",
            'CRM_BANK_USD' => "'$sheet'!\$E\$19", 'CRM_BANK_LOCAL' => "'$sheet'!\$H\$19",
            'CRM_PROFIT_USD' => "'$sheet'!\$C\$60",
        ];
    }

    /** Cells for the contract names above with valid cached results. */
    public static function cells(string $cashUsd = '1500.25', string $cashLocal = '2750000', string $bankUsd = '9800.5', string $bankLocal = '125000000', string $profitUsd = '640.75'): array
    {
        return [self::SUMMARY => [
            'E6' => ['f' => 'SUM(E2:E5)', 'v' => $cashUsd], 'H6' => ['f' => 'SUM(H2:H5)', 'v' => $cashLocal],
            'E19' => ['f' => 'E20+E21', 'v' => $bankUsd], 'H19' => ['f' => 'H20+H21', 'v' => $bankLocal],
            'C60' => ['f' => 'SUM(C56:C59)', 'v' => $profitUsd],
        ]];
    }

    /** Writes the package and returns its bytes. $names: name => reference; $extra: part => xml (e.g. an external link). */
    public static function bytes(array $cells, array $names, array $options = []): string
    {
        $sheets = array_values(array_unique([...array_keys($cells), ...($options['sheets'] ?? [self::SUMMARY, ' ARGO', 'الملخص'])]));
        $path = tempnam(sys_get_temp_dir(), 'fdr-xlsx-');
        $zip = new ZipArchive;
        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Synthetic workbook could not be created.');
        }
        $overrides = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
        $sheetList = '';
        $relations = '';
        foreach ($sheets as $index => $sheet) {
            $number = $index + 1;
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$number.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheetList .= '<sheet name="'.htmlspecialchars($sheet, ENT_XML1).'" sheetId="'.$number.'" r:id="rId'.$number.'"/>';
            $relations .= '<Relationship Id="rId'.$number.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$number.'.xml"/>';
            $zip->addFromString('xl/worksheets/sheet'.$number.'.xml', self::sheet($cells[$sheet] ?? []));
        }
        $defined = '';
        foreach ($names as $name => $reference) {
            $defined .= '<definedName name="'.$name.'">'.htmlspecialchars($reference, ENT_XML1).'</definedName>';
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'.$overrides.'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.($options['doctype'] ?? '').'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<workbookPr'.(($options['date1904'] ?? false) ? ' date1904="1"' : '').'/><sheets>'.$sheetList.'</sheets>'.($defined === '' ? '' : '<definedNames>'.$defined.'</definedNames>')
            .'<calcPr calcId="191029"'.(($options['fullCalcOnLoad'] ?? false) ? ' fullCalcOnLoad="1"' : '').'/></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relations.'</Relationships>');
        foreach ($options['extra'] ?? [] as $part => $xml) {
            $zip->addFromString($part, $xml);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    /** Writes the package to a new temporary file and returns its path; the caller removes it. */
    public static function path(array $cells, array $names, array $options = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fdr-xlsx-');
        file_put_contents($path, self::bytes($cells, $names, $options));

        return $path;
    }

    private static function sheet(array $cells): string
    {
        $rows = [];
        foreach ($cells as $reference => $cell) {
            preg_match('/\A[A-Z]+([0-9]+)\z/', $reference, $match);
            $type = isset($cell['t']) ? ' t="'.$cell['t'].'"' : '';
            $rows[(int) $match[1]][] = '<c r="'.$reference.'"'.$type.'>'.(isset($cell['f']) ? '<f>'.htmlspecialchars($cell['f'], ENT_XML1).'</f>' : '')
                .(isset($cell['v']) ? '<v>'.htmlspecialchars($cell['v'], ENT_XML1).'</v>' : '').'</c>';
        }
        ksort($rows);
        $data = '';
        foreach ($rows as $number => $row) {
            $data .= '<row r="'.$number.'">'.implode('', $row).'</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$data.'</sheetData></worksheet>';
    }
}
