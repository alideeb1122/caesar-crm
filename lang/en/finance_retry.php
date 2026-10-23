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
    'accepted' => 'The resend request was accepted. Only recipients with a confirmed failure will be sent again; this is not a delivery confirmation.',
    'replayed' => 'This resend request was already accepted earlier, so no new request was made. Check the delivery tracking for the current result.',
    'forbidden' => 'You are not allowed to resend finance notifications.',
    'invalid' => 'The resend request was not accepted. Review the messages and try again.',
    'uncertain' => 'The result of this resend request is not known. Do not change anything: try the same request again later or check the delivery tracking.',
];
