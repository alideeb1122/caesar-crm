<?php

return [
    'approved' => 'Earlier initial approval by the department head; finance delivery is tracked separately',
    'approved_at' => 'Initially approved as version :version on :time UTC.',
    'notice' => 'Finance notice: :status',
    'notice_statuses' => [
        'queued' => 'Waiting to be sent', 'processing' => 'Sending', 'retry_wait' => 'Waiting for another attempt', 'partial' => 'Delivered to some recipients',
        'delivered' => 'Accepted by the mail server for every recipient', 'failed_attention' => 'Sending failed, needs follow-up', 'unknown' => 'Sending outcome unknown',
        'superseded_by_correction' => 'Replaced by a correction',
    ],
    'replayed' => 'This approval of request :id was already recorded (version :version); nothing was approved twice.',
    'retired' => 'New requests no longer have an initial approval. The employee sends a status or supplier update, and the head approves it on the change page, which queues a finance notice.',
    'finance_recipients_missing' => 'No finance recipients are set for new requests in this department; nothing was approved.',
    'invalid' => 'The submitted value is not valid.',
    'unknown_field' => 'This field is not accepted.',
    'idempotency_key' => 'The form is not valid. Reload the page and try again.',
    'idempotency_conflict' => 'This form was already used for a different submission. Reload the page.',
];
