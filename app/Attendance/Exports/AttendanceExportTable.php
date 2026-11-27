<?php

namespace App\Attendance\Exports;

use App\Attendance\WorkDate;
use App\Http\Controllers\AttendanceController;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * What both export files show for one snapshot, in one locale: the daily and month screens' columns, translation keys and
 * conventions (resources/views/attendance/{report,month}.blade.php), as typed cells. Nothing is recalculated: every figure is
 * a snapshot field, and the first-in/last-out and department cells follow the daily screen's own display rule. Cells:
 * ['text', string], ['count', int], ['duration', ?int seconds] (null is undetermined, never zero), ['time', ?string UTC,
 * fallback text] shown as Damascus wall time, ['date', 'Y-m-d'].
 */
final class AttendanceExportTable
{
    /** The day statuses of AttendanceReads, in the month summary's order. */
    private const STATUSES = ['complete', 'deficit', 'no_registration', 'pending', 'exempt', 'partial_view', 'no_visible_record'];

    public function __construct(private readonly string $locale)
    {
        if (! in_array($locale, ['ar', 'en'], true)) {
            throw new InvalidArgumentException('An attendance export is Arabic or English.');
        }
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function title(string $kind): string
    {
        return $this->t(match ($kind) {
            'daily' => 'attendance_reports.daily_title', 'workbook' => 'attendance_exports.workbook.title', default => 'attendance_reports.month_title',
        });
    }

    /** @return list<array{string, string}> the identity, period, scope and read facts of the file */
    public function facts(array $meta): array
    {
        $role = $meta['reader'];
        $department = $meta['scope_department'] === null ? '#'.$meta['department_id'] : $this->department($meta['scope_department'], $meta['department_id']);
        $facts = [[$this->t('attendance_exports.company'), $this->t('caesar_ui.brand')], [$this->t('attendance_exports.report'), $this->title($meta['kind'])]];
        if ($meta['kind'] === 'daily') {
            $facts[] = [$this->t('attendance_ui.columns.work_date'), $meta['work_date']];
        } elseif ($meta['kind'] === 'workbook') {
            $facts[] = [$this->t('attendance_exports.period'), $this->t('attendance_exports.workbook.period_value', ['start' => $meta['start'], 'end' => $meta['end']])
                .($meta['through_work_date'] === null || $meta['through_work_date'] === $meta['end'] ? ''
                    : ' · '.$this->t('attendance_reports.through', ['date' => $meta['through_work_date']]))];
        } else {
            $facts[] = [$this->t('attendance_reports.month'), $meta['month'].($meta['summary']['through_work_date'] === null ? ''
                : ' · '.$this->t('attendance_reports.through', ['date' => $meta['summary']['through_work_date']]))];
            $facts[] = [$this->t('attendance_ui.columns.person'), $this->person($meta['names']['user'])];
        }
        $facts[] = [$this->t('attendance_exports.scope'), $this->t('attendance_exports.scopes.'.$role, ['department' => $department])];
        $facts[] = [$this->t('attendance_exports.exported_by'), $this->person($meta['exported_by']).' · '.$this->t('attendance_exports.readers.'.$role)];
        $facts[] = [$this->t('attendance_exports.read_at'), $this->local($meta['read_at_utc'], 'Y-m-d H:i:s')];
        $facts[] = [$this->t('attendance_exports.rows'), (string) $meta['rows']];

        return $facts;
    }

    /** @return list<string> */
    public function headings(string $kind): array
    {
        return array_map(fn (string $key): string => $this->t($key), $kind === 'daily' ? [
            'attendance_ui.columns.person', 'attendance_ui.columns.department', 'attendance_reports.first_in', 'attendance_reports.last_out',
            'attendance_reports.sessions', 'attendance_ui.regular_total', 'attendance_ui.required', 'attendance_ui.deficit',
            'attendance_ui.overtime_total', 'attendance_ui.columns.status',
        ] : [
            'attendance_ui.columns.work_date', 'attendance_ui.columns.status', 'attendance_ui.regular_total', 'attendance_ui.deficit',
            'attendance_ui.overtime_total', 'attendance_reports.sessions',
        ]);
    }

    /** @return list<array> the cells of one snapshot row, in heading order */
    public function cells(string $kind, array $row): array
    {
        if ($kind === 'monthly') {
            return [['date', $row['work_date']], ['text', $this->t('attendance_reports.statuses.'.$row['status'])], ['duration', $row['regular_seconds']],
                ['duration', $row['regular_deficit_seconds']], ['duration', $row['overtime_seconds']], ['count', $row['sessions']]];
        }
        ['day' => $day, 'names' => $names] = $row;
        $counted = array_values(array_filter($day['sessions'], fn (array $session): bool => $session['status'] !== 'voided'));
        $firstIn = $counted === [] ? null : min(array_column($counted, 'opened_at_utc'));
        $stillOpen = array_filter($counted, fn (array $session): bool => $session['closed_at_utc'] === null || $session['status'] === 'pending_review') !== [];
        $lastOut = $counted === [] || $stillOpen ? null : max(array_column($counted, 'closed_at_utc'));
        $departments = $day['proven_department_id'] !== null ? [$day['proven_department_id']] : array_values(array_unique(array_column($day['sessions'], 'department_id')));
        $status = $this->t('attendance_reports.statuses.'.$day['status']);
        if (array_filter(array_column($day['sessions'], 'adjusted')) !== []) {
            $status .= ' · '.$this->t('attendance_reports.adjusted');
        }
        if (array_filter(array_column($day['sessions'], 'auto_closed')) !== []) {
            $status .= ' · '.$this->t('attendance_reports.auto_closed');
        }

        return [
            ['text', $this->person($names['user'])],
            ['text', implode('، ', array_map(fn (int $id): string => $this->department($names['departments'][$id] ?? null, $id), $departments))],
            ['time', $firstIn, '—'], ['time', $lastOut, $counted === [] ? '—' : $this->t('attendance_reports.still_open')],
            ['count', count($day['sessions'])], ['duration', $day['regular_seconds']], ['duration', $day['required_regular_seconds']],
            ['duration', $day['regular_deficit_seconds']], ['duration', $day['overtime_seconds']], ['text', $status],
        ];
    }

    /** @return list<array{string, array}> the month screen's summary, label and cell */
    public function summary(array $meta): array
    {
        $month = $meta['summary'];
        $items = [];
        foreach ($month['days_by_status'] as $status => $count) {
            $items[] = [$this->t('attendance_reports.statuses.'.$status), ['count', $count]];
        }

        return [...$items,
            [$this->t('attendance_reports.coverage'), ['text', $this->t('attendance_reports.coverage_value',
                ['known' => $month['known_days'], 'closed' => $month['closed_days'], 'unknown' => $month['unknown_days']])]],
            [$this->t('attendance_reports.required_days'), ['count', $month['required_days']]],
            [$this->t('attendance_reports.not_recorded_days'), ['count', $month['not_recorded_days']]],
            [$this->t('attendance_ui.regular_total'), ['duration', $month['regular_seconds']]],
            [$this->t('attendance_reports.required_known'), ['duration', $month['known_required_regular_seconds']]],
            [$this->t('attendance_reports.deficit_known'), ['duration', $month['known_regular_deficit_seconds']]],
            [$this->t('attendance_reports.required_total'), ['duration', $month['required_regular_seconds']]],
            [$this->t('attendance_reports.deficit_total'), ['duration', $month['regular_deficit_seconds']]],
            [$this->t('attendance_ui.overtime_total'), ['duration', $month['overtime_seconds']]],
            [$this->t('attendance_reports.adjusted'), ['count', $month['adjusted_sessions']]],
            [$this->t('attendance_reports.auto_closed'), ['count', $month['auto_closed_sessions']]],
        ];
    }

    public function note(string $kind): string
    {
        return $kind === 'workbook' ? $this->t('attendance_reports.daily_unknown_note').' '.$this->t('attendance_reports.unknown_note')
            : $this->t($kind === 'daily' ? 'attendance_reports.daily_unknown_note' : 'attendance_reports.unknown_note');
    }

    public function empty(string $kind): string
    {
        return $this->t(match ($kind) {
            'daily' => 'attendance_reports.daily_empty', 'workbook' => 'attendance_exports.workbook.empty', default => 'attendance_reports.future_month',
        });
    }

    /**
     * HR-ATT-WORKBOOK: the department tab of one employee-day: the department proven for the empty day, else the department of
     * its first session (the read orders sessions by effective start), else 0 when the row shows none.
     */
    public function workbookDepartment(array $day): int
    {
        return $day['proven_department_id'] ?? ($day['sessions'] === [] ? 0 : (int) $day['sessions'][0]['department_id']);
    }

    /** A department tab's columns: the work date, then the daily report's columns. @return list<string> */
    public function workbookHeadings(): array
    {
        return [$this->t('attendance_ui.columns.work_date'), ...$this->headings('daily')];
    }

    /** @return list<array> one employee-day row of a department tab, in workbookHeadings() order */
    public function workbookCells(array $row): array
    {
        return [['date', $row['day']['work_date']], ...$this->cells('daily', $row)];
    }

    /**
     * The totals of some employee-days, by the month read's rules (AttendanceReads::monthly): recorded hours always add up;
     * requirement and shortfall count closed days only, the settled subtotals add the closed days whose obligation is known
     * and final, and the complete totals stay null (undetermined) while any closed day is not settled; never zero for unknown.
     *
     * @param  list<array>  $days  day reads
     * @return array{days: int, sessions: int, regular_seconds: int, overtime_seconds: int, adjusted_sessions: int, auto_closed_sessions: int,
     *     closed_days: int, unsettled_days: int, known_required_regular_seconds: int, known_regular_deficit_seconds: int,
     *     required_regular_seconds: ?int, regular_deficit_seconds: ?int, days_by_status: array<string, int>}
     */
    public function tally(array $days): array
    {
        $totals = ['days' => 0, 'sessions' => 0, 'regular_seconds' => 0, 'overtime_seconds' => 0, 'adjusted_sessions' => 0, 'auto_closed_sessions' => 0,
            'closed_days' => 0, 'unsettled_days' => 0, 'known_required_regular_seconds' => 0, 'known_regular_deficit_seconds' => 0,
            'days_by_status' => array_fill_keys(self::STATUSES, 0)];
        foreach ($days as $day) {
            $totals['days']++;
            $totals['days_by_status'][$day['status']]++;
            $totals['sessions'] += count($day['sessions']);
            $totals['regular_seconds'] += $day['regular_seconds'];
            $totals['overtime_seconds'] += $day['overtime_seconds'];
            $totals['adjusted_sessions'] += count(array_filter(array_column($day['sessions'], 'adjusted')));
            $totals['auto_closed_sessions'] += count(array_filter(array_column($day['sessions'], 'auto_closed')));
            if ($day['day_closed']) {
                $settled = $day['requirement_known'] && $day['regular_deficit_seconds'] !== null;
                $totals['closed_days']++;
                $totals['unsettled_days'] += (int) ! $settled;
                $totals['known_required_regular_seconds'] += $settled ? $day['required_regular_seconds'] : 0;
                $totals['known_regular_deficit_seconds'] += $settled ? $day['regular_deficit_seconds'] : 0;
            }
        }
        $complete = $totals['unsettled_days'] === 0;

        return $totals + ['required_regular_seconds' => $complete ? $totals['known_required_regular_seconds'] : null,
            'regular_deficit_seconds' => $complete ? $totals['known_regular_deficit_seconds'] : null];
    }

    /** One person's totals row of a department tab, under the same columns as its days. @return list<array> */
    public function workbookTotalCells(?array $user, array $totals): array
    {
        $statuses = [];
        foreach ($totals['days_by_status'] as $status => $count) {
            if ($count > 0) {
                $statuses[] = $this->t('attendance_reports.statuses.'.$status).' '.$count;
            }
        }

        return [['text', $this->t('attendance_exports.workbook.person_total', ['days' => $totals['days']])], ['text', $this->person($user)], ['text', ''],
            ['text', ''], ['text', ''], ['count', $totals['sessions']], ['duration', $totals['regular_seconds']], ['duration', $totals['required_regular_seconds']],
            ['duration', $totals['regular_deficit_seconds']], ['duration', $totals['overtime_seconds']], ['text', implode(' · ', $statuses)]];
    }

    /** The summary sheet's department table columns. @return list<string> */
    public function workbookSummaryHeadings(): array
    {
        return [
            $this->t('attendance_ui.columns.department'), $this->t('attendance_exports.workbook.sheet'), $this->t('attendance_exports.workbook.people'),
            $this->t('attendance_exports.workbook.days'), $this->t('attendance_ui.regular_total'), $this->t('attendance_ui.overtime_total'),
            $this->t('attendance_reports.required_known'), $this->t('attendance_reports.deficit_known'), $this->t('attendance_exports.workbook.unsettled'),
            ...array_map(fn (string $status): string => $this->t('attendance_reports.statuses.'.$status), self::STATUSES),
            $this->t('attendance_reports.adjusted'), $this->t('attendance_reports.auto_closed'),
        ];
    }

    /** One line of the summary's department table. @return list<array> */
    public function workbookSummaryCells(string $department, string $sheet, int $people, array $totals): array
    {
        return [['text', $department], ['text', $sheet], ['count', $people], ['count', $totals['days']], ['duration', $totals['regular_seconds']],
            ['duration', $totals['overtime_seconds']], ['duration', $totals['known_required_regular_seconds']], ['duration', $totals['known_regular_deficit_seconds']],
            ['count', $totals['unsettled_days']], ...array_map(fn (string $status): array => ['count', $totals['days_by_status'][$status]], self::STATUSES),
            ['count', $totals['adjusted_sessions']], ['count', $totals['auto_closed_sessions']]];
    }

    /** A department tab's display name before it is made a safe sheet name; 0 is the rows that show no department. */
    public function workbookDepartmentLabel(int $id, ?array $department): string
    {
        return $id === 0 ? $this->t('attendance_exports.workbook.no_department') : $this->department($department, $id);
    }

    /** A cell as the screens print it. */
    public function text(array $cell): string
    {
        return match ($cell[0]) {
            'text', 'date' => $cell[1],
            'count' => (string) $cell[1],
            'duration' => $cell[1] === null ? $this->undetermined() : $this->t('attendance_ui.duration',
                ['hours' => intdiv($cell[1], 3600), 'minutes' => sprintf('%02d', intdiv($cell[1] % 3600, 60))]),
            'time' => $cell[1] === null ? $cell[2] : $this->local($cell[1], 'Y-m-d H:i'),
        };
    }

    public function undetermined(): string
    {
        return $this->t('attendance_ui.undetermined');
    }

    /** A UTC instant as Damascus wall time. */
    public function instant(string $utc): DateTimeImmutable
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(WorkDate::TIMEZONE));
    }

    public function t(string $key, array $replace = []): string
    {
        return __($key, $replace, $this->locale);
    }

    private function local(string $utc, string $format): string
    {
        return $this->instant($utc)->format($format);
    }

    private function person(?array $user): string
    {
        return $user === null ? $this->t('attendance_ui.unknown') : AttendanceController::label((object) $user, $this->locale);
    }

    /** The daily screen's department label: the localized name, else the code, else the identifier. */
    private function department(?array $department, int $id): string
    {
        return $department === null ? '#'.$id : (($this->locale === 'ar' ? $department['name_ar'] : $department['name_en']) ?: $department['code']);
    }
}
