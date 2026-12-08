<?php

namespace App\DepartmentReports;

use App\Attendance\AttendanceToday;
use App\Reservations\TicketInput;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * DEPARTMENT-DAILY-REPORTS "today's numbers from the system": read on the server for the writer's own department only and
 * frozen into the report when it is sent; nothing numeric is ever taken from the request. Only departments with a real
 * source have numbers, each with one stated date meaning, and no figure is invented for anyone else:
 *
 * - VISA: requests created on the report date, and requests whose status became "issued" on it (visa_state_transitions),
 *   counted apart; a request created and issued the same day is in both. Damascus civil day [00:00, 00:00) (D-044).
 * - RESERVATIONS: air tickets per operation and ground transport orders created on the report date, same civil day.
 * - HR: the company attendance snapshot HR already uses (AttendanceToday), in its own D-118 work date (06:00 boundary); the
 *   shifts still open from an earlier work date are counted and listed apart, never as today's.
 * - Any other department: no provider; the report is its narrative alone.
 *
 * A source that cannot be read is stored as unavailable, never as zero. Detail rows carry references, times, operation codes
 * and staff names only: no customer name, phone, passport, PNR or amount.
 */
final class DepartmentReportFacts
{
    public const TIMEZONE = 'Asia/Damascus';

    /** Detail rows kept per table at most; the counts are always complete and the table is marked truncated. */
    public const MAX_ROWS = 500;

    public const PROVIDERS = ['VISA' => 'visa', 'RESERVATIONS' => 'reservations', 'HR' => 'hr'];

    /** The columns of each detail table, in order; every value is a reference, time, code or staff name. */
    private const COLUMNS = [
        'visa_created' => ['reference', 'time', 'destination', 'status_now', 'employee'],
        'visa_issued' => ['reference', 'issued_at', 'destination', 'employee'],
        'tickets' => ['reference', 'operation', 'time', 'employee'],
        'ground' => ['reference', 'time', 'employee'],
        'hr_today' => ['code', 'name', 'department', 'type', 'start', 'end', 'state'],
        'hr_earlier' => ['code', 'name', 'department', 'type', 'start', 'work_date', 'note'],
    ];

    /** The Damascus civil date of a stored UTC instant. */
    public static function reportDate(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d');
    }

    public static function provider(string $departmentCode): ?string
    {
        return self::PROVIDERS[$departmentCode] ?? null;
    }

    /**
     * Visa or reservations facts of $departmentId on $date, read in the caller's authorized transaction.
     *
     * @return array{provider: string, state: 'ready', basis: array, counts: array<string, int>, tables: list<array>, truncated: bool}
     */
    public function operations(string $provider, int $departmentId, string $date): array
    {
        $bounds = self::civilDay($date);

        return $provider === 'visa' ? $this->visa($departmentId, $bounds) : $this->reservations($departmentId, $bounds);
    }

    /** HR facts from one AttendanceToday snapshot, as frozen there; the work date and capture instant are its own. */
    public static function attendance(array $snapshot): array
    {
        $workDate = $snapshot['work_date'];
        $earlier = array_values(array_filter($snapshot['on_duty'], fn (array $row): bool => $row['work_date'] !== $workDate));
        $person = fn (array $row): array => ['code' => $row['account_code'], 'name_ar' => $row['name_ar'], 'name_en' => $row['name_en'],
            'department_ar' => $row['department_ar'], 'department_en' => $row['department_en'], 'type' => $row['type'], 'start' => $row['start_utc']];

        return [
            'provider' => 'hr', 'state' => 'ready',
            'basis' => ['kind' => 'work_date', 'work_date' => $workDate, 'captured_at' => $snapshot['captured_at']],
            'counts' => [
                'people_today' => $snapshot['counts']['people_today'], 'closed_today' => $snapshot['counts']['closed_today'],
                'open_today' => $snapshot['counts']['open_today'], 'review_today' => $snapshot['counts']['review_today'],
                'on_duty_now' => $snapshot['counts']['on_duty'], 'open_from_earlier' => count($earlier),
            ],
            'tables' => [
                ['key' => 'hr_today', 'rows' => array_map(fn (array $row): array => $person($row) + ['end' => $row['end_utc'], 'state' => $row['state'],
                    'auto_closed' => $row['auto_closed']], $snapshot['today'])],
                ['key' => 'hr_earlier', 'rows' => array_map(fn (array $row): array => $person($row) + ['work_date' => $row['work_date'],
                    'overdue' => $row['overdue']], $earlier)],
            ],
            'truncated' => (bool) $snapshot['truncated'],
        ];
    }

    /** A provider that exists but could not be read: shown as unavailable, never as zero. */
    public static function unavailable(string $provider): array
    {
        return ['provider' => $provider, 'state' => 'unavailable', 'basis' => null, 'counts' => [], 'tables' => [], 'truncated' => false];
    }

    /** A department without a number source: the report is its narrative alone. */
    public static function none(): array
    {
        return ['provider' => null, 'state' => 'none', 'basis' => null, 'counts' => [], 'tables' => [], 'truncated' => false];
    }

    /** Whether the frozen facts hold at least one detail row, the only reason a spreadsheet exists. */
    public static function hasRows(array $facts): bool
    {
        foreach ($facts['tables'] as $table) {
            if ($table['rows'] !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The facts as labelled lines and tables in $locale, for the screens, the Word document, the spreadsheet and the mail.
     *
     * @return array{note: ?string, counts: list<array{0: string, 1: int}>, tables: list<array{key: string, title: string, headings: list<string>, rows: list<list<string>>}>}
     */
    public static function present(array $facts, string $locale): array
    {
        $t = fn (string $key, array $replace = []): string => trans('department_reports.facts.'.$key, $replace, $locale);
        $note = match (true) {
            $facts['state'] === 'none' => $t('none'),
            $facts['state'] === 'unavailable' => $t('unavailable'),
            $facts['provider'] === 'hr' => $t('basis_hr', ['date' => $facts['basis']['work_date'], 'time' => self::local($facts['basis']['captured_at'])]),
            default => $t('basis_civil', ['date' => $facts['basis']['date']]),
        };
        $counts = [];
        foreach ($facts['counts'] as $key => $value) {
            $counts[] = [$t('counts.'.$key), (int) $value];
        }
        $tables = [];
        foreach ($facts['tables'] as $table) {
            $tables[] = ['key' => $table['key'], 'title' => $t('tables.'.$table['key']), 'headings' => array_map(fn (string $column): string => $t('columns.'.$column), self::COLUMNS[$table['key']]),
                'rows' => array_map(fn (array $row): array => self::cells($table['key'], $row, $locale), $table['rows'])];
        }
        if ($facts['truncated']) {
            $note .= ' '.$t('truncated', ['max' => $facts['provider'] === 'hr' ? AttendanceToday::MAX_SESSIONS : self::MAX_ROWS]);
        }

        return ['note' => $note, 'counts' => $counts, 'tables' => $tables];
    }

    /** A stored UTC instant as Damascus local time (Y-m-d H:i). */
    public static function local(string $utc): string
    {
        return AttendanceToday::local($utc);
    }

    /** @return list<string> */
    private static function cells(string $key, array $row, string $locale): array
    {
        $t = fn (string $label): string => trans('department_reports.facts.'.$label, [], $locale);
        $name = fn (string $prefix): string => AttendanceToday::name($row, $prefix, $locale);

        return match ($key) {
            'visa_created' => [$row['reference'], self::local($row['time']), $name('destination'),
                trans('visa_request_ui.statuses.'.$row['status'], [], $locale), $name('employee')],
            'visa_issued' => [$row['reference'], self::local($row['time']), $name('destination'), $name('employee')],
            'tickets' => [$row['reference'], trans('finance_mail.operations.'.$row['operation'], [], $locale), self::local($row['time']), $name('employee')],
            'ground' => [$row['reference'], self::local($row['time']), $name('employee')],
            'hr_today' => [$row['code'], $name('name'), $name('department'), trans('hr_workspace.file.types.'.$row['type'], [], $locale), self::local($row['start']),
                $row['end'] === null ? $t('shift_open') : self::local($row['end']),
                trans('hr_workspace.file.states.'.$row['state'], [], $locale).($row['auto_closed'] ? ' — '.trans('hr_workspace.file.auto_closed', [], $locale) : '')],
            'hr_earlier' => [$row['code'], $name('name'), $name('department'), trans('hr_workspace.file.types.'.$row['type'], [], $locale), self::local($row['start']),
                $row['work_date'], $t('earlier_day').($row['overdue'] ? ' — '.trans('hr_workspace.file.overdue', [], $locale) : '')],
        };
    }

    /** @return array{0: string, 1: string, date: string} half-open UTC bounds of one Damascus civil day */
    private static function civilDay(string $date): array
    {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone(self::TIMEZONE));
        $utc = new DateTimeZone('UTC');

        return [$start->setTimezone($utc)->format('Y-m-d H:i:s.u'), $start->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s.u'), 'date' => $date];
    }

    private function visa(int $departmentId, array $bounds): array
    {
        $database = DB::connection('mariadb');
        // CONCAT_WS skips the snapshots that do not apply to the request's mode (NULL), so no separator is left dangling.
        $destination = "CONCAT_WS(' — ', %1\$s.country_name_%2\$s_snapshot, %1\$s.visa_type_name_%2\$s_snapshot, %1\$s.service_name_%2\$s_snapshot)";
        $columns = fn (Builder $query, string $time): Builder => $query->join('users as u', 'u.id', '=', 'r.creator_user_id')
            ->select(['r.public_id as reference', 'r.status', 'u.display_name_ar as employee_ar', 'u.display_name_en as employee_en'])
            ->selectRaw($time.' AS time')->selectRaw(sprintf($destination, 'r', 'ar').' AS destination_ar')->selectRaw(sprintf($destination, 'r', 'en').' AS destination_en');
        $created = $database->table('visa_requests as r')->where('r.department_id', $departmentId)
            ->where('r.created_at', '>=', $bounds[0])->where('r.created_at', '<', $bounds[1]);
        // The first move to issued on that day, once per request, whatever happened to the request afterwards.
        $issued = $database->table('visa_state_transitions as t')->join('visa_requests as r', 'r.id', '=', 't.visa_request_id')
            ->where('r.department_id', $departmentId)->where('t.to_status', 'issued')
            ->where('t.occurred_at', '>=', $bounds[0])->where('t.occurred_at', '<', $bounds[1]);
        $createdCount = (clone $created)->count();
        $issuedCount = (int) (clone $issued)->selectRaw('COUNT(DISTINCT t.visa_request_id) AS total')->value('total');
        $createdRows = $columns(clone $created, 'r.created_at')->orderBy('r.created_at')->orderBy('r.id')->limit(self::MAX_ROWS)->get();
        $issuedRows = $columns((clone $issued)->groupBy('r.id', 'r.public_id', 'r.status', 'u.display_name_ar', 'u.display_name_en',
            'r.country_name_ar_snapshot', 'r.visa_type_name_ar_snapshot', 'r.service_name_ar_snapshot', 'r.country_name_en_snapshot',
            'r.visa_type_name_en_snapshot', 'r.service_name_en_snapshot'), 'MIN(t.occurred_at)')->orderBy('time')->orderBy('r.id')->limit(self::MAX_ROWS)->get();
        $row = fn (object $row): array => ['reference' => (string) $row->reference, 'time' => (string) $row->time, 'status' => (string) $row->status,
            'destination_ar' => (string) $row->destination_ar, 'destination_en' => (string) $row->destination_en,
            'employee_ar' => (string) $row->employee_ar, 'employee_en' => (string) $row->employee_en];

        return [
            'provider' => 'visa', 'state' => 'ready', 'basis' => ['kind' => 'civil_day', 'date' => $bounds['date']],
            'counts' => ['visa_created' => $createdCount, 'visa_issued' => $issuedCount],
            'tables' => [['key' => 'visa_created', 'rows' => $createdRows->map($row)->all()], ['key' => 'visa_issued', 'rows' => $issuedRows->map($row)->all()]],
            'truncated' => $createdCount > self::MAX_ROWS || $issuedCount > self::MAX_ROWS,
        ];
    }

    private function reservations(int $departmentId, array $bounds): array
    {
        $database = DB::connection('mariadb');
        $created = fn (string $table): Builder => $database->table($table.' as r')->where('r.department_id', $departmentId)
            ->where('r.created_at', '>=', $bounds[0])->where('r.created_at', '<', $bounds[1]);
        $operations = [...TicketInput::ORDINARY_OPERATIONS, ...TicketInput::REFUND_OPERATIONS];
        $byOperation = $created('air_tickets')->groupBy('r.operation_type')->selectRaw('r.operation_type, COUNT(*) AS total')->pluck('total', 'operation_type');
        $counts = ['tickets' => (int) $byOperation->sum()];
        foreach ($operations as $operation) {
            $counts['tickets_'.$operation] = (int) ($byOperation[$operation] ?? 0);
        }
        $counts['ground'] = $created('ground_transport_orders')->count();
        $rows = fn (string $table, array $extra): array => $created($table)->join('users as u', 'u.id', '=', 'r.creator_user_id')
            ->select([...$extra, 'r.public_id as reference', 'r.created_at as time', 'u.display_name_ar as employee_ar', 'u.display_name_en as employee_en'])
            ->orderBy('r.created_at')->orderBy('r.id')->limit(self::MAX_ROWS)->get()->map(fn (object $row): array => array_map('strval', (array) $row))->all();

        return [
            'provider' => 'reservations', 'state' => 'ready', 'basis' => ['kind' => 'civil_day', 'date' => $bounds['date']],
            'counts' => $counts,
            'tables' => [['key' => 'tickets', 'rows' => $rows('air_tickets', ['r.operation_type as operation'])], ['key' => 'ground', 'rows' => $rows('ground_transport_orders', [])]],
            'truncated' => $counts['tickets'] > self::MAX_ROWS || $counts['ground'] > self::MAX_ROWS,
        ];
    }
}
