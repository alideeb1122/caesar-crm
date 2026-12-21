<?php

// CRM-MOTION-21: the wording of the illustrated states drawn after the approved Flight Atlas V5 reference.
return [
    'code' => 'ERR / :code',
    'code_server' => 'Error :code',
    'back' => 'Previous page',
    'home' => 'Back to home',
    'brands' => ['caesar' => 'Caesar Road', 'argo' => 'Argo'],
    'errors' => [
        '401' => ['title' => 'Boarding pass required', 'text' => 'Sign in first to continue to your workspace.', 'action' => 'Sign in'],
        '403' => ['title' => 'This gate is restricted', 'text' => 'Your account cannot open this page. Contact your administrator if you need access.', 'action' => 'Back to home'],
        '404' => ['title' => 'We went off course', 'text' => 'The link may be outdated, or the page has moved to another address.', 'action' => 'Back to home'],
        '419' => ['title' => 'Your session expired', 'text' => 'Sign in again before you continue. Copy any unsaved data first.', 'action' => 'Sign in'],
        '429' => ['title' => 'A moment before take-off', 'text' => 'We received too many requests. Wait a little, then try again.', 'action' => 'Try again'],
        '500' => ['title' => 'Something went wrong with the request', 'text' => 'Check the operations log to confirm the status of your request before sending it again.', 'action' => 'Back to home'],
        '502' => ['title' => 'The service could not be reached', 'text' => 'No valid response came from the connected service. Refresh the page in a little while.', 'action' => 'Refresh the page'],
        '503' => ['title' => 'The runway is closed for now', 'text' => 'The service is unavailable at the moment. Please come back shortly.', 'action' => 'Check the service'],
        '504' => ['title' => 'The station replied too late', 'text' => 'The wait timed out. Check the status of the request before sending it again.', 'action' => 'Back to home'],
        '4xx' => ['title' => 'The request could not be completed', 'text' => 'This page could not be opened with the current request.', 'action' => 'Back to home'],
        '5xx' => ['title' => 'Something went wrong with the request', 'text' => 'Check the status of your request before sending it again.', 'action' => 'Back to home'],
    ],
    'offline' => ['title' => 'We lost the signal', 'text' => 'Check your internet connection, then try again.', 'action' => 'Check connection', 'still' => 'Still offline.'],
    'login' => ['title' => 'Preparing your journey', 'text' => 'Loading your workspace…'],
];
