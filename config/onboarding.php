<?php

return [
    // Restricted local development only; not first-login or live-delivery readiness.
    'http_enabled' => env('CRM_LOCAL_ONBOARDING_HTTP', false),
    // Registration is not activation: deployment must explicitly verify and enable these later.
    'staging_http_enabled' => env('CRM_STAGING_IDENTITY_HTTP', false),
    'staging_host' => env('CRM_STAGING_IDENTITY_HOST'),
];
