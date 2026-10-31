<?php

return [
    'home_pending' => 'You have :count finance notices needing attention. Review the cause before any resend.',
    'home_unavailable' => 'Finance attention notices could not be checked now; this does not mean there are none.',
    'home_open' => 'View finance follow-up',
    'delivery_failed' => 'Finance email not delivered',
    'delivery_failed_summary' => 'The finance email for request :request could not be delivered after every automatic attempt and needs attention.',
    'delivery_unknown' => 'Finance email result unknown',
    'delivery_unknown_summary' => 'The mail server did not confirm whether the finance email for request :request was sent. This is not a confirmed failure and it is not resent; it needs follow-up.',
    'attachment_held' => 'Finance email held by a file',
    'attachment_held_summary' => 'The finance email for request :request cannot be sent because one of its saved files can no longer be used. Nothing was sent; it needs follow-up.',
    'attachment_unavailable' => 'Finance attachment could not be verified',
    'attachment_unavailable_summary' => 'The stored finance attachment for request :request could not be verified. This may be temporary; sending stays on hold until verification. It does not mean the file is damaged or scanned.',
];
