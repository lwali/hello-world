<?php

namespace App\Messaging;

/**
 * A provider that can be asked afterwards whether a message reached the phone.
 * The sender asks for each sent SMS the database hands out (claim_delivery_checks).
 */
interface ReportsDelivery
{
    /** What the network said about a message, or null while there is no answer yet. */
    public function delivery(string $providerMessageId): ?DeliveryReport;
}
