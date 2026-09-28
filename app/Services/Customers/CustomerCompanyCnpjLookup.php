<?php

namespace App\Services\Customers;

use App\Support\Cnpj;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

class CustomerCompanyCnpjLookup
{
    /**
     * @return array{legal_name: string, trade_name: ?string, email: ?string, phone: ?string, registration_status: ?string}
     */
    public function lookup(string $cnpj): array
    {
        if (! Cnpj::isValid($cnpj)) {
            throw new InvalidArgumentException('invalid_cnpj');
        }

        $normalized = Cnpj::normalize($cnpj);

        return Cache::remember(
            "customer-company:cnpj:{$normalized}",
            now()->addHours((int) config('services.brasil_api.cnpj_cache_hours', 24)),
            fn (): array => $this->request($normalized),
        );
    }

    /**
     * @return array{legal_name: string, trade_name: ?string, email: ?string, phone: ?string, registration_status: ?string}
     */
    private function request(string $cnpj): array
    {
        try {
            $response = Http::baseUrl(rtrim((string) config('services.brasil_api.base_url'), '/'))
                ->acceptJson()
                ->connectTimeout((int) config('services.brasil_api.connect_timeout', 3))
                ->timeout((int) config('services.brasil_api.timeout', 8))
                ->withoutRedirecting()
                ->get("cnpj/v1/{$cnpj}");
        } catch (ConnectionException) {
            throw new CustomerCompanyCnpjLookupException(CustomerCompanyCnpjLookupException::UNAVAILABLE);
        }

        if ($response->status() === 404) {
            throw new CustomerCompanyCnpjLookupException(CustomerCompanyCnpjLookupException::NOT_FOUND);
        }

        if (! $response->successful()) {
            throw new CustomerCompanyCnpjLookupException(CustomerCompanyCnpjLookupException::UNAVAILABLE);
        }

        $legalName = $this->nullableString($response->json('razao_social'));
        if ($legalName === null) {
            throw new CustomerCompanyCnpjLookupException(CustomerCompanyCnpjLookupException::UNAVAILABLE);
        }

        return [
            'legal_name' => $legalName,
            'trade_name' => $this->nullableString($response->json('nome_fantasia')),
            'email' => $this->nullableString($response->json('email')),
            'phone' => $this->formatPhone($this->nullableString($response->json('ddd_telefone_1'))),
            'registration_status' => $this->nullableString($response->json('descricao_situacao_cadastral')),
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    private function formatPhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return match (strlen($digits)) {
            10 => sprintf('(%s) %s-%s', substr($digits, 0, 2), substr($digits, 2, 4), substr($digits, 6)),
            11 => sprintf('(%s) %s-%s', substr($digits, 0, 2), substr($digits, 2, 5), substr($digits, 7)),
            default => $phone,
        };
    }
}
