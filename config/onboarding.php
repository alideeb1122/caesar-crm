<?php

return [
    // Restricted local development only; not first-login or live-delivery readiness.
    'http_enabled' => env('CRM_LOCAL_ONBOARDING_HTTP', false),
];
