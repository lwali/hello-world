<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Eski SMS (https://eskisms.com/docs). The key is made in Eski's dashboard under
    // "API Keys". ESKI_SENDER_ID is the approved sender name used when a church has
    // none of its own approved.
    'eski' => [
        'base_url' => env('ESKI_BASE_URL', 'https://eskisms.com/api/v3'),
        'token' => env('ESKI_API_TOKEN'),
        'sender_id' => env('ESKI_SENDER_ID'),
        'timeout' => env('ESKI_TIMEOUT', 20),
        // the time zone of the Eski account: its delivery receipts are written in it
        'timezone' => env('ESKI_TIMEZONE', 'Africa/Dar_es_Salaam'),
    ],

];
