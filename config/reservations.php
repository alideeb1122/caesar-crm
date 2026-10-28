<?php

return [
    /*
     * S-07-S1-T: the owner's temporary Staging-only exception for the owner's own unscanned air ticket test files, separate from the
     * visa flag. When true AND the application environment is exactly "staging", a current RESERVATIONS head may explicitly
     * release listed pending_scan files of one ticket of the department; released files may be downloaded in scope and attached
     * to the ticket's frozen finance notices, always labelled unscanned. Nothing is marked scanned or available. Any other
     * environment ignores this flag, Production included. Ground transport files never use it.
     */
    'unscanned_test_release' => env('RESERVATION_UNSCANNED_TEST_RELEASE', false) === true,
];
