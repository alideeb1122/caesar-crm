<?php

return [
    /*
     * CAL-GOOGLE-MEET: one dedicated Google organizer account owns every generated Meet. Disabled by default; enabling it needs
     * the OAuth web client of this environment and the expected organizer address from the host environment only, never from
     * the repository. redirect_uri must be the exact callback registered for the client, ending in
     * /owner/calendar/google-meet/callback. organizer_email is compared case-insensitively with the verified Google identity at
     * every connection; another account is refused. Tokens are stored encrypted with APP_KEY (google_meet_connections).
     */
    'enabled' => env('GOOGLE_MEET_ENABLED', false) === true,
    'client_id' => env('GOOGLE_MEET_CLIENT_ID'),
    'client_secret' => env('GOOGLE_MEET_CLIENT_SECRET'),
    'redirect_uri' => env('GOOGLE_MEET_REDIRECT_URI'),
    'organizer_email' => env('GOOGLE_MEET_ORGANIZER_EMAIL'),
];
