<?php

return [
    /*
     * FIN-WORKSPACE administrative files (D-210 types, 10MB, scan before access). Files stay pending_scan and unusable until a
     * malware scanner is bound to App\DepartmentFiles\DepartmentFileScanner.
     */
    'max_bytes' => 10485760,

    /*
     * D-282: the owner's Staging-only exception while no scanner is chosen. Off by default and effective only when APP_ENV is
     * exactly "staging" (DepartmentFileReadiness); Production ignores it. Versions stored while it is active are marked
     * unscanned and usable, labelled unscanned everywhere, never marked clean; versions stored before it stay behind the
     * scan, and switching it off makes the unscanned ones unusable again. Not a production setting: see FIN_ADMIN_FILES.md.
     */
    'unscanned_staging' => env('DEPARTMENT_FILES_UNSCANNED_STAGING', false) === true,

    /*
     * ONLYOFFICE Document Server. Disabled until the live support check (D-161/D-210) passes on the host; enabling it needs the
     * HTTPS server URL and the shared JWT secret from the host environment only, never from the repository. source_minutes
     * bounds the signed document URL handed to the server on each editor open; the callback URL stays valid for the session
     * plus one day so that a save on close after a long session is still accepted.
     */
    'onlyoffice' => [
        'enabled' => env('DEPARTMENT_FILES_ONLYOFFICE_ENABLED', false) === true,
        'server_url' => env('DEPARTMENT_FILES_ONLYOFFICE_URL'),
        'jwt_secret' => env('DEPARTMENT_FILES_ONLYOFFICE_JWT_SECRET'),
        'session_minutes' => 240,
        'source_minutes' => 10,
    ],
];
