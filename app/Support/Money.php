<?php

namespace App\Support;

/** Valores monetários em centavos (inteiros), nunca float. */
class Money
{
    /** Formato aceito nos formulários: 1.250.000,50 · 1250000,50 · 1250000. */
    public const INPUT_REGEX = '/^\d{1,3}(\.\d{3})*(,\d{1,2})?$|^\d+(,\d{1,2})?$/';

    public static function toCents(?string $value): ?int
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        [$int, $dec] = array_pad(explode(',', str_replace('.', '', $value), 2), 2, '0');

        return (int) $int * 100 + (int) str_pad(substr($dec, 0, 2), 2, '0');
    }

    public static function input(?int $cents): string
    {
        return $cents === null ? '' : number_format($cents / 100, 2, ',', '.');
    }

    public static function format(?int $cents): string
    {
        return $cents === null ? '—' : 'R$ '.number_format($cents / 100, 2, ',', '.');
    }
}
