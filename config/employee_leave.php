<?php

return [
    // D-110: leave stays on paper at launch. Off unless a later audited administrative activation sets it; while off every
    // leave route answers 404 and no report or reminder reads leave rows. Activation is not a code change.
    'enabled' => env('CRM_EMPLOYEE_LEAVE_ENABLED', false),
];
