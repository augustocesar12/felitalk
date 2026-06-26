<?php

namespace App\Services\Payments;

use RuntimeException;

class PaymentProviderChargeException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly mixed $body = null,
        public readonly ?string $endpoint = null,
        public readonly ?string $providerMessage = null,
    ) {
        parent::__construct($message);
    }

    public function shouldRetryAutomatically(): bool
    {
        if ($this->status === null) {
            return true;
        }

        if ($this->status >= 500 || in_array($this->status, [408, 409, 425, 429], true)) {
            return true;
        }

        return blank($this->providerMessage);
    }

    public function invalidCustomerField(): ?string
    {
        $message = \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii((string) ($this->providerMessage ?? $this->getMessage())));

        return match (true) {
            str_contains($message, 'taxid'), str_contains($message, 'cpf'), str_contains($message, 'document') => 'cpf',
            str_contains($message, 'email') => 'email',
            str_contains($message, 'cellphone'), str_contains($message, 'telefone'), str_contains($message, 'phone') => 'phone',
            str_contains($message, 'customer name'), str_contains($message, 'name invalid'), str_contains($message, 'nome') => 'payer_name',
            default => null,
        };
    }
}
