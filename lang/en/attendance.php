<?php

return [
    'forbidden' => 'Your current account cannot perform this attendance action.',
    'idempotency_invalid' => 'The attempt identifier is invalid. Reload the page.',
    'idempotency_conflict' => 'This attempt identifier was already used for a different action. Check its outcome before trying again.',
    'input_invalid' => 'The attendance request is not valid.',
    'already_open' => 'You already have an open session. End it before starting another one.',
    'overtime_requires_regular' => 'Overtime can only start after a completed regular session for this work day.',
    'overlap' => 'This session would overlap an earlier session.',
    'session_stale' => 'This session is no longer open in the state shown. Reload your attendance status.',
    'session_auto_closed' => 'This session was closed automatically after 24 hours and awaits HR review.',
    'time_invalid' => 'The server time does not allow ending this session now. Reload your attendance status.',
    'range_invalid' => 'Choose valid work dates spanning at most 31 days and a valid page.',
];
