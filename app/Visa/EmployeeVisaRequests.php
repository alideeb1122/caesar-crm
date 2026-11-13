<?php

namespace App\Visa;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Read side of the employee request screens. Every method runs through EmployeeVisaAccess, so only the current
 * active VISA employee reads anything; requests are scoped to their creator and the current department (VISA_WORKFLOW_SPEC 302).
 * Saving stays in VisaRequestCreation.
 */
final class EmployeeVisaRequests
{
    public const KINDS = ['country' => 'visa_countries', 'type' => 'visa_types', 'service' => 'visa_services', 'supplier' => 'visa_suppliers'];

    public const PER_PAGE = [10, 25, 50, 100];

    public const PICKER_SIZE = 25;

    public function __construct(
        private readonly EmployeeVisaAccess $access,
        private readonly CatalogNames $names,
        private readonly HeadVisaReviews $reviews,
        private readonly VisaEntryCorrectionCandidate $candidate,
    ) {}

    /** Active catalog entries for the picker, 25 per page, literal search; types and services require their country. */
    public function options(Session $session, string $kind, ?int $countryId, ?string $search): LengthAwarePaginator
    {
        return $this->access->asEmployee($session, function () use ($kind, $countryId, $search): LengthAwarePaginator {
            // Validated after authorization, so other roles always get the refusal rather than a field error.
            if (! isset(self::KINDS[$kind])) {
                throw ValidationException::withMessages(['picker' => [__('visa_request.invalid')]]);
            }
            $search = $this->search($search);
            $query = DB::connection('mariadb')->table(self::KINDS[$kind])->where('status', 'active')->select($this->columns($kind));
            if (in_array($kind, ['type', 'service'], true)) {
                $query->where('country_id', $countryId ?? 0);
            }
            if ($search !== null) {
                $query->where(fn (Builder $group) => $this->matches($group, $search, $this->names->key($search)));
            }

            return $query->orderBy('display_order')->orderBy('id')->paginate(self::PICKER_SIZE);
        });
    }

    /**
     * The chosen entries by id whatever their status, so an entry that became inactive is still named, never hidden.
     *
     * @param  array<string, ?int>  $ids  kind => id
     * @return array<string, ?object> kind => row, or null when the id is absent or unknown
     */
    public function selection(Session $session, array $ids): array
    {
        return $this->access->asEmployee($session, function () use ($ids): array {
            $rows = [];
            foreach (self::KINDS as $kind => $table) {
                $id = $ids[$kind] ?? null;
                $rows[$kind] = $id === null ? null : DB::connection('mariadb')->table($table)->where('id', $id)->first($this->columns($kind));
            }

            return $rows;
        });
    }

    /** The employee's own requests in the current department, newest first (D-094 page sizes). */
    public function own(Session $session, int $perPage): LengthAwarePaginator
    {
        $perPage = in_array($perPage, self::PER_PAGE, true) ? $perPage : 25;

        return $this->access->asEmployee($session, fn (object $user): LengthAwarePaginator => $this->scoped($user)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->select(['public_id', 'request_mode', 'country_name_ar_snapshot', 'country_name_en_snapshot', 'visa_type_name_ar_snapshot',
                'visa_type_name_en_snapshot', 'service_name_ar_snapshot', 'service_name_en_snapshot', 'customer_name', 'submission_date',
                'status', 'preparation_status', 'created_at'])
            ->paginate($perPage));
    }

    /**
     * One own request with travelers, attachment metadata and its recorded status transitions; null for anyone else's.
     * Storage keys, hashes, versions and audit payloads are never read.
     */
    public function detail(Session $session, string $publicId): ?object
    {
        return $this->access->asEmployee($session, function (object $user) use ($publicId): ?object {
            $database = DB::connection('mariadb');
            $request = $this->scoped($user)->where('public_id', $publicId)->first([
                'id', 'public_id', 'request_mode', 'country_name_ar_snapshot', 'country_name_en_snapshot', 'visa_type_name_ar_snapshot',
                'visa_type_name_en_snapshot', 'service_name_ar_snapshot', 'service_name_en_snapshot', 'supplier_name_ar_snapshot',
                'supplier_name_en_snapshot', 'custom_supplier_name', 'requires_transport_route_snapshot', 'transport_from', 'transport_to',
                'payment_status', 'cash_location', 'cash_method', 'cash_channel', 'customer_type', 'customer_name', 'phone', 'submission_date', 'currency_code', 'sale_amount', 'cost_amount', 'refund_to_customer', 'refund_from_supplier',
                'initial_notes', 'status', 'preparation_status', 'current_version', 'created_at',
            ]);
            if ($request === null) {
                return null;
            }
            $request->travelers = $database->table('visa_travelers')->where('visa_request_id', $request->id)
                ->orderBy('display_order')->pluck('passport_number')->all();
            // The current version's files with their scan state and, when usable, the scoped download (D-254).
            $request->attachments = $this->reviews->files((int) $request->id, json_decode((string) $database->table('visa_request_versions')
                ->where('visa_request_id', $request->id)->where('version_number', $request->current_version)->value('attachment_ids_snapshot') ?: '[]',
                true, 512, JSON_THROW_ON_ERROR));
            $request->transitions = $database->table('visa_state_transitions')
                ->leftJoin('users', 'users.id', '=', 'visa_state_transitions.actor_user_id')
                ->where('visa_state_transitions.visa_request_id', $request->id)
                ->orderBy('visa_state_transitions.occurred_at')->orderBy('visa_state_transitions.id')
                ->get(['visa_state_transitions.from_status', 'visa_state_transitions.to_status', 'visa_state_transitions.event_type',
                    'visa_state_transitions.actor_role_snapshot', 'visa_state_transitions.reason', 'visa_state_transitions.occurred_at',
                    'users.display_name_ar as actor_name_ar', 'users.display_name_en as actor_name_en'])->all();
            $request->rounds = $this->reviews->rounds((int) $request->id, $user);
            $request->correction_round = $this->awaitingRound((int) $request->id, $request->rounds)?->round_number;
            unset($request->id);

            return $request;
        });
    }

    /**
     * The own request's open entry correction waiting for this employee: the round, its selected fields and notes, and the
     * complete approved base values with recorded catalog names. round is null when nothing waits; unsupported is true
     * for an older snapshot shape that the correction service refuses. Null for anyone else's request.
     */
    public function correction(Session $session, string $publicId): ?object
    {
        return $this->access->asEmployee($session, function (object $user) use ($publicId): ?object {
            $database = DB::connection('mariadb');
            $request = $this->scoped($user)->where('public_id', $publicId)->first(['id', 'public_id', 'status', 'current_version']);
            if ($request === null) {
                return null;
            }
            $id = (int) $request->id;
            $request->rounds = $this->reviews->rounds($id, $user);
            $request->round = $this->awaitingRound($id, $request->rounds);
            $request->base = null;
            $request->unsupported = false;
            if ($request->round !== null) {
                $version = $database->table('visa_request_versions')->where('visa_request_id', $id)->where('version_number', $request->round->base_version)
                    ->first(['approved_snapshot', 'attachment_ids_snapshot']);
                $snapshot = json_decode((string) $version?->approved_snapshot, true, 512, JSON_THROW_ON_ERROR);
                // The base version's files: the keep choices when the file set was returned.
                $request->base_files = $this->reviews->files($id, json_decode((string) $version?->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR));
                try {
                    $request->base = $this->candidate->base($snapshot, $database->table('visa_travelers')->where('visa_request_id', $id)
                        ->orderBy('display_order')->pluck('passport_number')->all());
                } catch (ValidationException) {
                    $request->unsupported = true;
                }
                $request->base_names = [];
                foreach (HeadVisaReviews::CATALOG as $field => $catalog) {
                    $request->base_names[$field] = $this->reviews->names($field, $snapshot[$field] ?? null, $snapshot);
                }
                $request->route_snapshot = (int) ($snapshot['requires_transport_route_snapshot'] ?? 0) === 1;
            }
            unset($request->id);

            return $request;
        });
    }

    /** The guarded round of this request when it is waiting for the employee. */
    private function awaitingRound(int $requestId, array $rounds): ?object
    {
        $guarded = DB::connection('mariadb')->table('visa_active_review_guards')->where('visa_request_id', $requestId)->value('entry_round_id');
        foreach ($rounds as $round) {
            if ($guarded !== null && (int) $round->id === (int) $guarded && $round->state === 'awaiting_employee') {
                return $round;
            }
        }

        return null;
    }

    private function scoped(object $user): Builder
    {
        return DB::connection('mariadb')->table('visa_requests')
            ->where('creator_user_id', $user->id)->where('department_id', $user->current_department_id);
    }

    private function columns(string $kind): array
    {
        return ['id', ...(in_array($kind, ['type', 'service'], true) ? ['country_id'] : []), 'name_ar', 'name_en', 'status',
            ...($kind === 'service' ? ['requires_transport_route'] : [])];
    }

    private function search(?string $search): ?string
    {
        if ($search === null || $search === '') {
            return null;
        }
        if (! $this->names->isSafe($search) || mb_strlen($search, 'UTF-8') > 120) {
            throw ValidationException::withMessages(['q' => [__('visa_request_ui.search_invalid')]]);
        }
        $clean = $this->names->display($search);

        return $clean === '' ? null : $clean;
    }

    /** Literal substring match, escaped the same way as the catalog screens. */
    private function matches(Builder $group, string $term, string $key): void
    {
        $like = fn (string $value): string => '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value).'%';
        $group->orWhereRaw("name_ar LIKE ? ESCAPE '!'", [$like($term)])->orWhereRaw("name_en LIKE ? ESCAPE '!'", [$like($term)]);
        if ($key !== '') {
            $group->orWhereRaw("normalized_name LIKE ? ESCAPE '!'", [$like($key)]);
        }
    }
}
