<?php

namespace App\Messaging;

/**
 * Something that can carry a message: an SMS gateway, an email service, a
 * WhatsApp provider. To add one, implement this and list it in config/messaging.php.
 */
interface MessageProvider
{
    /** The name recorded against each message, such as "africastalking". */
    public function name(): string;

    /** Carry the message. Return failed(...) or throw when it could not be handed over. */
    public function send(OutboundMessage $message): SendResult;
}
