<?php

namespace App\Services\Scheduling;

use RuntimeException;

final class SchedulingIntegrationException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 503)
    {
        parent::__construct($message);
    }
}
