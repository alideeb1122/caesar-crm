<?php

namespace App\Visa;

use App\Finance\FinanceNotifications;
use App\Identity\OwnerSessions;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Read side of the administrative correction screen: the head reads requests of the current department through HeadVisaAccess,
 * the Owner any request through the Owner session, the same scopes VisaAdministrativeCorrection commands use. It writes nothing
 * and returns no storage keys, hashes, recipients or finance payloads. Whether the form is offered is a display hint only; the
 * command re-checks every condition under its locks.
 */
final class VisaAdministrativeCorrectionReads
{
    public function __construct(
        private readonly HeadVisaAccess $heads,
        private readonly OwnerSessions $owners,
        private readonly HeadVisaReviews $reviews,
        private readonly VisaVersionChange $next,
        private readonly FinanceNotifications $finance,
    ) {}

    /** One request of the head's department; null outside it. */
    public function forHead(Session $session, string $publicId): ?object
    {
        return $this->heads->asHead($session, fn (object $user): ?object => $this->read($publicId, (int) $user->current_department_id, true));
    }

    /** One request of any department for the Owner's exception; files are listed without the staff download. */
    public function forOwner(Session $session, string $publicId): ?object
    {
        return $this->owners->transactionAsCurrent($session, fn (): ?object => $this->read($publicId, null, false));
    }

    /**
     * Current approved values and recorded catalog names, the exact file set of the current version, lock/guard/readiness,
     * the finance gate verdict with the latest notice, and the catalog choices offered for a correction.
     */
    private function read(string $publicId, ?int $department, bool $downloads): ?object
    {
        $database = DB::connection('mariadb');
        $query = $database->table('visa_requests as r')->leftJoin('users as u', 'u.id', '=', 'r.creator_user_id')
            ->leftJoin('departments as d', 'd.id', '=', 'r.department_id')->where('r.public_id', $publicId);
        if ($department !== null) {
            $query->where('r.department_id', $department);
        }
        $request = preg_match('/\AVIS-[0-9]{6,20}\z/', $publicId) !== 1 ? null : $query->first([
            'r.id', 'r.public_id', 'r.status', 'r.preparation_status', 'r.current_version', 'r.customer_name',
            'u.display_name_ar as creator_name_ar', 'u.display_name_en as creator_name_en', 'd.name_ar as department_name_ar', 'd.name_en as department_name_en',
        ]);
        if ($request === null) {
            return null;
        }
        $id = (int) $request->id;
        $version = $database->table('visa_request_versions')->where('visa_request_id', $id)->where('version_number', $request->current_version)
            ->first(['approved_snapshot', 'attachment_ids_snapshot', 'locked_at']);
        $snapshot = $version === null ? [] : json_decode($version->approved_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $ids = $version === null ? [] : json_decode($version->attachment_ids_snapshot, true, 512, JSON_THROW_ON_ERROR);
        try {
            $request->base = $this->next->comparable($snapshot, $database->table('visa_travelers')->where('visa_request_id', $id)->orderBy('display_order')->pluck('passport_number')->all());
        } catch (ValidationException) {
            $request->base = null;
        }
        $request->base_names = [];
        foreach (array_keys(HeadVisaReviews::CATALOG) as $field) {
            $request->base_names[$field] = $this->reviews->names($field, $snapshot[$field] ?? null, $snapshot);
        }
        $request->locked = $version !== null && $version->locked_at !== null;
        $request->review_open = $database->table('visa_active_review_guards')->where('visa_request_id', $id)->exists();
        $request->ready = $version !== null && $this->reviews->ready($request, $ids);
        $request->files = $this->reviews->files($id, $ids);
        foreach ($request->files as $file) {
            // The scoped download is a staff route; the Owner has no visa file route.
            $file->downloadable = $downloads && $file->downloadable;
        }
        $gate = $this->finance->correctionGate($id, (int) $request->current_version, false);
        $request->finance = $gate['verdict'];
        $request->notice = $gate['notice'];
        $request->open = $request->base !== null && $request->locked && ! $request->review_open && $request->ready
            && in_array($gate['verdict'], ['delivered', 'failed_attention'], true);
        $request->options = $request->open ? $this->options($snapshot) : [];
        unset($request->id);

        return $request;
    }

    /**
     * Active catalog entries of each kind, plus the request's own recorded entry whatever its status so an unchanged inactive
     * choice stays selectable as itself. Types and services carry their country; the command checks the pairing.
     *
     * @return array<string, list<object>> picker kind => rows
     */
    private function options(array $snapshot): array
    {
        $database = DB::connection('mariadb');
        $kinds = ['country' => 'country_id', 'type' => 'visa_type_id', 'service' => 'service_id', 'supplier' => 'supplier_id'];
        $options = [];
        foreach ($kinds as $kind => $field) {
            $recorded = is_int($snapshot[$field] ?? null) ? $snapshot[$field] : 0;
            $options[$kind] = $database->table(EmployeeVisaRequests::KINDS[$kind])
                ->where(fn ($query) => $query->where('status', 'active')->orWhere('id', $recorded))
                ->orderBy('display_order')->orderBy('id')
                ->get(['id', ...(in_array($kind, ['type', 'service'], true) ? ['country_id'] : []), 'name_ar', 'name_en', 'status'])->all();
        }

        return $options;
    }
}
