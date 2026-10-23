<?php

namespace App\Visa;

use Illuminate\Contracts\Session\Session;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Read side of the operational change screens (VISA_WORKFLOW_SPEC ب/ج/د/هـ, D-163). The head reads requests of the current
 * department through HeadVisaAccess; the employee reads only own requests of the current department through
 * EmployeeVisaAccess, the same scope VisaChangeRequests commands use. Commands stay in VisaChangeRequests; this class
 * writes nothing and never reads audit payloads, storage keys, hashes, recipients or finance payloads.
 */
final class VisaChangeReviews
{
    public function __construct(
        private readonly HeadVisaAccess $heads,
        private readonly EmployeeVisaAccess $employees,
        private readonly HeadVisaReviews $reviews,
        private readonly VisaEntryCorrectionCandidate $candidate,
        private readonly VisaChangeEligibility $eligibility,
    ) {}

    /** Change requests of the current department waiting for a head, ready files only (D-163), oldest submission first. */
    public function queue(Session $session, int $perPage): LengthAwarePaginator
    {
        $perPage = in_array($perPage, EmployeeVisaRequests::PER_PAGE, true) ? $perPage : 25;

        return $this->heads->asHead($session, fn (object $user): LengthAwarePaginator => DB::connection('mariadb')->table('visa_requests as r')
            ->join('visa_active_review_guards as g', 'g.visa_request_id', '=', 'r.id')
            ->join('visa_change_requests as c', 'c.id', '=', 'g.change_request_id')
            ->leftJoin('users as u', 'u.id', '=', 'c.requested_by_user_id')
            ->where('r.department_id', $user->current_department_id)->where('c.state', 'awaiting_head')
            ->tap($this->reviews->whereReady(...))
            ->orderBy('c.submitted_at')->orderBy('c.id')
            ->select(['r.public_id', 'r.request_mode', 'r.status', 'r.country_name_ar_snapshot', 'r.country_name_en_snapshot', 'r.visa_type_name_ar_snapshot',
                'r.visa_type_name_en_snapshot', 'r.service_name_ar_snapshot', 'r.service_name_en_snapshot', 'r.customer_name',
                'c.submitted_at', 'c.claimed_at', 'u.display_name_ar as creator_name_ar', 'u.display_name_en as creator_name_en',
                DB::raw('c.claimed_by_user_id = '.(int) $user->id.' as claimed_by_me')])
            ->paginate($perPage));
    }

    /** One request of the head's department with its change state and history; null outside the department. */
    public function forHead(Session $session, string $publicId): ?object
    {
        return $this->heads->asHead($session, fn (object $user): ?object => $this->read($user, $publicId, false));
    }

    /** One own request of the employee's department with its change state and history; null for anyone else's. */
    public function forEmployee(Session $session, string $publicId): ?object
    {
        return $this->employees->asEmployee($session, fn (object $user): ?object => $this->read($user, $publicId, true));
    }

    /**
     * Current approved values (form strings come from them), recorded catalog names, the exact file snapshot of the current
     * version with its own metadata, readiness/lock/guard flags, the active change and the complete change history.
     */
    private function read(object $user, string $publicId, bool $creatorOnly): ?object
    {
        $database = DB::connection('mariadb');
        $query = $database->table('visa_requests as r')->leftJoin('users as u', 'u.id', '=', 'r.creator_user_id')
            ->where('r.department_id', $user->current_department_id)->where('r.public_id', $publicId);
        if ($creatorOnly) {
            $query->where('r.creator_user_id', $user->id);
        }
        $request = preg_match('/\AVIS-[0-9]{6,20}\z/', $publicId) !== 1 ? null : $query->first([
            'r.id', 'r.public_id', 'r.status', 'r.preparation_status', 'r.current_version', 'r.customer_name',
            'u.display_name_ar as creator_name_ar', 'u.display_name_en as creator_name_en',
        ]);
        if ($request === null) {
            return null;
        }
        $id = (int) $request->id;
        $version = $database->table('visa_request_versions')->where('visa_request_id', $id)->where('version_number', $request->current_version)
            ->first(['approved_snapshot', 'attachment_ids_snapshot', 'locked_at']);
        // A missing version reads as locked with nothing to change; a present record must decode exactly.
        $snapshot = $version === null ? [] : json_decode($version->approved_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $ids = $version === null ? [] : json_decode($version->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR);
        // Closed for changes unless the current version carries the lock of the first administrative approval (D-255), as the
        // command judges: before that approval the request is corrected through entry correction instead.
        $request->awaiting_initial_approval = $version !== null && $version->locked_at === null;
        $request->locked = $version === null || $version->locked_at === null
            || ! $this->eligibility->initiallyLocked($id, (int) $request->current_version, $version->locked_at);
        $request->ready = $version !== null && $this->reviews->ready($request, $ids);
        $request->files = $this->reviews->files($id, $ids);
        $request->base = $this->values($snapshot, $database->table('visa_travelers')->where('visa_request_id', $id)->orderBy('display_order')->pluck('passport_number')->all());
        $request->base_names = $this->names($snapshot);
        $request->route_snapshot = (int) ($snapshot['requires_transport_route_snapshot'] ?? 0) === 1;
        $guard = $database->table('visa_active_review_guards')->where('visa_request_id', $id)->first(['entry_round_id', 'change_request_id']);
        $request->entry_open = $guard !== null && $guard->entry_round_id !== null;
        $request->changes = $this->history($id, $user);
        $request->active = null;
        foreach ($request->changes as $change) {
            if ($guard !== null && (int) $change->id === (int) $guard->change_request_id) {
                $request->active = $change;
            }
            unset($change->id);
        }
        // For a correction: the previous proposal's complete values, which unflagged fields keep (the resubmit anchor).
        $request->anchor = null;
        if ($request->active !== null && $request->active->state === 'rejected') {
            $latest = end($request->active->proposals);
            $request->anchor = $this->values($latest->snapshot, $latest->passports);
            $request->anchor_names = $this->names($latest->snapshot);
            $request->anchor_files = $this->reviews->files($id, $latest->attachments);
        }
        // D-254: the explicit test release covers the shown pending files: the current version and the open proposal's file set.
        $shown = $request->files;
        if ($request->active !== null && $request->active->proposals !== []) {
            $shown = [...$shown, ...$this->reviews->files($id, end($request->active->proposals)->attachments)];
        }
        $request->release_ids = $this->reviews->releaseOffered() ? $this->reviews->releasable($shown) : [];
        foreach ($request->changes as $change) {
            foreach ($change->proposals as $proposal) {
                unset($proposal->snapshot, $proposal->passports, $proposal->attachments);
            }
        }
        unset($request->id);

        return $request;
    }

    /** Changeable values of a stored snapshot (entry fields plus status); null for an older snapshot shape. */
    private function values(array $snapshot, array $passports): ?array
    {
        try {
            return $this->candidate->base($snapshot, $passports) + ['status' => $snapshot['status'] ?? null];
        } catch (ValidationException) {
            return null;
        }
    }

    /** Recorded catalog names of a snapshot, by field. */
    private function names(array $snapshot): array
    {
        $names = [];
        foreach (array_keys(HeadVisaReviews::CATALOG) as $field) {
            $names[$field] = $this->reviews->names($field, $snapshot[$field] ?? null, $snapshot);
        }

        return $names;
    }

    /**
     * Every change request of one request, oldest first, each with its proposals (oldest first): the recorded rows of each
     * proposal with approved and proposed values, flags and notes, the employee note, actors and decision, the version an
     * approved proposal produced and that version's approved_change finance notification status (null when none exists).
     *
     * @return list<object>
     */
    private function history(int $requestId, object $viewer): array
    {
        $database = DB::connection('mariadb');
        $name = fn (string $alias): array => ["$alias.display_name_ar as {$alias}_name_ar", "$alias.display_name_en as {$alias}_name_en"];
        $changes = $database->table('visa_change_requests as c')
            ->leftJoin('users as claimed', 'claimed.id', '=', 'c.claimed_by_user_id')
            ->where('c.visa_request_id', $requestId)->orderBy('c.id')
            ->get(['c.id', 'c.state', 'c.base_version', 'c.claimed_by_user_id', 'c.claimed_at', ...$name('claimed')])->all();
        if ($changes === []) {
            return [];
        }
        $proposals = $database->table('visa_change_proposals as p')
            ->leftJoin('users as created', 'created.id', '=', 'p.created_by_user_id')
            ->leftJoin('users as decided', 'decided.id', '=', 'p.decided_by_user_id')
            ->whereIn('p.change_request_id', array_column($changes, 'id'))->orderBy('p.proposal_number')
            ->get(['p.id', 'p.change_request_id', 'p.proposal_number', 'p.state', 'p.proposed_snapshot', 'p.traveler_passports_snapshot', 'p.attachment_ids_snapshot', 'p.employee_note',
                'p.submitted_at', 'p.decided_at', 'p.decision_reason', ...$name('created'), ...$name('decided')])->groupBy('change_request_id');
        $ids = $proposals->flatten(1)->pluck('id')->all();
        $fields = $database->table('visa_review_fields')->whereIn('proposal_id', $ids)->orderBy('display_order')
            ->get(['proposal_id', 'field_key', 'before_value', 'proposed_value', 'is_flagged', 'reviewer_note'])->groupBy('proposal_id');
        $versions = $database->table('visa_request_versions')->where('visa_request_id', $requestId)
            ->get(['version_number', 'approved_snapshot', 'source_kind', 'source_id']);
        $snapshots = $versions->mapWithKeys(fn (object $row): array => [(int) $row->version_number => json_decode($row->approved_snapshot, true, 512, JSON_THROW_ON_ERROR)]);
        $produced = $versions->where('source_kind', 'change_proposal')->mapWithKeys(fn (object $row): array => [(int) $row->source_id => (int) $row->version_number]);
        $finance = $database->table('finance_notifications')->where('visa_request_id', $requestId)->where('event_type', 'approved_change')
            ->pluck('status', 'record_version');

        foreach ($changes as $change) {
            $change->claimed_by_me = $change->claimed_by_user_id !== null && (int) $change->claimed_by_user_id === (int) $viewer->id;
            unset($change->claimed_by_user_id);
            $before = $snapshots[(int) $change->base_version] ?? [];
            $change->proposals = [];
            foreach ($proposals[$change->id] ?? [] as $proposal) {
                $proposal->snapshot = json_decode($proposal->proposed_snapshot, true, 512, JSON_THROW_ON_ERROR);
                $proposal->passports = json_decode($proposal->traveler_passports_snapshot, true, 512, JSON_THROW_ON_ERROR);
                $proposal->attachments = json_decode($proposal->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR);
                $proposal->version = $produced[(int) $proposal->id] ?? null;
                $proposal->finance_status = $proposal->version === null ? null : ($finance[$proposal->version] ?? null);
                $proposal->fields = [];
                foreach ($fields[$proposal->id] ?? [] as $row) {
                    $field = (object) [
                        'key' => $row->field_key, 'flagged' => (int) $row->is_flagged === 1, 'note' => $row->reviewer_note,
                        'before' => json_decode($row->before_value, true, 512, JSON_THROW_ON_ERROR),
                        'proposed' => $row->proposed_value === null ? null : json_decode($row->proposed_value, true, 512, JSON_THROW_ON_ERROR),
                    ];
                    if ($field->key === VisaFileCandidate::FIELD) {
                        $field->before_files = $this->reviews->files($requestId, (array) $field->before);
                        $field->proposed_files = $this->reviews->files($requestId, (array) $field->proposed);
                    } elseif (isset(HeadVisaReviews::CATALOG[$field->key])) {
                        // Both sides carry the names recorded with them: the approved version and the proposal's own snapshot.
                        $field->before_names = $this->reviews->names($field->key, $field->before, $before);
                        $field->proposed_names = $this->reviews->names($field->key, $field->proposed, $proposal->snapshot);
                    }
                    $proposal->fields[] = $field;
                }
                unset($proposal->id, $proposal->change_request_id, $proposal->proposed_snapshot, $proposal->traveler_passports_snapshot, $proposal->attachment_ids_snapshot);
                $change->proposals[] = $proposal;
            }
        }

        return $changes;
    }
}
