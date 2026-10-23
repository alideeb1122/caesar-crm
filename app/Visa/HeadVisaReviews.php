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

    public function __construct(private readonly HeadVisaAccess $access) {}

    /** Ready submitted requests of the current department, newest first, with their open-review stage (D-094 page sizes). */
    public function queue(Session $session, int $perPage): LengthAwarePaginator
    {
        $perPage = in_array($perPage, EmployeeVisaRequests::PER_PAGE, true) ? $perPage : 25;

        return $this->access->asHead($session, fn (object $user): LengthAwarePaginator => DB::connection('mariadb')->table('visa_requests as r')
            ->leftJoin('visa_active_review_guards as g', 'g.visa_request_id', '=', 'r.id')
            ->leftJoin('visa_entry_correction_rounds as e', 'e.id', '=', 'g.entry_round_id')
            ->leftJoin('users as c', 'c.id', '=', 'r.creator_user_id')
            ->where('r.department_id', $user->current_department_id)->where('r.status', 'submitted')
            ->tap($this->whereReady(...))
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
            $request->locked = $version === null || $version->locked_at !== null;
            $request->ready = $version !== null && $this->ready($request, json_decode($version->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR));
            // The initial approval's request notice (D-255): its own version, time and status only, never recipients, payload or
            // errors. Its time is the approval time, independent of any later version.
            $request->request_notice = $database->table('finance_notifications')->where('visa_request_id', $id)->where('event_type', 'request')
                ->first(['record_version', 'status', 'created_at']);
            $request->travelers = $database->table('visa_travelers')->where('visa_request_id', $id)->orderBy('display_order')->pluck('passport_number')->all();
            $request->attachments = $database->table('visa_attachments')->where('visa_request_id', $id)->whereNull('removed_at')
                ->orderBy('id')->get(['original_name', 'mime_type', 'size_bytes', 'scan_status'])->all();
            $guard = $database->table('visa_active_review_guards')->where('visa_request_id', $id)->first(['entry_round_id', 'change_request_id']);
            $request->change_request_open = $guard !== null && $guard->change_request_id !== null;
            $request->rounds = $this->rounds($id, $user);
            $request->active_round = null;
            foreach ($request->rounds as $round) {
                if ($guard !== null && (int) $round->id === (int) $guard->entry_round_id) {
                    $request->active_round = $round;
                }
            }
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
                if (isset(self::CATALOG[$field->key])) {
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
        $query->where('r.preparation_status', 'ready')
            ->whereExists(fn (Builder $version) => $version->from('visa_request_versions as v')->whereColumn('v.visa_request_id', 'r.id')
                ->whereColumn('v.version_number', 'r.current_version')->whereRaw('JSON_LENGTH(v.attachment_ids_snapshot) > 0')
                ->whereRaw("NOT EXISTS (SELECT 1 FROM JSON_TABLE(v.attachment_ids_snapshot, '$[*]' COLUMNS (attachment_id BIGINT UNSIGNED PATH '$')) AS listed
                    LEFT JOIN visa_attachments AS f ON f.id = listed.attachment_id AND f.visa_request_id = r.id
                    WHERE f.id IS NULL OR f.attachment_context <> 'approved' OR f.scan_status <> 'available' OR f.removed_at IS NOT NULL)"));
    }

    /**
     * Same rule as VisaEntryCorrection::assertReady (D-163), read without locks for display only; the command re-checks.
     * $request needs id and preparation_status; called only inside an already scoped and authorized read.
     */
    public function ready(object $request, array $ids): bool
    {
        if ($request->preparation_status !== 'ready' || $ids === []) {
            return false;
        }
        $rows = DB::connection('mariadb')->table('visa_attachments')->whereIn('id', $ids)->where('visa_request_id', $request->id)
            ->get(['attachment_context', 'scan_status', 'removed_at']);

        return $rows->count() === count(array_unique($ids))
            && $rows->every(fn (object $file): bool => $file->attachment_context === 'approved' && $file->scan_status === 'available' && $file->removed_at === null);
    }
}
