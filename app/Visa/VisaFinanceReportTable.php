<?php

namespace App\Visa;

use DateTimeImmutable;
use DateTimeZone;

/**
 * VR2-B: the report screen's columns, cells and facts in one locale, shared by the PDF and XLSX exports so both show the
 * same lines as the page. Pure: no database, no markup. A cell is ['text', string] or ['money', ?string]; a money value is
 * DECIMAL text, NULL (no refund) or VisaFinanceReportLedger::UNKNOWN (never zero).
 */
final class VisaFinanceReportTable
{
    public const MONEY = ['sale', 'cost', 'result', 'refund_to', 'refund_from', 'refund_result'];

    public function __construct(public readonly string $locale, private readonly bool $withDepartment) {}

    public function t(string $key, array $replace = []): string
    {
        return __($key, $replace, $this->locale);
    }

    public function name(?string $ar, ?string $en): ?string
    {
        return ($this->locale === 'en' ? ($en ?: $ar) : ($ar ?: $en)) ?: null;
    }

    /** @return list<string> */
    public function headings(): array
    {
        $columns = ['at', 'reference', 'kind', ...($this->withDepartment ? ['department'] : []), 'country', 'type', 'supplier', 'payment', 'status', ...self::MONEY];

        return array_map(fn (string $column): string => $this->t('visa_finance_report.columns.'.$column), $columns);
    }

    /**
     * A line's event (kind · part) and its references to the original and previous approvals ('' for a first approval).
     * cells() joins both into the screen's one event column; the XLSX keeps them as two filterable columns.
     *
     * @return array{0: string, 1: string}
     */
    public function event(array $line): array
    {
        $references = [];
        if ($line['original'] !== null) {
            $references[] = $this->t('visa_finance_report.original_ref', ['at' => VisaFinanceReport::local($line['original']['at']), 'id' => $line['original']['id']]);
            if ($line['previous']['id'] !== $line['original']['id']) {
                $references[] = $this->t('visa_finance_report.previous_ref', ['at' => VisaFinanceReport::local($line['previous']['at']), 'id' => $line['previous']['id']]);
            }
        }

        return [$this->t('visa_finance_report.kinds.'.$line['kind']).' · '.$this->t('visa_finance_report.parts.'.$line['part']), implode(' · ', $references)];
    }

    /** @return list<array{0: string, 1: ?string}> */
    public function cells(array $line): array
    {
        $record = $line['record'];
        $none = $this->t('visa_finance_report.none');
        $cells = [
            ['text', VisaFinanceReport::local($line['at'])], ['text', $line['public_id']], ['text', implode(' · ', array_filter($this->event($line), fn (string $part): bool => $part !== ''))],
            ...($this->withDepartment ? [['text', $this->name($record->department_ar, $record->department_en) ?? $none]] : []),
            ['text', $this->name($record->country_ar, $record->country_en) ?? $none],
            ['text', $this->name($record->visa_type_ar, $record->visa_type_en) ?? $this->name($record->service_ar, $record->service_en) ?? $this->t('visa_finance_report.other_mode')],
            ['text', $this->name($record->supplier_ar, $record->supplier_en) ?? $record->custom_supplier ?: $none],
            ['text', $this->t('visa_finance_report.payments.'.$line['payment'])], ['text', $this->t('visa_finance_report.statuses.'.$line['status'])],
        ];
        foreach (self::MONEY as $field) {
            $cells[] = ['money', $line[$field]];
        }

        return $cells;
    }

    /** A money value as the screen shows it. */
    public function money(?string $value): string
    {
        return match ($value) {
            VisaFinanceReportLedger::UNKNOWN => $this->t('visa_finance_report.unknown'),
            null => $this->t('visa_finance_report.none'),
            default => $value,
        };
    }

    /** One currency's total as screen text, with the unknown count beside a refund sum. */
    public function total(array $total, string $field): string
    {
        $text = $this->money($total[$field]);
        $unknown = $total['unknown'][$field] ?? 0;

        return $unknown > 0 ? $text.' ('.$this->t('visa_finance_report.unknown_count', ['count' => $unknown]).')' : $text;
    }

    /**
     * The export's facts: company, report, period, reader scope, applied filters and the Damascus generation time.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function facts(array $export, array $filters, string $reader): array
    {
        $scope = match (true) {
            $export['scope'] !== null => $this->name($export['scope']->name_ar, $export['scope']->name_en) ?? '',
            $reader === 'owner' && $filters['department'] === '' => $this->t('visa_finance_report.whole_company'),
            default => $this->t('visa_finance_report.unknown_department'),
        };
        $facts = [
            [$this->t('visa_finance_report.company'), $this->t('caesar_ui.brand')],
            [$this->t('visa_finance_report.report'), $this->t('visa_finance_report.title')],
            [$this->t('visa_finance_report.period_label'), $export['period']['from'].' — '.$export['period']['to']],
            [$this->t('visa_finance_report.scope'), $scope],
        ];
        foreach (['q' => null, 'currency' => null, 'payment' => 'payments', 'kind' => 'kinds'] as $key => $labels) {
            if ($filters[$key] !== '') {
                $facts[] = [$this->t('visa_finance_report.'.$key), $labels === null ? $filters[$key] : $this->t('visa_finance_report.'.$labels.'.'.$filters[$key])];
            }
        }
        $facts[] = [$this->t('visa_finance_report.lines'), (string) count($export['lines'])];
        $facts[] = [$this->t('visa_finance_report.generated'), (new DateTimeImmutable('now', new DateTimeZone(VisaFinanceReport::TIMEZONE)))->format('Y-m-d H:i')];

        return $facts;
    }

    /** Notes printed under the facts: recognition rule, Damascus time and currency separation. */
    public function notes(): string
    {
        return $this->t('visa_finance_report.source_note').' '.$this->t('visa_finance_report.time_note').' '.$this->t('visa_finance_report.totals_note');
    }

    /** A download name built only from validated dates, never from user text. */
    public static function filename(array $period, string $extension): string
    {
        return 'visa-finance-report-'.$period['from'].'-'.$period['to'].'.'.$extension;
    }
}
