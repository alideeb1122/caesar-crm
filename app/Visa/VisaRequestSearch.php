<?php

namespace App\Visa;

use App\Identity\OwnerSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Read-only request lists, search and workspace summaries for the three visa readers (ROLES_PERMISSIONS): the active VISA
 * employee sees only their own requests of the current department (EmployeeVisaAccess), the active VISA head every request
 * of the current department (HeadVisaAccess) and the Owner every department read-only (OwnerSessions). Each read authorizes
 * freshly; no route, role or department value from the request is trusted. The review stage comes only from the active
 * review guard, so closed rounds never count, and "approved" only from a recorded finance notice (S14); the business status
 * is shown as stored. HeadVisaReviews::queue() and EmployeeVisaRequests::own() keep their contracts.
 * Nothing here writes; storage keys, hashes, recipients and audit payloads are never read.
 */
final class VisaRequestSearch
{
    public const STATUSES = VisaChangeRequests::STATUSES;

    /**
     * new = submitted with no head-approved version yet (the creator may propose the first update); approved = the head approved
     * a version sent to finance: a historical initial approval, an approved change or an administrative correction (S14).
     */
    public const STAGES = ['new', 'awaiting_employee', 'awaiting_head', 'change_request', 'approved'];

    /** Head list views: queue keeps the existing ready-for-review list (the default), all lists every department request. */
    public const VIEWS = ['queue', 'all'];

    public const SUMMARY_ROWS = 5;

    /**
     * S14-B payment filter: a payment kind, an exact cash location.method[.channel] from VisaRequestInput::CASH_DETAILS,
     * or cash.unrecorded for cash saved without a method. Currencies stay separate; this only narrows the list.
     */
    public static function paymentFilters(): array
    {
        $values = [...VisaRequestInput::PAYMENT_STATUSES, ...VisaRequestInput::LEGACY_PAYMENT_STATUSES];
        foreach (VisaRequestInput::CASH_DETAILS as $location => $methods) {
            foreach ($methods as $method => $channels) {
                array_push($values, ...($channels === [] ? ["$location.$method"] : array_map(fn (string $channel): string => "$location.$method.$channel", $channels)));
            }
        }

        return [...$values, 'cash.unrecorded'];
    }

    private const OPTION_LIMIT = 200;

    /** At most 18 digits, so every accepted ID fits a signed 64-bit integer. */
    private const ID = '/\A[1-9][0-9]{0,17}\z/';

    private const PAGE = '/\A[1-9][0-9]{0,8}\z/';

    private const DATE = '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/';

    /** Fixed SQL, no input: the current stage from the active guard and the recorded finance notices (every approval writes one). */
    public const STAGE = "CASE WHEN g.change_request_id IS NOT NULL THEN 'change_request'
        WHEN e.state = 'awaiting_employee' THEN 'awaiting_employee' WHEN e.state = 'awaiting_head' THEN 'awaiting_head'
        WHEN EXISTS (SELECT 1 FROM finance_notifications AS n WHERE n.visa_request_id = r.id) THEN 'approved'
        WHEN r.status = 'submitted' THEN 'new' ELSE 'none' END";

    /** Fixed SQL: the request's latest finance notice, the one finance acts on now (highest version, newest first). */
    private const LATEST_NOTICE = 'SELECT n.status FROM finance_notifications AS n WHERE n.visa_request_id = r.id ORDER BY n.record_version DESC, n.id DESC LIMIT 1';

    public function __construct(
        private readonly EmployeeVisaAccess $employees,
        private readonly HeadVisaAccess $heads,
        private readonly OwnerSessions $owners,
        private readonly VisaFileReadiness $readiness,
        private readonly CatalogNames $names,
    ) {}

    /**
     * Validated filters from a query string for one reader (employee, head or owner) and the names of rejected fields.
     * Unknown or malformed values are dropped and reported, never passed on; per_page falls back to 25 (D-094) and page to 1.
     *
     * @return array{filters: array<string, mixed>, invalid: list<string>}
     */
    public function filters(array $query, string $reader): array
    {
        $invalid = [];
        $text = function (string $key) use ($query, &$invalid): ?string {
            $value = $query[$key] ?? null;
            if ($value === null || $value === '') {
                return null;
            }
            if (! is_string($value)) {
                $invalid[] = $key;

                return null;
            }

            return $value;
        };
        $filters = ['q' => null, 'status' => null, 'stage' => null, 'payment' => null, 'from' => null, 'to' => null, 'country' => null, 'supplier' => null];
        if ($reader !== 'employee') {
            $filters['employee'] = null;
        }
        if ($reader === 'head') {
            $filters['view'] = 'queue';
        }
        $q = $text('q');
        if ($q !== null) {
            if (! $this->names->isSafe($q) || mb_strlen($q, 'UTF-8') > 120) {
                $invalid[] = 'q';
            } else {
                $filters['q'] = $this->names->display($q) ?: null;
            }
        }
        foreach (['status' => self::STATUSES, 'stage' => self::STAGES, 'payment' => self::paymentFilters(), ...($reader === 'head' ? ['view' => self::VIEWS] : [])] as $key => $allowed) {
            $value = $text($key);
            if ($value !== null) {
                in_array($value, $allowed, true) ? $filters[$key] = $value : $invalid[] = $key;
            }
        }
        foreach (['from', 'to'] as $key) {
            $value = $text($key);
            if ($value !== null) {
                preg_match(self::DATE, $value, $date) === 1 && checkdate((int) $date[2], (int) $date[3], (int) $date[1]) ? $filters[$key] = $value : $invalid[] = $key;
            }
        }
        if ($filters['from'] !== null && $filters['to'] !== null && $filters['from'] > $filters['to']) {
            $filters['to'] = null;
            $invalid[] = 'to';
        }
        foreach (array_intersect(['employee', 'country', 'supplier'], array_keys($filters)) as $key) {
            $value = $text($key);
            if ($value !== null) {
                preg_match(self::ID, $value) === 1 ? $filters[$key] = (int) $value : $invalid[] = $key;
            }
        }
        $perPage = $text('per_page');
        $filters['per_page'] = 25;
        if ($perPage !== null) {
            in_array($perPage, array_map('strval', EmployeeVisaRequests::PER_PAGE), true) ? $filters['per_page'] = (int) $perPage : $invalid[] = 'per_page';
        }
        $page = $text('page');
        $filters['page'] = 1;
        if ($page !== null) {
            preg_match(self::PAGE, $page) === 1 ? $filters['page'] = (int) $page : $invalid[] = 'page';
        }

        return ['filters' => $filters, 'invalid' => array_values(array_unique($invalid))];
    }

    /** The filters that differ from the defaults, as query parameters for links, pagination and the language switch. */
    public static function context(array $filters): array
    {
        $context = [];
        foreach ($filters as $key => $value) {
            // The page is added by the paginator itself (and dropped by the language switch on page 1).
            if ($value !== null && $key !== 'page' && ! ($key === 'per_page' && $value === 25) && ! ($key === 'view' && $value === 'queue')) {
                $context[$key] = (string) $value;
            }
        }

        return $context;
    }

    /** Whether any narrowing filter is set (page size and the head view do not count), for an honest empty message. */
    public static function filtered(array $filters): bool
    {
        return array_diff_key(self::context($filters), ['per_page' => true, 'view' => true]) !== [];
    }

    /** @return array{items: LengthAwarePaginator, options: array} the employee's own requests of the current department */
    public function forEmployee(Session $session, array $filters): array
    {
        return $this->employees->asEmployee($session, fn (object $user): array => $this->list(
            fn (Builder $query) => $query->where('r.creator_user_id', $user->id)->where('r.department_id', $user->current_department_id),
            $filters, (int) $user->id, false));
    }

    /** @return array{items: LengthAwarePaginator, options: array} the current department's requests, the queue view by default */
    public function forHead(Session $session, array $filters): array
    {
        return $this->heads->asHead($session, fn (object $user): array => $this->list(
            fn (Builder $query) => $query->where('r.department_id', $user->current_department_id), $filters, (int) $user->id, true));
    }

    /** @return array{items: LengthAwarePaginator, options: array} every department's requests, read-only */
    public function forOwner(Session $session, array $filters): array
    {
        return $this->owners->transactionAsCurrent($session, fn (): array => $this->list(fn (Builder $query) => $query, $filters, 0, true));
    }

    /**
     * The employee workspace: counts per current stage and the newest returned and resubmitted rows of their own requests.
     *
     * @return array{counts: array<string, int>, returned: list<object>, awaiting_head: list<object>}
     */
    public function employeeSummary(Session $session): array
    {
        return $this->employees->asEmployee($session, function (object $user): array {
            $scope = fn (Builder $query) => $query->where('r.creator_user_id', $user->id)->where('r.department_id', $user->current_department_id);

            return [
                'counts' => $this->counts($scope),
                'returned' => $this->recent($scope, 'awaiting_employee', 'e.returned_at', (int) $user->id),
                'awaiting_head' => $this->recent($scope, 'awaiting_head', 'e.resubmitted_at', (int) $user->id),
            ];
        });
    }

    /** Not a VISA employee is inapplicable, not a failed session. A stale session still requires reauthentication. */
    public function returnedCount(Session $session): ?int
    {
        try {
            return $this->employees->asEmployee($session, fn (object $user): int => $this->base()
                ->where('r.creator_user_id', $user->id)->where('r.department_id', $user->current_department_id)
                ->whereRaw('('.self::STAGE.') = ?', ['awaiting_employee'])->count());
        } catch (AuthorizationException) {
            return null;
        }
    }

    /** The head's menu count: ready new requests and resubmitted rounds, the ones whose next step is the head's. */
    public function waitingCount(Session $session): int
    {
        return $this->heads->asHead($session, fn (object $user): int => $this->base()->where('r.department_id', $user->current_department_id)
            ->whereRaw('('.self::STAGE.') IN (?, ?)', ['new', 'awaiting_head'])
            ->when(! $this->readiness->exceptionActive(), fn (Builder $ready) => $ready->tap($this->readiness->whereReady(...)))->count());
    }

    /**
     * The head workspace: counts per current stage, new requests split by file readiness, resubmitted rows to decide and each
     * approved request's latest finance notice by delivery status (sender records, never inbox confirmation).
     *
     * @return array{counts: array<string, int>, new_ready: int, awaiting_head: list<object>, notices: array<string, int>}
     */
    public function headSummary(Session $session): array
    {
        return $this->heads->asHead($session, function (object $user): array {
            $scope = fn (Builder $query) => $query->where('r.department_id', $user->current_department_id);
            // A superseded notice was replaced by a correction notice and may never have been sent, so it is never counted as delivered.
            $notices = ['delivered' => 0, 'pending' => 0, 'attention' => 0, 'superseded' => 0];
            $groups = ['delivered' => 'delivered', 'superseded_by_correction' => 'superseded', 'failed_attention' => 'attention', 'unknown' => 'attention'];
            // Exactly one row per request: its latest notice, whatever approval wrote it (S14: approved changes notify finance for
            // new requests). Earlier notices stay in finance tracking; a superseded one is never latest here, never counted as
            // delivered. The derived delivery_status is grouped outside, so the request's own r.status never takes part.
            $latest = DB::connection('mariadb')->table('visa_requests as r')->where('r.department_id', $user->current_department_id)
                ->whereExists(fn (Builder $notice) => $notice->from('finance_notifications as n')->whereColumn('n.visa_request_id', 'r.id'))
                ->selectRaw('('.self::LATEST_NOTICE.') AS delivery_status');
            $rows = DB::connection('mariadb')->query()->fromSub($latest, 'latest')
                ->groupBy('latest.delivery_status')->selectRaw('latest.delivery_status, COUNT(*) AS total')->get();
            foreach ($rows as $row) {
                $notices[$groups[$row->delivery_status] ?? 'pending'] += (int) $row->total;
            }

            return [
                'counts' => $this->counts($scope),
                'new_ready' => $this->base()->tap($scope)->whereRaw('('.self::STAGE.') = ?', ['new'])->tap($this->readiness->whereReady(...))->count(),
                'awaiting_head' => $this->recent($scope, 'awaiting_head', 'e.resubmitted_at', (int) $user->id),
                'notices' => $notices,
            ];
        });
    }

    private function list(callable $scope, array $filters, int $viewerId, bool $withEmployees): array
    {
        $query = $this->base()->tap($scope);
        if (($filters['view'] ?? null) === 'queue') {
            // The existing queue contract (HeadVisaReviews::queue): submitted and ready, or listed for a test release on Staging.
            $query->where('r.status', 'submitted')->when(! $this->readiness->exceptionActive(), fn (Builder $ready) => $ready->tap($this->readiness->whereReady(...)));
        }
        $this->apply($query, $filters);
        $items = $this->select($query, $viewerId)->orderByDesc('r.created_at')->orderByDesc('r.id')->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        return ['items' => $items, 'options' => $this->options($scope, $withEmployees, $filters)];
    }

    private function base(): Builder
    {
        return DB::connection('mariadb')->table('visa_requests as r')
            ->leftJoin('visa_active_review_guards as g', 'g.visa_request_id', '=', 'r.id')
            ->leftJoin('visa_entry_correction_rounds as e', 'e.id', '=', 'g.entry_round_id');
    }

    private function select(Builder $query, int $viewerId): Builder
    {
        return $query->leftJoin('users as c', 'c.id', '=', 'r.creator_user_id')
            ->select(['r.public_id', 'r.request_mode', 'r.country_name_ar_snapshot', 'r.country_name_en_snapshot', 'r.visa_type_name_ar_snapshot',
                'r.visa_type_name_en_snapshot', 'r.service_name_ar_snapshot', 'r.service_name_en_snapshot', 'r.customer_name', 'r.submission_date',
                'r.status', 'r.preparation_status', 'r.created_at', 'c.display_name_ar as creator_name_ar', 'c.display_name_en as creator_name_en',
                'e.round_number', 'e.return_reason', 'e.returned_at', 'e.resubmitted_at', 'e.claimed_at'])
            ->selectRaw('('.self::STAGE.') AS stage')
            ->selectRaw('(e.claimed_by_user_id IS NOT NULL AND e.claimed_by_user_id = ?) AS claimed_by_me', [$viewerId])
            ->selectRaw('('.self::LATEST_NOTICE.') AS notice_status')
            // Display only, the same SQL rule the queue uses; every command re-checks readiness itself.
            ->selectSub(fn (Builder $ready) => $ready->fromRaw('(SELECT 1 AS one) AS one')->selectRaw('1')->tap($this->readiness->whereReady(...)), 'files_ready');
    }

    private function apply(Builder $query, array $filters): void
    {
        if ($filters['q'] !== null) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']).'%';
            // The normalized passport match only for input shaped like a passport number (Latin letters, digits and spaces), so a
            // term such as N% or N_ is never reduced to N; everything else matches literally only.
            $passport = preg_match('/\A[A-Za-z0-9 ]+\z/', $filters['q']) === 1 ? strtoupper(str_replace(' ', '', $filters['q'])) : '';
            $ascii = preg_match('/[^\x00-\x7F]/', $filters['q']) === 0;
            $query->where(function (Builder $match) use ($like, $passport, $ascii): void {
                foreach (['r.public_id', 'r.customer_name', 'r.country_name_ar_snapshot', 'r.country_name_en_snapshot', 'r.visa_type_name_ar_snapshot',
                    'r.visa_type_name_en_snapshot', 'r.service_name_ar_snapshot', 'r.service_name_en_snapshot'] as $column) {
                    // public_id is ascii_bin: a non-ASCII term cannot match it, and MariaDB cannot coerce Arabic into ASCII.
                    if ($column === 'r.public_id' && ! $ascii) {
                        continue;
                    }
                    $match->orWhereRaw("$column LIKE ? ESCAPE '!'", [$like]);
                }
                // EXISTS keeps one row per request however many travelers match.
                $match->orWhereExists(function (Builder $traveler) use ($like, $passport): void {
                    $traveler->from('visa_travelers as t')->whereColumn('t.visa_request_id', 'r.id')
                        ->where(function (Builder $number) use ($like, $passport): void {
                            $number->whereRaw("t.passport_number LIKE ? ESCAPE '!'", [$like]);
                            if ($passport !== '') {
                                $number->orWhereRaw("t.normalized_passport_number LIKE ? ESCAPE '!'", ['%'.$passport.'%']);
                            }
                        });
                });
            });
        }
        foreach (['status' => 'r.status', 'employee' => 'r.creator_user_id', 'country' => 'r.country_id', 'supplier' => 'r.supplier_id'] as $key => $column) {
            if (($filters[$key] ?? null) !== null) {
                $query->where($column, $filters[$key]);
            }
        }
        if (($filters['payment'] ?? null) !== null) {
            $parts = explode('.', $filters['payment']);
            if (count($parts) === 1) {
                $query->where('r.payment_status', $parts[0]);
            } elseif ($parts === ['cash', 'unrecorded']) {
                $query->where('r.payment_status', 'cash_customer')->whereNull('r.cash_method');
            } else {
                $query->where('r.payment_status', 'cash_customer')->where('r.cash_location', $parts[0])->where('r.cash_method', $parts[1]);
                isset($parts[2]) ? $query->where('r.cash_channel', $parts[2]) : $query->whereNull('r.cash_channel');
            }
        }
        if ($filters['stage'] !== null) {
            $query->whereRaw('('.self::STAGE.') = ?', [$filters['stage']]);
        }
        if ($filters['from'] !== null) {
            $query->where('r.submission_date', '>=', $filters['from']);
        }
        if ($filters['to'] !== null) {
            $query->where('r.submission_date', '<=', $filters['to']);
        }
    }

    /**
     * Filter choices drawn only from the reader's own scope, bounded, with the recorded names. A selected choice beyond the
     * bound is added from the same scope; one outside the scope is added unnamed and marked unavailable, so the form never
     * shows All while the list is still filtered by it.
     */
    private function options(callable $scope, bool $withEmployees, array $filters): array
    {
        $database = DB::connection('mariadb');
        $scoped = fn (): Builder => $database->table('visa_requests as r')->tap($scope);
        $catalog = fn (string $column, string $prefix): Builder => $scoped()->whereNotNull("r.$column")->groupBy("r.$column")
            ->selectRaw("r.$column AS id, MAX(r.{$prefix}_name_ar_snapshot) AS name_ar, MAX(r.{$prefix}_name_en_snapshot) AS name_en");
        $people = fn (): Builder => $database->table('users')->whereIn('id', $scoped()->select('r.creator_user_id'))->select(['id', 'display_name_ar', 'display_name_en']);
        $lists = [
            'countries' => ['country', fn (): Builder => $catalog('country_id', 'country'), 'r.country_id'],
            'suppliers' => ['supplier', fn (): Builder => $catalog('supplier_id', 'supplier'), 'r.supplier_id'],
            ...($withEmployees ? ['employees' => ['employee', $people, 'id']] : []),
        ];
        $options = ['countries' => [], 'suppliers' => [], 'employees' => []];
        foreach ($lists as $list => [$filter, $query, $column]) {
            $options[$list] = $query()->orderBy($list === 'employees' ? 'display_name_ar' : 'name_ar')->orderBy('id')->limit(self::OPTION_LIMIT)->get()->all();
            $selected = $filters[$filter] ?? null;
            if ($selected !== null && ! in_array($selected, array_map(fn (object $row): int => (int) $row->id, $options[$list]), true)) {
                $options[$list][] = $query()->where($column, $selected)->first() ?? (object) ['id' => $selected, 'unavailable' => true];
            }
        }

        return $options;
    }

    /** @return array<string, int> requests per current stage, every stage present */
    private function counts(callable $scope): array
    {
        $counts = array_fill_keys(self::STAGES, 0);
        foreach ($this->base()->tap($scope)->selectRaw('('.self::STAGE.') AS stage, COUNT(*) AS total')->groupBy('stage')->get() as $row) {
            if (isset($counts[$row->stage])) {
                $counts[$row->stage] = (int) $row->total;
            }
        }

        return $counts;
    }

    private function recent(callable $scope, string $stage, string $order, int $viewerId): array
    {
        $query = $this->base()->tap($scope)->whereRaw('('.self::STAGE.') = ?', [$stage]);

        return $this->select($query, $viewerId)->orderByDesc($order)->orderByDesc('r.id')->limit(self::SUMMARY_ROWS)->get()->all();
    }
}
