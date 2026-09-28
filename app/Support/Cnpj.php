<?php

namespace App\Support;

class Cnpj
{
    public static function normalize(?string $value): string
    {
        return preg_replace('/\D+/', '', (string) $value) ?? '';
    }

    public static function isValid(?string $value): bool
    {
        $digits = self::normalize($value);
        if (strlen($digits) !== 14 || preg_match('/^(\d)\1{13}$/', $digits)) {
            return false;
        }

        return self::digit($digits, 12, [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]) === (int) $digits[12]
            && self::digit($digits, 13, [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]) === (int) $digits[13];
    }

    private static function digit(string $digits, int $length, array $weights): int
    {
        $sum = 0;
        for ($index = 0; $index < $length; $index++) {
            $sum += ((int) $digits[$index]) * $weights[$index];
        }
        $remainder = $sum % 11;

        return $remainder < 2 ? 0 : 11 - $remainder;
    }
}
