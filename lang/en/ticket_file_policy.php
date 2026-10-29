<?php

// D-262: the Staging-only unscanned test file mode of air tickets, shown only while the exception is active.
return [
    'files_note' => 'Staging test mode: saved files are not scanned. They are stored privately, can be downloaded here labelled unscanned, and are sent to finance automatically, also labelled unscanned, after their bytes are verified. This never applies in Production.',
    'file_unscanned' => 'Unscanned — Staging test file',
    'waiting_files' => 'Saved and being prepared: it is sent automatically in the background once its files are verified; it has not been sent yet.',
];
