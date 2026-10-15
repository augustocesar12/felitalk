<?php

namespace App\Services\Messaging;

enum OutboundFailureClass: string
{
    case Definitive = 'definitive_failure';
    case Transient = 'transient_retryable';
    case Uncertain = 'delivery_uncertain';
}
