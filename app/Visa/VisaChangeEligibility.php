<?php

namespace App\Visa;

use Illuminate\Support\Facades\DB;

/**
 * Whether the current version may still enter the operational change workflow (D-152, S14 replacing the D-255 prerequisite).
 * Two shapes qualify, judged from server rows only:
 * - a new request whose versions were never locked: the creator proposes the first update directly, as in the old flow;
 * - a historical lock written by the head's former first administrative approval: the same request's request notice for
 *   that version, created at exactly the version's locked_at. Those records keep the one change they were opened for.
 * A version locked by an approved change or an administrative correction, or any other lock, stays closed. VisaChangeRequests
 * decides with it under the request row lock; VisaChangeReviews uses it as a display hint.
 */
final class VisaChangeEligibility
{
    public function open(int $requestId, int $version, ?string $lockedAt): bool
    {
        if ($lockedAt === null) {
            // Every lock is kept by the later versions, so an unlocked current version has no locked one before it.
            return ! DB::connection('mariadb')->table('visa_request_versions')->where('visa_request_id', $requestId)->whereNotNull('locked_at')->exists();
        }

        return $this->initiallyLocked($requestId, $version, $lockedAt);
    }

    /** The historical D-255 lock: the request notice of that version written in the same transaction as the lock. */
    private function initiallyLocked(int $requestId, int $version, ?string $lockedAt): bool
    {
        return $lockedAt !== null && DB::connection('mariadb')->table('finance_notifications')->where('visa_request_id', $requestId)
            ->where('event_type', 'request')->where('record_version', $version)->where('created_at', $lockedAt)->exists();
    }
}
