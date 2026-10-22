<?php

return [
    // D-146/D-164: delay in seconds before each automatic attempt to one recipient. The first counts from the notification,
    // later ones from the previous confirmed failure. Exactly three attempts; FinanceDelivery refuses any other shape.
    'delivery_delays' => [0, 120, 600],

    // Company language of financial emails, captured into each notification when it is produced (ar or en only).
    'mail_locale' => env('FINANCE_MAIL_LOCALE', 'ar'),
];
