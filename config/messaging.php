<?php

use App\Messaging\Providers\EskiProvider;
use App\Messaging\Providers\MailProvider;
use App\Messaging\Providers\StandInProvider;
use App\Messaging\Providers\WhatsAppCloudProvider;

$phones = fn (string $list) => array_values(array_filter(array_map('trim', explode(',', $list))));

/*
| The message sender is provider-neutral. Each channel names the provider
| that carries it; a provider is a class implementing App\Messaging\MessageProvider.
| "standin" records the message and sends nothing; "eski" sends SMS through
| Eski SMS and "meta" sends WhatsApp through Meta's WhatsApp Cloud API (their
| keys are in config/services.php).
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
    |
    | WhatsApp is held back the same way by MESSAGING_WHATSAPP_ONLY_TO; when that
    | line is not in .env at all, the SMS list holds for WhatsApp too.
    | `php artisan whatsapp:test` sends to MESSAGING_WHATSAPP_TEST_NUMBER, or to
    | the SMS test number.
    */
    'sms_only_to' => $phones((string) env('MESSAGING_SMS_ONLY_TO', '')),
    'sms_test_number' => env('MESSAGING_SMS_TEST_NUMBER'),
    'whatsapp_only_to' => $phones((string) env('MESSAGING_WHATSAPP_ONLY_TO', (string) env('MESSAGING_SMS_ONLY_TO', ''))),
    'whatsapp_test_number' => env('MESSAGING_WHATSAPP_TEST_NUMBER', env('MESSAGING_SMS_TEST_NUMBER')),

    'providers' => [
        'standin' => StandInProvider::class,
        'mail' => MailProvider::class,
        'eski' => EskiProvider::class,
        'meta' => WhatsAppCloudProvider::class,
    ],
];
