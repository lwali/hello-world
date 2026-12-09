<?php

namespace App\Messaging\Providers;

use App\Messaging\MessageProvider;
use App\Messaging\OutboundMessage;
use App\Messaging\SendResult;
use Illuminate\Support\Facades\Mail;

/** Carries email through whichever mailer Laravel is configured with (MAIL_MAILER). */
class MailProvider implements MessageProvider
{
    public function name(): string
    {
        return 'mail:'.config('mail.default');
    }

    public function send(OutboundMessage $message): SendResult
    {
        Mail::raw($message->body, function ($mail) use ($message) {
            $mail->to($message->to)->subject($message->subject ?? config('app.name'));
        });

        return SendResult::sent();
    }
}
