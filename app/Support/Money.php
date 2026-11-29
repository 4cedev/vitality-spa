<?php

namespace App\Support;

/**
 * Money is handled as whole centavos (integers) while calculating,
 * so there are never floating-point rounding errors.
 */
final class Money
{
    public static function cents(string|int|float|null $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function format(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}