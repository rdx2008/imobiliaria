<?php

namespace App\Support;

/** Telefones brasileiros em E.164 (+55DDDNUMERO). */
class Phone
{
    public static function normalize(?string $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        if ($digits === '') {
            return null;
        }

        if (strlen($digits) >= 12 && str_starts_with($digits, '55')) {
            $digits = substr($digits, 2);
        }

        return '+55'.ltrim($digits, '0');
    }

    public static function format(?string $e164): string
    {
        if (! $e164 || ! preg_match('/^\+55(\d{2})(\d{4,5})(\d{4})$/', $e164, $m)) {
            return (string) $e164;
        }

        return '('.$m[1].') '.$m[2].'-'.$m[3];
    }
}
