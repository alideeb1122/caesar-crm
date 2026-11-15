<?php

namespace App\Reservations;

/**
 * S18-RES-REPORTS B: the report's columns and cell values in one locale, shared by the PDF and CSV exports so both show what
 * the page shows. Pure: no database, no markup, no escaping. A cell value is text, or NULL where the page shows "—"; amounts
 * stay the DECIMAL text read from the database, never a float.
 */
final class ReservationReportTable
{
    public const TICKET_MONEY = ['sale', 'cost', 'refund_to', 'refund_from', 'result'];

    public const GROUND_MONEY = ['sale', 'cost', 'result'];

    public const TICKET_TOTALS = ['records', 'ordinary', 'refunds', 'corrected', 'sale', 'cost', 'profit', 'refund_to', 'refund_from', 'refund_result'];

    public const GROUND_TOTALS = ['records', 'sale', 'cost', 'result'];

    public function __construct(public readonly string $locale, public readonly bool $withDepartment) {}

    public function t(string $key, array $replace = []): string
    {
        return __($key, $replace, $this->locale);
    }

    public function name(?string $ar, ?string $en): ?string
    {
        return ($this->locale === 'en' ? ($en ?: $ar) : ($ar ?: $en)) ?: null;
    }

    /** @return list<string> the ticket columns; the PDF shows the correction in one cell, the CSV in three. */
    public function ticketColumns(bool $csv): array
    {
        return ['reference', 'created_at', 'travel_at', 'operation', ...($this->withDepartment ? ['department'] : []), 'creator', 'customer', 'passenger', 'pnr',
            'supplier', 'currency', ...self::TICKET_MONEY, ...($csv ? ['corrected', 'corrections', 'corrected_at'] : ['correction'])];
    }

    /** @return list<string> */
    public function groundColumns(): array
    {
        return ['reference', 'created_at', 'travel_at', ...($this->withDepartment ? ['department'] : []), 'creator', 'customer', 'passenger', 'route', 'supplier',
            'currency', ...self::GROUND_MONEY];
    }

    public function heading(string $column): string
    {
        return $this->t('reservation_report.columns.'.$column);
    }

    /** @return array<string, ?string> every ticket column of ticketColumns(true) and (false). Refunds have no sale/cost, ordinary tickets no refund. */
    public function ticket(object $row): array
    {
        $refund = in_array($row->operation_type, TicketInput::REFUND_OPERATIONS, true);
        $corrections = (int) $row->corrections;

        return $this->common($row, $row->flight_at_utc) + [
            'operation' => $this->t('reservation_ticket.operations.'.$row->operation_type),
            'pnr' => $row->pnr,
            'sale' => $refund ? null : $row->total_sale_amount,
            'cost' => $refund ? null : $row->total_cost_amount,
            'refund_to' => $refund ? $row->refund_to_customer : null,
            'refund_from' => $refund ? $row->refund_from_supplier : null,
            'result' => $row->result_amount,
            'correction' => $corrections > 0 ? $this->t('reservation_report.corrected').' · '
                .$this->t('reservation_report.corrected_at', ['at' => ReservationReport::local($row->corrected_at), 'count' => $corrections]) : null,
            'corrected' => $corrections > 0 ? $this->t('reservation_report.corrected') : null,
            'corrections' => (string) $corrections,
            'corrected_at' => $corrections > 0 ? ReservationReport::local($row->corrected_at) : null,
        ];
    }

    /** @return array<string, ?string> */
    public function ground(object $row): array
    {
        return $this->common($row, $row->trip_at_utc) + [
            'route' => $this->t('reservation_report.route', ['from' => $row->origin_location, 'to' => $row->destination_location]),
            'sale' => $row->total_sale_amount,
            'cost' => $row->total_cost_amount,
            'result' => $row->result_amount,
        ];
    }

    /** The scope, period and applied filters of an export, as label/value pairs. */
    public function facts(array $export, array $filters): array
    {
        $scope = $export['scope'];
        $applied = [];
        if ($filters['q'] !== '') {
            $applied[] = $this->t('reservation_report.q').': '.$filters['q'];
        }
        if ($filters['currency'] !== '') {
            $applied[] = $this->t('reservation_report.currency').': '.$filters['currency'];
        }
        if ($filters['operation'] !== '') {
            $applied[] = $this->t('reservation_report.operation').': '.$this->t('reservation_ticket.operations.'.$filters['operation']);
        }
        if ($filters['creator'] !== '') {
            // The name comes only from the reader's scoped employee list; an ID outside it is shown as the ID and matches no row.
            $creator = $export['creators']->firstWhere('id', (int) $filters['creator']);
            $applied[] = $this->t('reservation_report.creator').': '.($creator === null ? '#'.$filters['creator'] : ($this->name($creator->display_name_ar, $creator->display_name_en) ?? '#'.$creator->id));
        }
        if ($filters['payment'] !== '') {
            $applied[] = $this->t('reservation_report.payment').': '.$this->t('reservation_report.payments.'.$filters['payment']);
        }
        if ($filters['finance'] !== '') {
            $applied[] = $this->t('reservation_report.finance').': '.$this->t('reservation_report.finance_states.'.$filters['finance']);
        }

        return [
            [$this->t('reservation_report.scope'), $scope === null ? $this->t('reservation_report.all_departments') : ($this->name($scope->name_ar, $scope->name_en) ?? '#'.$scope->id)],
            [$this->t('reservation_report.period_label'), $this->t('reservation_report.period', ['from' => $export['period']['from'], 'to' => $export['period']['to']])],
            [$this->t('reservation_report.filters'), $applied === [] ? $this->t('reservation_report.none') : implode(' · ', $applied)],
            [$this->t('reservation_report.generated_at'), ReservationReport::local(gmdate('Y-m-d H:i:s'))],
        ];
    }

    /** An employee breakdown row's name; the ID only when the user has no display name. */
    public function creator(array $row): string
    {
        return $this->name($row['creator_ar'], $row['creator_en']) ?? '#'.$row['creator_id'];
    }

    /** Every matching record of a section: the sum of its per-currency counts, which cover the whole selection. */
    public static function matched(array $totals): int
    {
        return array_sum(array_column($totals, 'records'));
    }

    /** A download name built only from the validated period. */
    public static function filename(string $section, array $period, string $extension): string
    {
        return 'reservation-report-'.$section.'-'.$period['from'].'-'.$period['to'].'.'.$extension;
    }

    private function common(object $row, ?string $travelAt): array
    {
        $customer = $row->customer_type === 'agent_representative'
            ? trim($row->agent_rep_name.($row->customer_name !== null ? ' / '.$row->customer_name : '')) : (string) $row->customer_name;

        return [
            'reference' => $row->public_id,
            'created_at' => ReservationReport::local($row->created_at),
            'travel_at' => $travelAt === null ? null : ReservationReport::local($travelAt),
            'department' => $this->name($row->department_ar, $row->department_en),
            'creator' => $this->name($row->creator_ar, $row->creator_en),
            'customer' => $customer === '' ? null : $customer,
            'passenger' => $row->passenger_name,
            'supplier' => $row->supplier_name_snapshot,
            'currency' => $row->currency,
        ];
    }
}
