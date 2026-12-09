<?php

namespace App\Messaging\Providers;

use App\Messaging\MessageProvider;
use App\Messaging\OutboundMessage;
use App\Messaging\SendResult;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Sends nothing. Writes the message to storage/logs/messages.log and reports it as sent. */
class StandInProvider implements MessageProvider
{
    public function name(): string
    {
        return 'standin';
    }

    public function send(OutboundMessage $message): SendResult
    {
        $reference = 'standin-'.Str::uuid();

        Log::channel('messages')->info("{$message->channel} to {$message->to}", [
            'reference' => $reference,
            'outbox_id' => $message->id,
            'sender_id' => $message->senderId,
            'subject' => $message->subject,
            'body' => $message->body,
        ]);

        return SendResult::sent($reference);
    }
}
