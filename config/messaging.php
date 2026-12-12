<?php

use App\Messaging\Providers\EskiProvider;
use App\Messaging\Providers\MailProvider;
use App\Messaging\Providers\StandInProvider;

/*
| The message sender is provider-neutral. Each channel names the provider
| that carries it; a provider is a class implementing App\Messaging\MessageProvider.
| "standin" records the message and sends nothing; "eski" sends SMS through
| Eski SMS (its key and sender name are in config/services.php).
*/
return [
    'channels' => [
        'sms' => env('MESSAGING_SMS_PROVIDER', 'standin'),
        'email' => env('MESSAGING_EMAIL_PROVIDER', 'mail'),
        'whatsapp' => env('MESSAGING_WHATSAPP_PROVIDER', 'standin'),
    ],

    /*
    | A test copy must never text real members. When MESSAGING_SMS_ONLY_TO lists
    | phone numbers (comma separated, as 2557...), an SMS to any other number is
    | handed to the stand-in instead of the real provider. Leave it empty on the
    | live server. MESSAGING_SMS_TEST_NUMBER is where `php artisan sms:test` sends.
    */
    'sms_only_to' => array_values(array_filter(array_map('trim', explode(',', (string) env('MESSAGING_SMS_ONLY_TO', ''))))),
    'sms_test_number' => env('MESSAGING_SMS_TEST_NUMBER'),

    'providers' => [
        'standin' => StandInProvider::class,
        'mail' => MailProvider::class,
        'eski' => EskiProvider::class,
    ],
];
