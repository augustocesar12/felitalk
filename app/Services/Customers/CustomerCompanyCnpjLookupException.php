<?php

namespace App\Services\Customers;

use RuntimeException;

class CustomerCompanyCnpjLookupException extends RuntimeException
{
    public const NOT_FOUND = 'not_found';

    public const UNAVAILABLE = 'unavailable';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
