<?php

return [
    /*
     * D-254: the owner's temporary Staging-only exception for his own unscanned test files. When true AND the application
     * environment is exactly "staging", a current VISA head may explicitly release listed pending_scan files of one request;
     * released files count as usable for review, approval and finance attachments, always labelled unscanned. Nothing is
     * marked scanned or available. Any other environment ignores this flag, Production included.
     */
    'unscanned_test_release' => env('VISA_UNSCANNED_TEST_RELEASE', false) === true,
];
