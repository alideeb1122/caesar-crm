<?php

return [
    'forbidden' => 'Only an active visa department head can review visa entries.',
    'not_found' => 'This visa request is not available to you.',
    'unknown_field' => 'This field is not accepted.',
    'invalid' => 'The value is not valid.',
    'required' => 'This field is required.',
    'too_long' => 'The text is too long.',
    'fields_required' => 'Select at least one field to correct.',
    'not_correctable' => 'This field cannot be returned for entry correction.',
    'not_selected' => 'This field was not selected for correction.',
    'stale' => 'This request has changed since the page was loaded. Reload it and try again.',
    'not_editable' => 'Entry correction is available only for a submitted request whose current version is not locked.',
    'review_active' => 'This request already has an open review.',
    'wrong_state' => 'This correction round is not at this step.',
    'claimed_by_other' => 'Another department head is already handling this correction.',
    'claim_required' => 'Start handling this correction before deciding it.',
    'not_ready' => 'The request files are not ready for review. A successful scan or an explicit per-file head release on Staging is required; unscanned Production files remain blocked.',
    'unsupported_history' => 'This request was saved in an older format that entry correction cannot change safely.',
    'historical_value' => 'This saved value does not meet the current rules and was not selected for correction.',
    'idempotency_key' => 'The submission key is missing or invalid. Reload the page and try again.',
    'idempotency_conflict' => 'This submission key was already used with different data. Reload the page and try again.',
];
