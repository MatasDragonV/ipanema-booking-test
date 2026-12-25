<?php

namespace App\Message;

final readonly class DeliverWebhook
{
    public function __construct(public string $deliveryId)
    {
    }
}
