<?php

return [
    'title' => 'Approve the request and send it to finance',
    'help' => 'This locks the current version: after it, the request changes only through a change request. The finance notice is queued for sending and is not sent yet; its delivery appears in finance delivery tracking.',
    'action' => 'Approve the request and send it to finance',
    'approved' => 'Approved by the department head; finance delivery is tracked separately',
    'approved_at' => 'Initially approved as version :version on :time UTC.',
    'notice' => 'Finance notice: :status',
    'notice_statuses' => [
        'queued' => 'Waiting to be sent', 'processing' => 'Sending', 'retry_wait' => 'Waiting for another attempt', 'partial' => 'Delivered to some recipients',
        'delivered' => 'Accepted by the mail server for every recipient', 'failed_attention' => 'Sending failed, needs follow-up', 'unknown' => 'Sending outcome unknown',
        'superseded_by_correction' => 'Replaced by a correction',
    ],
    'done' => 'Request :id was approved (version :version) and its finance notice was queued for sending.',
    'replayed' => 'This approval of request :id was already recorded (version :version); nothing was approved twice.',
    'not_approvable' => 'This request cannot be approved now: it must be submitted with its current version not yet approved.',
    'review_active' => 'An open entry correction or change request must be closed before approval.',
    'stale' => 'The request changed after this page was opened. Reload it and check it again.',
    'not_ready' => 'Approval waits until preparation is ready and every file of the current version is available.',
    'finance_recipients_missing' => 'No finance recipients are set for new requests in this department; nothing was approved.',
    'invalid' => 'The submitted value is not valid.',
    'unknown_field' => 'This field is not accepted.',
    'idempotency_key' => 'The form is not valid. Reload the page and try again.',
    'idempotency_conflict' => 'This form was already used for a different submission. Reload the page.',
];
