<?php

return [
    /*
     * S-07-S1-T: the owner's temporary Staging-only exception for the owner's own unscanned air ticket test files, separate from the
     * visa flag. When true AND the application environment is exactly "staging", every saved pending_scan air ticket file (new
     * or added by a correction) may be downloaded in scope and sent asynchronously with the ticket's frozen finance notices,
     * always labelled unscanned and only after its actual bytes are verified; no head release is needed (D-262). Nothing is
     * marked scanned or available. Any other environment ignores this flag, Production included. Ground files never use it.
     */
    'unscanned_test_release' => env('RESERVATION_UNSCANNED_TEST_RELEASE', false) === true,

    /*
     * RES-B2-30: private Backblaze B2 storage (S3-compatible API) for reservation attachments only. While enabled, a new file is
     * kept on the private local disk first and moved to the bucket in the background (reservations:attachments-offload); if the
     * local fallback is full it is written to the bucket directly. Every row keeps its own backend, so existing local files stay
     * where they are and readable. Credentials come from the environment, never the repository.
     * `php artisan reservations:attachments-storage-check` tests them with one synthetic object before enabling.
     */
    'b2' => [
        'enabled' => env('RESERVATION_B2_ENABLED', false) === true,
        'key_id' => env('RESERVATION_B2_KEY_ID'),
        'secret' => env('RESERVATION_B2_SECRET'),
        'bucket' => env('RESERVATION_B2_BUCKET'),
        'region' => env('RESERVATION_B2_REGION'),
        'endpoint' => env('RESERVATION_B2_ENDPOINT'),
        // Upper bound of one B2 request; a failure opens the circuit for 15 minutes (ReservationStorageHealth).
        'timeout_seconds' => (int) env('RESERVATION_B2_TIMEOUT_SECONDS', 10),
        // Local fallback spool (files waiting for offload) and the free space it must always leave on the disk.
        'local_cap_bytes' => (int) env('RESERVATION_B2_LOCAL_CAP_BYTES', 5368709120),
        'local_reserve_bytes' => (int) env('RESERVATION_B2_LOCAL_RESERVE_BYTES', 2147483648),
        // Bucket capacity including every version, measured in the background; 0 turns the measurement off.
        'capacity_bytes' => (int) env('RESERVATION_B2_CAPACITY_BYTES', 0),
        'measure_minutes' => (int) env('RESERVATION_B2_MEASURE_MINUTES', 60),
    ],

    /*
     * RES-B2-30: the monthly removal of earlier months' attachment bytes (both backends). Off by default; even when true the
     * command only reports unless run with --execute. Records, messages, sent mail and notices are never touched.
     */
    'attachment_cleanup_enabled' => env('RESERVATION_ATTACHMENT_CLEANUP_ENABLED', false) === true,
];
