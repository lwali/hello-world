<?php

use App\Messaging\Providers\MailProvider;
use App\Messaging\Providers\StandInProvider;

/*
| The message sender is provider-neutral. Each channel names the provider
| that carries it; a provider is a class implementing App\Messaging\MessageProvider.
| Until real providers are chosen (Phase 3), "standin" records the message and
| sends nothing.
*/
return [
    'channels' => [
        'sms' => env('MESSAGING_SMS_PROVIDER', 'standin'),
        'email' => env('MESSAGING_EMAIL_PROVIDER', 'mail'),
        'whatsapp' => env('MESSAGING_WHATSAPP_PROVIDER', 'standin'),
    ],

    'providers' => [
        'standin' => StandInProvider::class,
        'mail' => MailProvider::class,
        // 'africastalking' => App\Messaging\Providers\AfricasTalkingProvider::class,
    ],
];
