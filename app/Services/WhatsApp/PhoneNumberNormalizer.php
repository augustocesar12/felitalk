<?php

namespace App\Services\WhatsApp;

use InvalidArgumentException;

class PhoneNumberNormalizer
{
    public function normalize(string $phone): string
    {
        $trimmed = trim($phone);
        $hasExplicitCountryCode = str_starts_with($trimmed, '+');
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        $countryCode = preg_replace('/\D+/', '', (string) config('services.evolution_go.default_country_code', '55')) ?? '';
        $localLengths = array_map('intval', (array) config('services.evolution_go.local_number_lengths', [10, 11]));

        if (! $hasExplicitCountryCode && in_array(strlen($digits), $localLengths, true)) {
            $digits = $countryCode.$digits;
        }

        $minimum = (int) config('services.evolution_go.phone_min_digits', 12);
        $maximum = (int) config('services.evolution_go.phone_max_digits', 15);

        if (! ctype_digit($digits) || strlen($digits) < $minimum || strlen($digits) > $maximum) {
            throw new InvalidArgumentException('Informe um telefone válido com DDD e código do país.');
        }

        return $digits;
    }
}
