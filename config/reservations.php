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
];
