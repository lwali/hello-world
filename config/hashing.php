<?php

// The schema accepts argon2id and bcrypt hashes only. argon2id is used where
// this PHP build has it; bcrypt otherwise.
return [
    'driver' => env('HASH_DRIVER', defined('PASSWORD_ARGON2ID') ? 'argon2id' : 'bcrypt'),

    'bcrypt' => [
        'rounds' => env('BCRYPT_ROUNDS', 12),
        'verify' => false,
        'limit' => null,
    ],

    'argon' => [
        'memory' => env('ARGON_MEMORY', 65536),
        'threads' => env('ARGON_THREADS', 1),
        'time' => env('ARGON_TIME', 4),
        'verify' => false,
    ],

    'rehash_on_login' => false,   // done by App\Auth\SignIn on password_hash
];
