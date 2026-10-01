<?php

return [
    // Bcrypt truncates at 72 bytes; Arabic passphrases must retain every byte.
    'driver' => 'argon2id',
    'argon' => [
        'memory' => 65536,
        'threads' => 1,
        'time' => 4,
        'verify' => true,
    ],
    'rehash_on_login' => true,
];
