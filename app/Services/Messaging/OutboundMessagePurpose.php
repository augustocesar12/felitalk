<?php

namespace App\Services\Messaging;

enum OutboundMessagePurpose: string
{
    case Conversation = 'conversation';
    case Routing = 'routing';
    case Greeting = 'greeting';
    case Status = 'status';
    case Notification = 'notification';
    case Transactional = 'transactional';
    case Campaign = 'campaign';
    case Template = 'template';
}
