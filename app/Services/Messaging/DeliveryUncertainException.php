<?php

namespace App\Services\Messaging;

use RuntimeException;

final class DeliveryUncertainException extends RuntimeException
{
    public function __construct(public readonly int $messageId)
    {
        parent::__construct('Outbound delivery outcome requires reconciliation.');
    }
}
