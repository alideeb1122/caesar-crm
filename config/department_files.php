<?php

return [
    /*
     * FIN-WORKSPACE administrative files (D-210 types, 10MB, scan before access). Files stay pending_scan and unusable until a
     * malware scanner is bound to App\DepartmentFiles\DepartmentFileScanner; nothing here can switch the scan off.
     */
    'max_bytes' => 10485760,

    /*
     * ONLYOFFICE Document Server. Disabled until the live support check (D-161/D-210) passes on the host; enabling it needs the
     * server URL and the shared JWT secret from the host environment only, never from the repository.
     */
    'onlyoffice' => [
        'enabled' => env('DEPARTMENT_FILES_ONLYOFFICE_ENABLED', false) === true,
        'server_url' => env('DEPARTMENT_FILES_ONLYOFFICE_URL'),
        'jwt_secret' => env('DEPARTMENT_FILES_ONLYOFFICE_JWT_SECRET'),
        'session_minutes' => 240,
    ],
];
