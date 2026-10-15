<?php

namespace App\Services\Messaging;

enum OutboundMessagePriority: string
{
    case Critical = 'critical';
    case High = 'high';
    case Normal = 'normal';
    case Low = 'low';
}
