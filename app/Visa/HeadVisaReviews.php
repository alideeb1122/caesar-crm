<?php

namespace App\Visa;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Read side of the head review screens (VISA_WORKFLOW_SPEC أ-1, D-163). Every method runs through HeadVisaAccess, so only
 * the current active VISA department head reads anything, and only requests of the current department.
 * The queue lists submitted requests whose files are all available (pending files never enter it); a direct detail
 * read is allowed for any request of the department and reports readiness exactly as VisaEntryCorrection judges it.
 * Commands stay in VisaEntryCorrection and VisaInitialApproval. Storage keys, hashes and audit payloads are never read.
 */
final class HeadVisaReviews
{
    /** Catalog field => [table, snapshot prefix]. */
    public const CATALOG = [
        'country_id' => ['visa_countries', 'country'], 'visa_type_id' => ['visa_types', 'visa_type'],
        'service_id' => ['visa_services', 'service'], 'supplier_id' => ['visa_suppliers', 'supplier'],
    ];

    public function __construct(private readonly HeadVisaAccess $access, private readonly VisaFileReadiness $readiness) {}

    /** Ready submitted requests of the current department, newest first, with their open-review stage (D-094 page sizes). */
    public function queue(Session $session, int $perPage): LengthAwarePaginator
    {
        $perPage = in_array($perPage, EmployeeVisaRequests::PER_PAGE, true) ? $perPage : 25;

        return $this->access->asHead($session, fn (object $user): LengthAwarePaginator => DB::connection('mariadb')->table('visa_requests as r')
            ->leftJoin('visa_active_review_guards as g', 'g.visa_request_id', '=', 'r.id')
            ->leftJoin('visa_entry_correction_rounds as e', 'e.id', '=', 'g.entry_round_id')
            ->leftJoin('users as c', 'c.id', '=', 'r.creator_user_id')
            ->where('r.department_id', $user->current_department_id)->where('r.status', 'submitted')
            // With the D-254 exception active, requests whose files still wait for a test release are listed too, so the head can
            // open them and release; every command still judges readiness itself.
            ->when(! $this->readiness->exceptionActive(), fn (Builder $ready) => $ready->tap($this->whereReady(...)))
            ->orderByDesc('r.created_at')->orderByDesc('r.id')
            ->select(['r.public_id', 'r.request_mode', 'r.country_name_ar_snapshot', 'r.country_name_en_snapshot', 'r.visa_type_name_ar_snapshot',
                'r.visa_type_name_en_snapshot', 'r.service_name_ar_snapshot', 'r.service_name_en_snapshot', 'r.customer_name', 'r.submission_date',
                'r.created_at', 'c.display_name_ar as creator_name_ar', 'c.display_name_en as creator_name_en',
                'g.change_request_id', 'e.round_number', 'e.state as round_state', 'e.claimed_at',
                DB::raw('e.claimed_by_user_id = '.(int) $user->id.' as claimed_by_me')])
            ->paginate($perPage));
    }

    /**
     * One request of the current department with travelers, attachment metadata, the open review and the
     * complete entry-round history; null when it is not in the department. Readiness follows VisaEntryCorrection exactly.
     */
    public function detail(Session $session, string $publicId): ?object
    {
        return $this->access->asHead($session, function (object $user) use ($publicId): ?object {
            $database = DB::connection('mariadb');
            $request = preg_match('/\AVIS-[0-9]{6,20}\z/', $publicId) !== 1 ? null : $database->table('visa_requests as r')
                ->leftJoin('users as c', 'c.id', '=', 'r.creator_user_id')
                ->where('r.department_id', $user->current_department_id)->where('r.public_id', $publicId)
                ->first(['r.id', 'r.public_id', 'r.request_mode', 'r.country_name_ar_snapshot', 'r.country_name_en_snapshot', 'r.visa_type_name_ar_snapshot',
                    'r.visa_type_name_en_snapshot', 'r.service_name_ar_snapshot', 'r.service_name_en_snapshot', 'r.supplier_name_ar_snapshot',
                    'r.supplier_name_en_snapshot', 'r.custom_supplier_name', 'r.requires_transport_route_snapshot', 'r.transport_from', 'r.transport_to',
                    'r.payment_status', 'r.cash_location', 'r.customer_type', 'r.customer_name', 'r.phone', 'r.submission_date', 'r.currency_code',
                    'r.sale_amount', 'r.cost_amount', 'r.initial_notes', 'r.status', 'r.preparation_status', 'r.current_version', 'r.created_at',
                    'c.display_name_ar as creator_name_ar', 'c.display_name_en as creator_name_en']);
            if ($request === null) {
                return null;
            }
            $id = (int) $request->id;
            $version = $database->table('visa_request_versions')->where('visa_request_id', $id)->where('version_number', $request->current_version)
                ->first(['attachment_ids_snapshot', 'locked_at']);
            $ids = $version === null ? [] : json_decode($version->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $request->locked = $version === null || $version->locked_at !== null;
            $request->ready = $version !== null && $this->ready($request, $ids);
            // The initial approval's request notice (D-255): its own version, time and status only, never recipients, payload or
            // errors. Its time is the approval time, independent of any later version.
            $request->request_notice = $database->table('finance_notifications')->where('visa_request_id', $id)->where('event_type', 'request')
                ->first(['record_version', 'status', 'created_at']);
            $request->travelers = $database->table('visa_travelers')->where('visa_request_id', $id)->orderBy('display_order')->pluck('passport_number')->all();
            $request->attachments = $this->files($id, $ids);
            $guard = $database->table('visa_active_review_guards')->where('visa_request_id', $id)->first(['entry_round_id', 'change_request_id']);
            $request->change_request_open = $guard !== null && $guard->change_request_id !== null;
            $request->rounds = $this->rounds($id, $user);
            $request->active_round = null;
            foreach ($request->rounds as $round) {
                if ($guard !== null && (int) $round->id === (int) $guard->entry_round_id) {
                    $request->active_round = $round;
                }
            }
            // D-254: the explicit test release covers exactly the shown pending files: the current version and the open round's
            // proposed file set. The change screen offers the same for an open change proposal.
            $shown = $request->attachments;
            foreach ($request->active_round?->fields ?? [] as $field) {
                $shown = [...$shown, ...($field->proposed_files ?? [])];
            }
            $request->release_ids = $this->releaseOffered() ? $this->releasable($shown) : [];
            unset($request->id);

            return $request;
        });
    }

    /**
     * The complete entry-round history of one request, oldest first, with each selected field's approved value, proposed
     * value and note, catalog names for IDs and actor names. Called only inside an already scoped and authorized read
     * (here and EmployeeVisaRequests); $viewer marks the viewer's own claim. Round IDs never leave the server-rendered page.
     *
     * @return list<object>
     */
    public function rounds(int $requestId, object $viewer): array
    {
        $database = DB::connection('mariadb');
        $name = fn (string $alias): array => ["$alias.display_name_ar as {$alias}_name_ar", "$alias.display_name_en as {$alias}_name_en"];
        $rounds = $database->table('visa_entry_correction_rounds as o')
            ->leftJoin('users as returned', 'returned.id', '=', 'o.returned_by_user_id')
            ->leftJoin('users as claimed', 'claimed.id', '=', 'o.claimed_by_user_id')
            ->leftJoin('users as decided', 'decided.id', '=', 'o.decided_by_user_id')
            ->where('o.visa_request_id', $requestId)->orderBy('o.round_number')
            ->get(['o.id', 'o.round_number', 'o.state', 'o.base_version', 'o.return_reason', 'o.returned_at', 'o.resubmitted_at', 'o.claimed_by_user_id',
                'o.claimed_at', 'o.decided_at', 'o.decision_reason', ...$name('returned'), ...$name('claimed'), ...$name('decided')])->all();
        if ($rounds === []) {
            return [];
        }
        $fields = $database->table('visa_review_fields')->whereIn('entry_round_id', array_column($rounds, 'id'))->orderBy('display_order')
            ->get(['entry_round_id', 'field_key', 'before_value', 'proposed_value', 'reviewer_note'])->groupBy('entry_round_id');
        $snapshots = $database->table('visa_request_versions')->where('visa_request_id', $requestId)->pluck('approved_snapshot', 'version_number')
            ->map(fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR));
        foreach ($rounds as $round) {
            $round->claimed_by_me = $round->claimed_by_user_id !== null && (int) $round->claimed_by_user_id === (int) $viewer->id;
            unset($round->claimed_by_user_id);
            $before = $snapshots[(int) $round->base_version] ?? [];
            // An accepted round's proposal became the next version, whose recorded names are used; otherwise the catalog row's own.
            $after = $round->state === 'accepted' ? ($snapshots[(int) $round->base_version + 1] ?? []) : null;
            $round->fields = [];
            foreach ($fields[$round->id] ?? [] as $row) {
                $field = (object) [
                    'key' => $row->field_key, 'note' => $row->reviewer_note,
                    'before' => json_decode($row->before_value, true, 512, JSON_THROW_ON_ERROR),
                    'proposed_given' => $row->proposed_value !== null,
                    'proposed' => $row->proposed_value === null ? null : json_decode($row->proposed_value, true, 512, JSON_THROW_ON_ERROR),
                ];
                if ($field->key === VisaFileCandidate::FIELD) {
                    $field->before_files = $this->files($requestId, (array) $field->before);
                    $field->proposed_files = $this->files($requestId, (array) $field->proposed);
                } elseif (isset(self::CATALOG[$field->key])) {
                    $field->before_names = $this->names($field->key, $field->before, $before);
                    $field->proposed_names = $this->names($field->key, $field->proposed, $after);
                }
                $round->fields[] = $field;
            }
        }

        return $rounds;
    }

    /**
     * [ar, en, current] for a catalog ID. The recorded name of the version snapshot is used whenever that version holds
     * the ID (current = false). Only an ID no version recorded (a proposal not accepted) falls back to today's catalog
     * name, marked current = true so it is never presented as a historical name. Null without any name.
     *
     * @param  ?array  $snapshot  null when no recorded version holds the value
     */
    public function names(string $field, mixed $id, ?array $snapshot): ?array
    {
        if (! is_int($id)) {
            return null;
        }
        [$table, $prefix] = self::CATALOG[$field];
        if ($snapshot !== null && ($snapshot[$field] ?? null) === $id && isset($snapshot["{$prefix}_name_ar_snapshot"])) {
            return [$snapshot["{$prefix}_name_ar_snapshot"], $snapshot["{$prefix}_name_en_snapshot"] ?? null, false];
        }
        $row = DB::connection('mariadb')->table($table)->where('id', $id)->first(['name_ar', 'name_en']);

        return $row === null ? null : [$row->name_ar, $row->name_en, true];
    }

    /**
     * Queue filter on a visa_requests query aliased r: preparation ready and D-163 exactly as VisaEntryCorrection::assertReady
     * and VisaChangeRequests::assertReady: the current version lists at least one file and every listed ID is an approved,
     * available, not removed file of this request. Files outside the version do not matter.
     */
    public function whereReady(Builder $query): void
    {
        $this->readiness->whereReady($query);
    }

    /**
     * The shared VisaFileReadiness rule (D-163/D-254), read without locks for display only; the command re-checks.
     * $request needs id and preparation_status; called only inside an already scoped and authorized read.
     */
    public function ready(object $request, array $ids): bool
    {
        return $this->readiness->ready($request, $ids, false);
    }

    /**
     * Display rows of listed files in list order, for an already scoped and authorized read: ID (for the scoped download and
     * the test release only), names, type, size, scan state, whether a test release counts now (usable) and whether the file
     * is unscanned. Storage keys and paths never leave the server.
     *
     * @return list<object>
     */
    public function files(int $requestId, array $ids): array
    {
        $rows = $this->readiness->files($requestId, $ids, false);
        $files = [];
        foreach ($ids as $id) {
            $row = is_int($id) ? ($rows[$id] ?? null) : null;
            if ($row !== null) {
                $files[] = (object) ['id' => (int) $row->id, 'original_name' => $row->original_name, 'mime_type' => $row->mime_type,
                    'size_bytes' => (int) $row->size_bytes, 'scan_status' => $row->scan_status, 'removed_at' => $row->removed_at,
                    'context' => $row->attachment_context, 'released' => $this->readiness->released($row), 'usable' => $this->readiness->usable($row),
                    'downloadable' => $this->readiness->usable($row)];
            }
        }

        return $files;
    }

    /**
     * IDs of shown files a head may still release for testing: pending_scan, not removed, not yet released.
     *
     * @param  list<object>  $files  rows from files()
     * @return list<int>
     */
    public function releasable(array $files): array
    {
        $ids = [];
        foreach ($files as $file) {
            if ($file->scan_status === 'pending_scan' && $file->removed_at === null && ! $file->released && ! in_array($file->id, $ids, true)) {
                $ids[] = $file->id;
            }
        }

        return $ids;
    }

    /** Whether the D-254 test release is offered at all (Staging with the exception enabled). */
    public function releaseOffered(): bool
    {
        return $this->readiness->exceptionActive();
    }
}
