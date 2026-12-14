<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Visa attachments (D-147/D-249): private bytes outside the default local root, never served or linked.
        'visa_attachments' => [
            'driver' => 'local',
            'root' => storage_path('app/visa-private'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],

        // Air ticket files (S-04-U2): private bytes only, never served or linked; no scanner or download exists yet.
        'reservation_attachments' => [
            'driver' => 'local',
            'root' => storage_path('app/reservation-private'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],

        // FIN-WORKSPACE administrative files: private bytes under server keys, never served or linked directly.
        'department_files' => [
            'driver' => 'local',
            'root' => storage_path('app/department-files-private'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],

        // FIN-REPORTS official Finance reports: fixed daily/, weekly/ and monthly/ directories under one private root, server
        // keys only, never served or linked directly.
        'finance_reports' => [
            'driver' => 'local',
            'root' => storage_path('app/finance-reports-private'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],

        // HR-WORKSPACE complaint attachments: private bytes under server keys, never served or linked directly; served only
        // through EmployeeComplaints::attachment to the submitter, HR and the Owner.
        'complaint_attachments' => [
            'driver' => 'local',
            'root' => storage_path('app/complaint-attachments-private'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],

        // ARGO-INCIDENT-TICKETS attachments and the exact sent message bytes: private files under server keys, never served
        // or linked directly; attachments are served only through ArgoTickets::attachment to the department's heads.
        'argo_files' => [
            'driver' => 'local',
            'root' => storage_path('app/argo-tickets-private'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
