<?php

return [
    'subject' => 'Verify your Caesar CRM recovery email',
    'message' => "Confirm your recovery email using this link: :link\nThe link expires 15 minutes after sending starts and can be used once. If you did not request it, ignore this email.",
    'rejected' => 'Email verification could not be completed. Sign in again or request a new verification link.',
    'throttled' => 'The request limit was reached or a minute has not passed since the previous request. Wait before requesting another link.',
];
