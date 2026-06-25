<?php

namespace App\Support;

class BrazilianMoney
{
    public static function format(?int $amountInCents): string
    {
        return 'R$ ' . number_format(((int) $amountInCents) / 100, 2, ',', '.');
    }

    public static function formatInput(null|string|int|float $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return number_format(((int) $value) / 100, 2, ',', '.');
    }

    public static function parseToCents(null|string|int|float $value): int
    {
        if ($value === null) {
            return 0;
        }

        $normalized = trim((string) $value);

        if ($normalized === '') {
            return 0;
        }

        $normalized = preg_replace('/[^\d,\.]/', '', $normalized) ?? '';

        if ($normalized === '') {
            return 0;
        }

        if (str_contains($normalized, ',')) {
            $normalized = str_replace('.', '', $normalized);
            $normalized = str_replace(',', '.', $normalized);
        }

        if (! is_numeric($normalized)) {
            return 0;
        }

        return (int) round(((float) $normalized) * 100);
    }
}
