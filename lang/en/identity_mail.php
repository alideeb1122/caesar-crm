<?php

return [
    'brand' => 'Caesar Road',
    'workspace' => 'Team workspace',
    'automatic' => 'An automated message from Caesar Road. Never reply with your password or recovery codes.',
    'fallback' => 'If the button does not work, copy this link and open it in your browser:',
    'verification' => [
        'title' => 'One last step to verify your email',
        'intro' => 'Verify your recovery email to complete account setup and protect your access to the workspace.',
        'action' => 'Verify email',
        'hint' => 'This link expires 15 minutes after sending starts and can be used once.',
        'security' => 'If you did not request verification, ignore this email and do not share the link.',
    ],
    'reset' => [
        'title' => 'Restore access to your account',
        'intro' => 'We received a request to reset your password. Open the secure page to choose a new password.',
        'action' => 'Reset password',
        'hint' => 'This link expires 15 minutes after sending starts and can be used once. Owner accounts also require an unused backup recovery code.',
        'security' => 'Did not request this? Ignore this email. Your current password will not change.',
    ],
    'notice' => [
        'title' => 'Your account password has changed',
        'intro' => 'Your password reset is complete and all sign-in sessions have ended. You can sign in again with your new password.',
        'hint' => 'This is a security notice only. You do not need to share a code or password.',
        'security' => 'If you did not make this change, contact company management immediately.',
    ],
    'change_notice' => [
        'title' => 'Your account password has changed',
        'intro' => 'You changed your password from inside your account and all sign-in sessions have ended. Sign in again with your new password.',
        'hint' => 'This is a security notice only. You do not need to share a code or password.',
        'security' => 'If you did not make this change, contact company management immediately.',
    ],
];
