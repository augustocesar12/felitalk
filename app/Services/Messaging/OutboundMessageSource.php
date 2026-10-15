<?php

namespace App\Services\Messaging;

enum OutboundMessageSource: string
{
    case Human = 'human';
    case Bot = 'bot';
    case Automation = 'automation';
    case System = 'system';
    case Integration = 'integration';
    case AI = 'ai';
}
