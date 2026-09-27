<?php

namespace App\Exceptions;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class StorageQuotaExceededException extends ValidationException
{
    public function __construct(string $field = 'attachment')
    {
        $validator = Validator::make([], []);
        $validator->errors()->add($field, 'A organização atingiu a quota de armazenamento disponível.');

        parent::__construct($validator);
    }
}
