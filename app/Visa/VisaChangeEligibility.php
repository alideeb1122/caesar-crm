<?php

namespace App\Visa;

use Illuminate\Support\Facades\DB;

/**
 * Whether a locked current version may still enter the operational change workflow (D-152/D-255). Only the lock written by
 * the head's first administrative approval qualifies: the same request's request notice for that version, created at exactly
 * the version's locked_at. A version locked by an approved change, or any other lock, stays closed. The proof is server rows
 * only. VisaChangeRequests decides with it under the request row lock; VisaChangeReviews uses it as a display hint.
 */
final class VisaChangeEligibility
{
    public function initiallyLocked(int $requestId, int $version, ?string $lockedAt): bool
    {
        return $lockedAt !== null && DB::connection('mariadb')->table('finance_notifications')->where('visa_request_id', $requestId)
            ->where('event_type', 'request')->where('record_version', $version)->where('created_at', $lockedAt)->exists();
    }
}
