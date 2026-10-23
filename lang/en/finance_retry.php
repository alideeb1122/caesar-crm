<?php

return [
    'not_found' => 'This finance notification is not available to you.',
    'unsupported' => 'Manual resending is not available for this kind of finance notification.',
    'superseded' => 'A correction replaced this notification, so it is not resent.',
    'busy' => 'Sending of this notification is still in progress or already queued. Wait for the current result before asking again.',
    'nothing_to_retry' => 'No recipient of this notification has a confirmed failure to resend. Delivered recipients and recipients with an unknown result are never resent.',
    'state_mismatch' => 'The delivery history of this notification is inconsistent, so nothing was queued. Contact technical support.',
    'reason' => 'reason',
    'reason_required' => 'Enter the reason for this exceptional resend.',
    'idempotency_key' => 'The submission key is missing or invalid. Reload the page and try again.',
    'idempotency_conflict' => 'This submission key was already used with different data. Reload the page and try again.',
];
