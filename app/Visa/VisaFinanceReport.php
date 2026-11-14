<?php

namespace App\Visa;

use App\Identity\OwnerSessions;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LengthException;

/**
 * Read-only S15-VISA-FIN financial report. The source is the frozen payload of every visa finance notice (request, approved
 * change, administrative correction), recognized at the notice's approval time (the producer writes created_at as the approval
 * instant) in Damascus months; current request rows never supply historical money. Delivery state does not move or hide a
 * notice. The active VISA head reads the notices of their department snapshot, the Owner every department; employees, HR and
 * other departments are refused by the access checks. Nothing here writes.
 */
final class VisaFinanceReport
{
    public const TIMEZONE = 'Asia/Damascus';

    public const PER_PAGE = [25, 50, 100];

    public const EVENTS = ['request', 'approved_change', 'administrative_correction'];

    /** Payment kinds a frozen record may carry; installment is the stored legacy kind, shown as it was recorded. */
    public const PAYMENTS = ['cash_customer', 'on_account', 'installment'];

    /** The longest custom period, in days, so one read stays bounded. */
    public const MAX_DAYS = 366;

    public const SEARCH_MAX = 24;

    /** The most lines one direct export renders in the request; a larger selection is refused and must be narrowed. */
    public const EXPORT_MAX_LINES = 5000;

    /** Frozen record fields read from each notice payload; amounts stay DECIMAL text. */
    private const RECORD = [
        'currency' => 'currency_code', 'payment_status' => 'payment_status', 'sale' => 'sale_amount', 'cost' => 'cost_amount', 'status' => 'status',
        'refund_to' => 'refund_to_customer', 'refund_from' => 'refund_from_supplier', 'request_mode' => 'request_mode',
        'country_ar' => 'country_name_ar_snapshot', 'country_en' => 'country_name_en_snapshot', 'visa_type_ar' => 'visa_type_name_ar_snapshot',
        'visa_type_en' => 'visa_type_name_en_snapshot', 'service_ar' => 'service_name_ar_snapshot', 'service_en' => 'service_name_en_snapshot',
        'supplier_ar' => 'supplier_name_ar_snapshot', 'supplier_en' => 'supplier_name_en_snapshot', 'custom_supplier' => 'custom_supplier_name',
    ];

    /** The previous notice's fields a difference needs. */
    private const PREVIOUS = ['currency', 'payment_status', 'sale', 'cost', 'status', 'refund_to', 'refund_from'];

    public function __construct(private readonly HeadVisaAccess $heads, private readonly OwnerSessions $owners) {}

    /**
     * Validated filters. The simple filter is one Damascus month (default the current one); a complete from/to range replaces it.
     * An unusable value falls back to its default and sets 'invalid' instead of failing or guessing.
     */
    public static function filters(array $query, string $reader, ?DateTimeImmutable $now = null): array
    {
        $zone = new DateTimeZone(self::TIMEZONE);
        $now = ($now ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
        $filters = ['month' => $now->format('Y-m'), 'from' => '', 'to' => '', 'q' => '', 'currency' => '', 'payment' => '', 'kind' => '',
            'department' => '', 'per_page' => 25, 'page' => 1, 'invalid' => false];
        $text = fn (string $key): ?string => is_string($query[$key] ?? '') ? trim($query[$key] ?? '') : null;

        $month = $text('month');
        if ($month !== '' && ($month === null || self::date($month.'-01') === null)) {
            $filters['invalid'] = true;
        } elseif ($month !== '') {
            $filters['month'] = $month;
        }
        [$from, $to] = [$text('from'), $text('to')];
        if ($from !== '' || $to !== '') {
            $start = $from === null ? null : self::date($from);
            $end = $to === null ? null : self::date($to);
            if ($start === null || $end === null || $end < $start || $start->diff($end)->days >= self::MAX_DAYS) {
                $filters['invalid'] = true;
            } else {
                [$filters['from'], $filters['to']] = [$from, $to];
            }
        }
        $q = $text('q');
        if ($q !== null && strlen($q) <= self::SEARCH_MAX && preg_match('/^[\x20-\x7E]*$/', $q) === 1) {
            $filters['q'] = strtoupper($q);
        } else {
            $filters['invalid'] = true;
        }
        foreach (['currency' => VisaRequestInput::CURRENCIES, 'payment' => self::PAYMENTS, 'kind' => VisaFinanceReportLedger::KINDS] as $key => $allowed) {
            $value = $text($key);
            if ($value === '' || in_array($value, $allowed, true)) {
                $filters[$key] = (string) $value;
            } else {
                $filters['invalid'] = true;
            }
        }
        $department = $text('department');
        if ($department !== '' && ($reader !== 'owner' || $department === null || preg_match('/^[1-9][0-9]{0,18}$/', $department) !== 1)) {
            $filters['invalid'] = true;
        } elseif ($department !== '') {
            $filters['department'] = $department;
        }
        $perPage = $query['per_page'] ?? '25';
        if (is_string($perPage) && in_array((int) $perPage, self::PER_PAGE, true) && (string) (int) $perPage === $perPage) {
            $filters['per_page'] = (int) $perPage;
        } else {
            $filters['invalid'] = true;
        }
        $page = $query['page'] ?? '1';
        $filters['page'] = is_string($page) && preg_match('/^[1-9][0-9]{0,8}$/', $page) === 1 ? (int) $page : 1;

        return $filters;
    }

    /** The validated context that belongs in a URL (empty values omitted, the month always kept). */
    public static function context(array $filters): array
    {
        $range = $filters['from'] !== '' ? ['from' => $filters['from'], 'to' => $filters['to']] : ['month' => $filters['month']];

        return $range + array_filter(array_intersect_key($filters, array_flip(['q', 'currency', 'payment', 'kind', 'department'])), fn (string $value): bool => $value !== '')
            + ['per_page' => $filters['per_page']];
    }

    /**
     * The period as Damascus dates and its UTC bounds [from, until).
     *
     * @return array{from: string, to: string, utc_from: string, utc_until: string}
     */
    public static function period(array $filters): array
    {
        $start = $filters['from'] !== '' ? self::date($filters['from']) : self::date($filters['month'].'-01');
        $end = $filters['from'] !== '' ? self::date($filters['to']) : $start->modify('last day of this month');
        $utc = new DateTimeZone('UTC');

        return ['from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d'),
            'utc_from' => $start->setTimezone($utc)->format('Y-m-d H:i:s'), 'utc_until' => $end->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    /** A UTC notice time as Damascus local time text. */
    public static function local(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d H:i');
    }

    public function forHead(Session $session, array $filters): array
    {
        return $this->heads->asHead($session, fn (object $user): array => $this->read($filters, (int) $user->current_department_id));
    }

    public function forOwner(Session $session, array $filters): array
    {
        return $this->owners->transactionAsCurrent($session, fn (): array => $this->read($filters, $filters['department'] === '' ? null : (int) $filters['department'])
            + ['departments' => $this->departments()]);
    }

    /**
     * VR2-B: every matching line of the same read as the page (no pagination), its totals and the reader's scope name, for a
     * direct PDF/XLSX download. Above EXPORT_MAX_LINES the export is refused (LengthException) rather than rendered unbounded.
     */
    public function exportForHead(Session $session, array $filters): array
    {
        return $this->heads->asHead($session, function (object $user) use ($filters): array {
            $department = DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(['id', 'name_ar', 'name_en']);

            return $this->export($filters, (int) $user->current_department_id) + ['departments' => collect(), 'scope' => $department];
        });
    }

    public function exportForOwner(Session $session, array $filters): array
    {
        return $this->owners->transactionAsCurrent($session, function () use ($filters): array {
            $departments = $this->departments();
            $scope = $filters['department'] === '' ? null : $departments->firstWhere('id', (int) $filters['department']);

            return $this->export($filters, $filters['department'] === '' ? null : (int) $filters['department']) + ['departments' => $departments, 'scope' => $scope];
        });
    }

    /** @return array{lines: LengthAwarePaginator, totals: array, period: array} */
    private function read(array $filters, ?int $departmentId): array
    {
        ['lines' => $lines, 'period' => $period] = $this->lines($filters, $departmentId);
        $page = new LengthAwarePaginator(array_slice($lines, ($filters['page'] - 1) * $filters['per_page'], $filters['per_page']), count($lines), $filters['per_page'], $filters['page']);

        return ['lines' => $page, 'totals' => VisaFinanceReportLedger::totals($lines), 'period' => $period];
    }

    /** @return array{lines: list<array>, totals: array, period: array} */
    private function export(array $filters, ?int $departmentId): array
    {
        ['lines' => $lines, 'period' => $period] = $this->lines($filters, $departmentId);
        if (count($lines) > self::EXPORT_MAX_LINES) {
            throw new LengthException('visa_finance_export_too_large');
        }

        return ['lines' => $lines, 'totals' => VisaFinanceReportLedger::totals($lines), 'period' => $period];
    }

    /** The period's filtered, sorted ledger lines: the one source of both the page and the exports. */
    private function lines(array $filters, ?int $departmentId): array
    {
        $period = self::period($filters);
        $lines = array_values(array_filter(VisaFinanceReportLedger::lines($this->notices($period, $departmentId, $filters['q'])->all()), fn (array $line): bool => ($filters['currency'] === '' || $line['currency'] === $filters['currency'])
            && ($filters['payment'] === '' || $line['payment'] === $filters['payment']) && ($filters['kind'] === '' || $line['kind'] === $filters['kind'])));

        return ['lines' => VisaFinanceReportLedger::sort($lines), 'period' => $period];
    }

    /** Every visa finance notice recognized in the period, with the frozen fields of itself, its previous and its first notice. */
    private function notices(array $period, ?int $departmentId, string $q): Collection
    {
        // A JSON null (a refund not recorded) and a missing key (a snapshot older than the field) both read as SQL NULL.
        $value = function (string $alias, string $field): string {
            $path = "JSON_EXTRACT({$alias}.payload_snapshot, '$.record.{$field}')";

            return "CASE WHEN JSON_TYPE({$path}) = 'NULL' THEN NULL ELSE JSON_UNQUOTE({$path}) END";
        };
        $select = ['n.id', 'n.event_type', 'n.created_at', 'n.department_id', 'n.previous_notification_id as previous_id', 'p.created_at as previous_at', 'vr.public_id',
            'd.name_ar as department_ar', 'd.name_en as department_en'];
        foreach (self::RECORD as $alias => $field) {
            $select[] = DB::raw($value('n', $field)." AS {$alias}");
        }
        foreach (self::PREVIOUS as $alias) {
            $select[] = DB::raw($value('p', self::RECORD[$alias])." AS p_{$alias}");
        }

        return DB::connection('mariadb')->table('finance_notifications as n')
            ->join('visa_requests as vr', 'vr.id', '=', 'n.visa_request_id')
            ->join('departments as d', 'd.id', '=', 'n.department_id')
            ->leftJoin('finance_notifications as p', fn ($join) => $join->on('p.id', '=', 'n.previous_notification_id')->on('p.visa_request_id', '=', 'n.visa_request_id'))
            ->whereIn('n.event_type', self::EVENTS)
            ->where('n.created_at', '>=', $period['utc_from'])->where('n.created_at', '<', $period['utc_until'])
            ->when($departmentId !== null, fn (Builder $query) => $query->where('n.department_id', $departmentId))
            ->when($q !== '', fn (Builder $query) => $query->where('vr.public_id', 'like', '%'.addcslashes($q, '\\%_').'%'))
            ->select($select)
            // The request's original approval: its one notice without a previous notice.
            ->selectSub(fn (Builder $first) => $first->from('finance_notifications as f')->whereColumn('f.visa_request_id', 'n.visa_request_id')
                ->whereNull('f.previous_notification_id')->orderBy('f.id')->limit(1)->select('f.id'), 'first_id')
            ->selectSub(fn (Builder $first) => $first->from('finance_notifications as f')->whereColumn('f.visa_request_id', 'n.visa_request_id')
                ->whereNull('f.previous_notification_id')->orderBy('f.id')->limit(1)->select('f.created_at'), 'first_at')
            ->orderBy('n.created_at')->orderBy('n.id')->get();
    }

    /** Departments that have any visa finance notice, for the Owner's department filter. */
    private function departments(): Collection
    {
        return DB::connection('mariadb')->table('departments as d')
            ->whereExists(fn (Builder $query) => $query->from('finance_notifications as n')->whereColumn('n.department_id', 'd.id')->whereNotNull('n.visa_request_id'))
            ->orderBy('d.display_order')->orderBy('d.id')->get(['d.id', 'd.name_ar', 'd.name_en']);
    }

    private static function date(string $value): ?DateTimeImmutable
    {
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone(self::TIMEZONE));

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
