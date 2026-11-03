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
        return $this->t($kind === 'daily' ? 'attendance_reports.daily_title' : 'attendance_reports.month_title');
    }

    /** @return list<array{string, string}> the identity, period, scope and read facts of the file */
    public function facts(array $meta): array
    {
        $role = $meta['reader'];
        $department = $meta['scope_department'] === null ? '#'.$meta['department_id'] : $this->department($meta['scope_department'], $meta['department_id']);
        $facts = [[$this->t('attendance_exports.company'), $this->t('caesar_ui.brand')], [$this->t('attendance_exports.report'), $this->title($meta['kind'])]];
        if ($meta['kind'] === 'daily') {
            $facts[] = [$this->t('attendance_ui.columns.work_date'), $meta['work_date']];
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
        return $this->t($kind === 'daily' ? 'attendance_reports.daily_unknown_note' : 'attendance_reports.unknown_note');
    }

    public function empty(string $kind): string
    {
        return $this->t($kind === 'daily' ? 'attendance_reports.daily_empty' : 'attendance_reports.future_month');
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
