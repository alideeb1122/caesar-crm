<?php

namespace App\Finance;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use ZipArchive;

/**
 * FIN-ANNUAL-WORKBOOK synthetic annual template, never derived from the real Finance workbook: invented accounts and amounts
 * that demonstrate the annual contract (docs/00-context/FIN_ANNUAL_WORKBOOK.md) so the flow can be tried end to end before
 * Finance maps its own workbook. Every day of the year is one row, January 1 on row DAY_ROW, in the summary, the accounts
 * grid and the revenue sheet alike:
 *
 * - الحركات (journal): each receipt or payment with its date, account and amount in the account's own currency.
 * - الحسابات اليومية (accounts grid): per account, the day's opening (the previous row's closing; on January 1 the prior
 *   year's December 31 closing from الترحيل), receipts and payments summed from the journal for that date, and closing.
 * - الإيرادات والأرباح: revenue entered under its own date, and net operations profit (USD) of the day.
 * - الترحيل: the prior year's December 31 closing per account and revenue per currency; blank stays blank.
 * - الملخص اليومي (summary, the CRM_* names): the report day, the source dates, closing cash and bank per currency, profit, and
 *   the revenue of the day before. A missing opening makes the account's closings and its totals empty text, never zero.
 *
 * bytes() also writes the results a spreadsheet application would store for the given inputs, so tests and trials can read
 * a "saved" workbook; it evaluates only this model, never an arbitrary formula.
 */
final class FinanceAnnualSampleWorkbook
{
    public const DAY_ROW = 5;

    public const SUMMARY = 'الملخص اليومي';

    public const GRID = 'الحسابات اليومية';

    public const JOURNAL = 'الحركات';

    public const REVENUE = 'الإيرادات والأرباح';

    public const CARRY = 'الترحيل';

    public const RECEIPT = 'قبض';

    public const PAYMENT = 'صرف';

    /** Account key => [kind, currency, label]. Both Homs boxes are cash; the USDT wallet is entered at its USD value, in bank USD once. */
    public const ACCOUNTS = [
        'HOMS_CASH_USD' => ['cash', 'USD', 'صندوق حمص العادي — دولار'],
        'HOMS_CASH_SYP' => ['cash', 'SYP', 'صندوق حمص العادي — ليرة'],
        'HOMS_SAVING_USD' => ['cash', 'USD', 'صندوق حمص Saving — دولار'],
        'HOMS_SAVING_SYP' => ['cash', 'SYP', 'صندوق حمص Saving — ليرة'],
        'ERBIL_CASH_USD' => ['cash', 'USD', 'صندوق أربيل — دولار'],
        'ERBIL_CASH_IQD' => ['cash', 'IQD', 'صندوق أربيل — دينار'],
        'UAE_CASH_USD' => ['cash', 'USD', 'صندوق الإمارات — دولار'],
        'UAE_CASH_AED' => ['cash', 'AED', 'صندوق الإمارات — درهم'],
        'BANK_USD' => ['bank', 'USD', 'حساب مصرفي — دولار'],
        'BANK_SYP' => ['bank', 'SYP', 'حساب مصرفي — ليرة'],
        'BANK_IQD' => ['bank', 'IQD', 'حساب مصرفي — دينار'],
        'BANK_AED' => ['bank', 'AED', 'حساب مصرفي — درهم'],
        'USDT_WALLET' => ['bank', 'USD', 'محفظة USDT — بقيمتها بالدولار'],
    ];

    public const CURRENCIES = ['USD', 'SYP', 'IQD', 'AED'];

    /** Summary columns: report date, opening source date, revenue date, cash ×4, bank ×4, profit, revenue ×4. */
    private const SUMMARY_COLUMNS = ['date' => 'A', 'opening_date' => 'B', 'revenue_date' => 'C',
        'cash' => ['USD' => 'D', 'SYP' => 'E', 'IQD' => 'F', 'AED' => 'G'], 'bank' => ['USD' => 'H', 'SYP' => 'I', 'IQD' => 'J', 'AED' => 'K'],
        'profit' => 'L', 'revenue' => ['USD' => 'M', 'SYP' => 'N', 'IQD' => 'O', 'AED' => 'P']];

    /** Revenue sheet columns: revenue by currency under its own date, then the day's profit. */
    private const REVENUE_COLUMNS = ['USD' => 'B', 'SYP' => 'C', 'IQD' => 'D', 'AED' => 'E', 'profit' => 'F'];

    /** First carry-forward row: accounts in ACCOUNTS order, then two blank rows, then revenue by currency. */
    private const CARRY_ROW = 5;

    /** Styles: 0 default, 1 date, 2 amount, 3 heading, 4 input amount, 5 note. */
    private const DATE = 1;

    private const AMOUNT = 2;

    private const HEADING = 3;

    private const INPUT = 4;

    private const NOTE = 5;

    /** The workbook-level contract names, all on the January 1 row of the summary. */
    public static function names(): array
    {
        $sheet = "'".self::SUMMARY."'!";
        $row = '$'.self::DAY_ROW;
        $names = ['CRM_REPORT_DATE' => $sheet.'$A'.$row, 'CRM_REVENUE_DATE' => $sheet.'$C'.$row, 'CRM_PROFIT_USD' => $sheet.'$L'.$row];
        foreach (['cash' => 'CRM_CASH', 'bank' => 'CRM_BANK', 'revenue' => 'CRM_REVENUE'] as $metric => $stem) {
            foreach (self::SUMMARY_COLUMNS[$metric] as $currency => $column) {
                $names[$stem.'_'.$currency] = $sheet.'$'.$column.$row;
            }
        }

        return $names;
    }

    /**
     * The package for $year. $data (all optional, amounts as strings or numbers, dates Y-m-d):
     * carry [account => amount], carry_revenue [currency => amount], movements [[date, account, RECEIPT|PAYMENT, amount, note?]],
     * revenue [date => [currency => amount]], profit [date => amount]. $options: names (replaces the contract names),
     * fullCalcOnLoad, overrides ['Sheet' => ['C9' => cell spec]] applied last, as in the test workbook writer.
     */
    public static function bytes(int $year, array $data = [], array $options = []): string
    {
        $days = self::days($year);
        $model = self::model($days, $data);
        $sheets = [
            self::SUMMARY => self::summarySheet($days, $model, $data),
            self::GRID => self::gridSheet($days, $model),
            self::JOURNAL => self::journalSheet($data['movements'] ?? []),
            self::REVENUE => self::revenueSheet($days, $data),
            self::CARRY => self::carrySheet($data),
        ];
        foreach ($options['overrides'] ?? [] as $sheet => $cells) {
            $sheets[$sheet]['cells'] = array_replace($sheets[$sheet]['cells'], $cells);
        }

        return self::package($sheets, $options['names'] ?? self::names(), (bool) ($options['fullCalcOnLoad'] ?? false));
    }

    /** Every date of $year, January 1 first. */
    public static function days(int $year): array
    {
        $days = [];
        $day = new DateTimeImmutable($year.'-01-01', new DateTimeZone('UTC'));
        while ((int) $day->format('Y') === $year) {
            $days[] = $day->format('Y-m-d');
            $day = $day->modify('+1 day');
        }

        return $days;
    }

    /** The row of $date in every day sheet. */
    public static function row(string $date): int
    {
        return self::DAY_ROW + (int) (new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('z');
    }

    /** The values the formulas produce: per day and account opening/receipts/payments/closing (null = empty text). */
    private static function model(array $days, array $data): array
    {
        $moves = [];
        foreach ($data['movements'] ?? [] as [$date, $account, $type, $amount]) {
            $moves[$date][$account][$type] = ($moves[$date][$account][$type] ?? 0.0) + (float) $amount;
        }
        $model = [];
        foreach (array_keys(self::ACCOUNTS) as $account) {
            $carry = $data['carry'][$account] ?? null;
            $closing = $carry === null || $carry === '' ? null : (float) $carry;
            foreach ($days as $date) {
                $in = $moves[$date][$account][self::RECEIPT] ?? 0.0;
                $out = $moves[$date][$account][self::PAYMENT] ?? 0.0;
                $opening = $closing;
                $closing = $opening === null ? null : $opening + $in - $out;
                $model[$date][$account] = ['opening' => $opening, 'in' => $in, 'out' => $out, 'closing' => $closing];
            }
        }

        return $model;
    }

    private static function summarySheet(array $days, array $model, array $data): array
    {
        $entered = fn (mixed $value): ?float => $value === null || $value === '' ? null : (float) $value;
        $cells = ['A1' => self::text('الملخص اليومي — مصنف اصطناعي للتجربة فقط', self::HEADING),
            'A2' => self::text('يوم التقرير D: افتتاح كل حساب من إقفال D-1 للحساب والعملة نفسيهما، وحركات D، والإيرادات المؤرخة بـ D-1. لا تُجمع العملات.', self::NOTE)];
        $headings = ['A' => 'تاريخ التقرير (D)', 'B' => 'الافتتاح من إقفال', 'C' => 'تاريخ الإيرادات', 'L' => 'صافي ربح العمليات USD (D)'];
        foreach (self::CURRENCIES as $currency) {
            $headings[self::SUMMARY_COLUMNS['cash'][$currency]] = 'إقفال الكاش '.$currency;
            $headings[self::SUMMARY_COLUMNS['bank'][$currency]] = 'إقفال البنك والمحافظ '.$currency;
            $headings[self::SUMMARY_COLUMNS['revenue'][$currency]] = 'إيرادات D-1 '.$currency;
        }
        foreach ($headings as $column => $heading) {
            $cells[$column.'4'] = self::text($heading, self::HEADING);
        }
        $grid = "'".self::GRID."'!";
        $revenue = "'".self::REVENUE."'!";
        $carry = "'".self::CARRY."'!";
        $columns = self::gridColumns();
        foreach ($days as $index => $date) {
            $row = self::DAY_ROW + $index;
            $serial = self::serial($date);
            $cells['A'.$row] = ['v' => (string) $serial, 's' => self::DATE];
            $cells['B'.$row] = ['f' => 'A'.$row.'-1', 'v' => (string) ($serial - 1), 's' => self::DATE];
            $cells['C'.$row] = ['f' => 'A'.$row.'-1', 'v' => (string) ($serial - 1), 's' => self::DATE];
            foreach (['cash', 'bank'] as $kind) {
                foreach (self::CURRENCIES as $currency) {
                    $accounts = array_keys(array_filter(self::ACCOUNTS, fn (array $account): bool => $account[0] === $kind && $account[1] === $currency));
                    $references = array_map(fn (string $account): string => $grid.$columns[$account]['closing'].$row, $accounts);
                    $values = array_map(fn (string $account): ?float => $model[$date][$account]['closing'], $accounts);
                    $total = in_array(null, $values, true) ? null : array_sum($values);
                    $cells[self::SUMMARY_COLUMNS[$kind][$currency].$row] = self::formula(
                        'IF(OR('.implode(',', array_map(fn (string $reference): string => $reference.'=""', $references)).'),"",'.implode('+', $references).')', $total);
                }
            }
            $cells['L'.$row] = self::formula('IF(ISBLANK('.$revenue.'F'.$row.'),"",'.$revenue.'F'.$row.')', $entered($data['profit'][$date] ?? null));
            foreach (self::CURRENCIES as $offset => $currency) {
                $source = $index === 0 ? $carry.'C'.(self::CARRY_ROW + count(self::ACCOUNTS) + 2 + $offset) : $revenue.self::REVENUE_COLUMNS[$currency].($row - 1);
                $value = $index === 0 ? ($data['carry_revenue'][$currency] ?? null) : ($data['revenue'][$days[$index - 1]][$currency] ?? null);
                $cells[self::SUMMARY_COLUMNS['revenue'][$currency].$row] = self::formula('IF(ISBLANK('.$source.'),"",'.$source.')', $entered($value));
            }
        }

        return ['cells' => $cells, 'widths' => ['A' => 14, 'B' => 14, 'C' => 14, 'D:P' => 18], 'freeze' => true];
    }

    private static function gridSheet(array $days, array $model): array
    {
        $cells = ['A1' => self::text('الحسابات اليومية — صف لكل يوم، والمبالغ بعملة الحساب فقط', self::HEADING), 'A4' => self::text('التاريخ', self::HEADING)];
        $journal = "'".self::JOURNAL."'!";
        $carry = "'".self::CARRY."'!";
        $columns = self::gridColumns();
        foreach (array_keys(self::ACCOUNTS) as $position => $account) {
            [, $currency, $label] = self::ACCOUNTS[$account];
            $column = $columns[$account];
            $cells[$column['opening'].'2'] = self::text($label, self::HEADING);
            $cells[$column['opening'].'3'] = self::text($account.' · '.$currency, self::NOTE);
            foreach (['opening' => 'افتتاح', 'in' => 'مقبوضات', 'out' => 'مدفوعات', 'closing' => 'إقفال'] as $part => $heading) {
                $cells[$column[$part].'4'] = self::text($heading, self::HEADING);
            }
            foreach ($days as $index => $date) {
                $row = self::DAY_ROW + $index;
                $day = $model[$date][$account];
                $cells[$column['opening'].$row] = $index === 0
                    ? self::formula('IF(ISBLANK('.$carry.'C'.(self::CARRY_ROW + $position).'),"",'.$carry.'C'.(self::CARRY_ROW + $position).')', $day['opening'])
                    : self::formula($column['closing'].($row - 1), $day['opening']);
                foreach (['in' => self::RECEIPT, 'out' => self::PAYMENT] as $part => $type) {
                    $cells[$column[$part].$row] = self::formula('SUMIFS('.$journal.'$D:$D,'.$journal.'$A:$A,$A'.$row.','.$journal.'$B:$B,"'.$account.'",'.$journal.'$C:$C,"'.$type.'")', $day[$part]);
                }
                $cells[$column['closing'].$row] = self::formula('IF('.$column['opening'].$row.'="","",'.$column['opening'].$row.'+'.$column['in'].$row.'-'.$column['out'].$row.')', $day['closing']);
            }
        }
        foreach ($days as $index => $date) {
            $cells['A'.(self::DAY_ROW + $index)] = ['v' => (string) self::serial($date), 's' => self::DATE];
        }

        return ['cells' => $cells, 'widths' => ['A' => 14, 'B:BA' => 14], 'freeze' => true];
    }

    private static function journalSheet(array $movements): array
    {
        $cells = ['A1' => self::text('الحركات — كل قبض أو صرف بتاريخه وحسابه، وبعملة الحساب نفسها. الإيرادات ليست حركة صندوق وتُدخل في ورقتها.', self::NOTE)];
        foreach (['A' => 'التاريخ', 'B' => 'الحساب', 'C' => 'النوع ('.self::RECEIPT.' / '.self::PAYMENT.')', 'D' => 'المبلغ', 'E' => 'ملاحظة'] as $column => $heading) {
            $cells[$column.'2'] = self::text($heading, self::HEADING);
        }
        foreach (array_values($movements) as $index => $movement) {
            $row = 3 + $index;
            $cells['A'.$row] = ['v' => (string) self::serial($movement[0]), 's' => self::DATE];
            $cells['B'.$row] = self::text($movement[1]);
            $cells['C'.$row] = self::text($movement[2]);
            $cells['D'.$row] = ['v' => self::number((float) $movement[3]), 's' => self::INPUT];
            isset($movement[4]) && $cells['E'.$row] = self::text($movement[4]);
        }
        $accounts = "'".self::CARRY."'!\$A\$".self::CARRY_ROW.':$A$'.(self::CARRY_ROW + count(self::ACCOUNTS) - 1);

        return ['cells' => $cells, 'widths' => ['A' => 14, 'B' => 20, 'C' => 16, 'D' => 18, 'E' => 40], 'header' => 2,
            'validations' => ['C3:C20000' => '"'.self::RECEIPT.','.self::PAYMENT.'"', 'B3:B20000' => $accounts]];
    }

    private static function revenueSheet(array $days, array $data): array
    {
        $cells = ['A1' => self::text('الإيرادات تحت تاريخها وتظهر في ملخص اليوم التالي؛ صافي ربح العمليات مستقل عن الإيراد', self::HEADING),
            'A4' => self::text('التاريخ', self::HEADING), 'F4' => self::text('صافي ربح العمليات لهذا اليوم USD', self::HEADING)];
        foreach (self::CURRENCIES as $currency) {
            $cells[self::REVENUE_COLUMNS[$currency].'4'] = self::text('إيرادات بتاريخ هذا اليوم '.$currency, self::HEADING);
        }
        foreach ($days as $index => $date) {
            $row = self::DAY_ROW + $index;
            $cells['A'.$row] = ['v' => (string) self::serial($date), 's' => self::DATE];
            foreach (self::CURRENCIES as $currency) {
                ($data['revenue'][$date][$currency] ?? '') !== '' && $cells[self::REVENUE_COLUMNS[$currency].$row] = ['v' => self::number((float) $data['revenue'][$date][$currency]), 's' => self::INPUT];
            }
            ($data['profit'][$date] ?? '') !== '' && $cells['F'.$row] = ['v' => self::number((float) $data['profit'][$date]), 's' => self::INPUT];
        }

        return ['cells' => $cells, 'widths' => ['A' => 14, 'B:F' => 22], 'freeze' => true];
    }

    private static function carrySheet(array $data): array
    {
        $cells = ['A1' => self::text('الترحيل من السنة السابقة — إقفال 31 ديسمبر لكل حساب وعملة، وإيرادات 31 ديسمبر. الخانة الفارغة تبقى فارغة ولا تُعدّ صفراً.', self::NOTE)];
        foreach (['A' => 'الحساب', 'B' => 'العملة', 'C' => 'إقفال 31 ديسمبر السابق', 'D' => 'البيان'] as $column => $heading) {
            $cells[$column.'4'] = self::text($heading, self::HEADING);
        }
        $row = self::CARRY_ROW;
        foreach (self::ACCOUNTS as $account => [, $currency, $label]) {
            $cells['A'.$row] = self::text($account);
            $cells['B'.$row] = self::text($currency);
            $cells['C'.$row] = ($data['carry'][$account] ?? '') !== '' ? ['v' => self::number((float) $data['carry'][$account]), 's' => self::INPUT] : ['s' => self::INPUT];
            $cells['D'.$row++] = self::text($label);
        }
        $row++;
        $cells['A'.$row++] = self::text('إيرادات 31 ديسمبر السابق', self::HEADING);
        foreach (self::CURRENCIES as $currency) {
            $cells['A'.$row] = self::text('REVENUE_'.$currency);
            $cells['B'.$row] = self::text($currency);
            $cells['C'.$row++] = ($data['carry_revenue'][$currency] ?? '') !== '' ? ['v' => self::number((float) $data['carry_revenue'][$currency]), 's' => self::INPUT] : ['s' => self::INPUT];
        }

        return ['cells' => $cells, 'widths' => ['A' => 22, 'B' => 10, 'C' => 22, 'D' => 36], 'header' => 4];
    }

    /** Account => grid column letters of its opening, receipts, payments and closing. */
    private static function gridColumns(): array
    {
        $columns = [];
        foreach (array_keys(self::ACCOUNTS) as $position => $account) {
            $first = 2 + $position * 4;
            $columns[$account] = ['opening' => self::column($first), 'in' => self::column($first + 1), 'out' => self::column($first + 2), 'closing' => self::column($first + 3)];
        }

        return $columns;
    }

    /** A formula cell with the stored result of $value: a number, or empty text for null. */
    private static function formula(string $formula, ?float $value): array
    {
        return $value === null ? ['f' => $formula, 't' => 'str', 'v' => '', 's' => self::AMOUNT] : ['f' => $formula, 'v' => self::number($value), 's' => self::AMOUNT];
    }

    private static function text(string $text, int $style = 0): array
    {
        return ['t' => 'inlineStr', 'is' => $text, 's' => $style];
    }

    private static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }

    /** The 1900-system serial of a date. */
    private static function serial(string $date): int
    {
        return (int) (new DateTimeImmutable('1899-12-30', new DateTimeZone('UTC')))->diff(new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('%a');
    }

    private static function column(int $number): string
    {
        $letters = '';
        while ($number > 0) {
            $remainder = ($number - 1) % 26;
            $letters = chr(65 + $remainder).$letters;
            $number = intdiv($number - 1, 26);
        }

        return $letters;
    }

    private static function package(array $sheets, array $names, bool $fullCalcOnLoad): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fan-xlsx-');
        $zip = new ZipArchive;
        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The sample workbook could not be created.');
        }
        $overrides = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $list = '';
        $relations = '';
        $number = 0;
        foreach ($sheets as $name => $sheet) {
            $number++;
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$number.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $list .= '<sheet name="'.self::xml($name).'" sheetId="'.$number.'" r:id="rId'.$number.'"/>';
            $relations .= '<Relationship Id="rId'.$number.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$number.'.xml"/>';
            $zip->addFromString('xl/worksheets/sheet'.$number.'.xml', self::sheet($sheet, $number === 1));
        }
        $relations .= '<Relationship Id="rId'.($number + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        $defined = '';
        foreach ($names as $name => $reference) {
            $defined .= '<definedName name="'.$name.'">'.self::xml($reference).'</definedName>';
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'.$overrides.'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<workbookPr/><bookViews><workbookView activeTab="0"/></bookViews><sheets>'.$list.'</sheets><definedNames>'.$defined.'</definedNames>'
            .'<calcPr calcId="191029"'.($fullCalcOnLoad ? ' fullCalcOnLoad="1"' : '').'/></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relations.'</Relationships>');
        $zip->addFromString('xl/styles.xml', self::styles());
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    private static function sheet(array $sheet, bool $selected): string
    {
        $rows = [];
        foreach ($sheet['cells'] as $reference => $cell) {
            preg_match('/\A([A-Z]+)([0-9]+)\z/', $reference, $match);
            $attributes = ' r="'.$reference.'"'.(isset($cell['s']) && $cell['s'] !== 0 ? ' s="'.$cell['s'].'"' : '').(isset($cell['t']) ? ' t="'.$cell['t'].'"' : '');
            $body = isset($cell['is']) ? '<is><t xml:space="preserve">'.self::xml($cell['is']).'</t></is>'
                : (isset($cell['f']) ? '<f>'.self::xml($cell['f']).'</f>' : '').(isset($cell['v']) ? '<v>'.self::xml($cell['v']).'</v>' : '');
            $rows[(int) $match[2]][self::index($match[1])] = '<c'.$attributes.'>'.$body.'</c>';
        }
        ksort($rows);
        $data = '';
        foreach ($rows as $number => $row) {
            ksort($row);
            $data .= '<row r="'.$number.'">'.implode('', $row).'</row>';
        }
        $header = $sheet['header'] ?? ($sheet['freeze'] ?? false ? self::DAY_ROW - 1 : 0);
        $pane = $header > 0 ? '<pane xSplit="1" ySplit="'.$header.'" topLeftCell="B'.($header + 1).'" activePane="bottomRight" state="frozen"/>' : '';
        $cols = '';
        foreach ($sheet['widths'] ?? [] as $range => $width) {
            [$from, $to] = array_pad(explode(':', $range), 2, null);
            $cols .= '<col min="'.self::index($from).'" max="'.self::index($to ?? $from).'" width="'.$width.'" customWidth="1"/>';
        }
        $validations = '';
        foreach ($sheet['validations'] ?? [] as $range => $list) {
            $validations .= '<dataValidation type="list" allowBlank="1" showErrorMessage="1" sqref="'.$range.'"><formula1>'.self::xml($list).'</formula1></dataValidation>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheetViews><sheetView rightToLeft="1" workbookViewId="0"'.($selected ? ' tabSelected="1"' : '').'>'.$pane.'</sheetView></sheetViews>'
            .($cols === '' ? '' : '<cols>'.$cols.'</cols>').'<sheetData>'.$data.'</sheetData>'
            .($validations === '' ? '' : '<dataValidations count="'.count($sheet['validations']).'">'.$validations.'</dataValidations>').'</worksheet>';
    }

    private static function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy-mm-dd"/></numFmts>'
            .'<fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><i/><sz val="10"/><color rgb="FF5B6475"/><name val="Calibri"/></font></fonts>'
            .'<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFFF8E1"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFE8EEF7"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="6"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="0" fontId="1" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>'
            .'<xf numFmtId="4" fontId="0" fillId="2" borderId="0" xfId="0" applyNumberFormat="1" applyFill="1"/>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    private static function index(string $column): int
    {
        $number = 0;
        foreach (str_split($column) as $letter) {
            $number = $number * 26 + ord($letter) - 64;
        }

        return $number;
    }

    private static function xml(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
