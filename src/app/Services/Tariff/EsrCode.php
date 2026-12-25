<?php

namespace App\Services\Tariff;

/**
 * ЕСР (Единая сетевая разметка) station code helpers.
 *
 * A station has 5 significant digits + 1 check digit = 6-digit ЕСР code.
 * Check digit = (Σ digit_i · weight_i) mod 11, weights 1..5; if result == 10,
 * recompute with weights 3..7; if still 10 → 0.
 * Verified against reference data (e.g. 67040→670403, 70000→700007, 15480→154800).
 */
class EsrCode
{
    public static function checkDigit(int $code5): int
    {
        $digits = str_split(str_pad((string) $code5, 5, '0', STR_PAD_LEFT));

        $sum = 0;
        foreach ($digits as $i => $d) {
            $sum += (int) $d * ($i + 1);   // weights 1..5
        }
        $r = $sum % 11;
        if ($r < 10) {
            return $r;
        }

        $sum = 0;
        foreach ($digits as $i => $d) {
            $sum += (int) $d * ($i + 3);   // weights 3..7
        }
        $r = $sum % 11;

        return $r < 10 ? $r : 0;
    }

    /** 5-digit internal code → 6-digit ЕСР code. */
    public static function toEsr(int $code5): int
    {
        return $code5 * 10 + self::checkDigit($code5);
    }

    /** Any input → 5-digit internal code (drops check digit if 6-digit ЕСР given). */
    public static function toInternal(int $code): int
    {
        return $code >= 100000 ? intdiv($code, 10) : $code;
    }

    /** True if a 6-digit code has a valid ЕСР check digit. */
    public static function isValidEsr(int $code6): bool
    {
        if ($code6 < 100000 || $code6 > 999999) {
            return false;
        }
        return ($code6 % 10) === self::checkDigit(intdiv($code6, 10));
    }
}
