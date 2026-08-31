<?php

namespace App\Services\Payments;

use Illuminate\Support\Str;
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
        $message = Str::lower(Str::ascii((string) ($this->providerMessage ?? $this->getMessage())));

        return match (true) {
            str_contains($message, 'taxid'), str_contains($message, 'cpf'), str_contains($message, 'document') => 'cpf',
            str_contains($message, 'email') => 'email',
            str_contains($message, 'cellphone'), str_contains($message, 'telefone'), str_contains($message, 'phone') => 'phone',
            str_contains($message, 'customer name'), str_contains($message, 'name invalid'), str_contains($message, 'nome') => 'payer_name',
            default => null,
        };
    }

    public function isDeclined(): bool
    {
        $charges = is_array($this->body) ? ($this->body['charges'] ?? []) : [];

        if (collect($charges)->contains(fn ($charge) => is_array($charge) && strtoupper((string) ($charge['status'] ?? '')) === 'DECLINED')) {
            return true;
        }

        $message = Str::lower(Str::ascii((string) ($this->providerMessage ?? $this->getMessage())));

        return str_contains($message, 'declined')
            || str_contains($message, 'recusad')
            || str_contains($message, 'negad');
    }
}
