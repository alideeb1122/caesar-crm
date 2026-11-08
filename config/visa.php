<?php

return [
    /*
     * S13 amends D-254: on exactly "staging", pending_scan files are usable automatically when this flag is true, without a
     * head's manual release. Scope and byte checks remain at download/send; files stay labelled unscanned, never marked
     * scanned or available. Every other environment, including Production, ignores the exception.
     */
    'unscanned_test_release' => env('VISA_UNSCANNED_TEST_RELEASE', false) === true,
];
