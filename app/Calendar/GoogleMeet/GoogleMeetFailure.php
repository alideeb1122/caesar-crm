<?php

namespace App\Calendar\GoogleMeet;

use RuntimeException;

/**
 * A Google step that did not complete, with one stable reason code that may be stored, logged and shown. The message never
 * holds a token, code, response body or URL.
 */
final class GoogleMeetFailure extends RuntimeException
{
    public const REASONS = [
        'disabled', 'not_connected', 'reauth_required', 'organizer_mismatch', 'scope_missing', 'identity_invalid',
        'google_unavailable', 'google_rejected', 'invalid_response', 'conference_failed', 'remote_missing',
    ];

    public function __construct(public readonly string $reason, public readonly ?int $status = null)
    {
        parent::__construct('Google Meet step failed: '.$reason);
    }
}
