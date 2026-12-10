<?php

namespace App\Support;

/**
 * Writes a phone number the way the database's messages need it
 * (international, +2557...), whatever way it was typed.
 */
class Phone
{
    /** Country calling codes and the length of a national number without its leading 0. */
    private const COUNTRIES = [
        'TZ' => ['255', 9], 'KE' => ['254', 9], 'UG' => ['256', 9], 'RW' => ['250', 9],
        'BI' => ['257', 8], 'MW' => ['265', 9], 'ZM' => ['260', 9],
    ];

    public static function normalize(?string $raw, ?string $country = 'TZ'): ?string
    {
        $raw = trim((string) $raw);

        if ($raw === '') {
            return null;
        }

        $plus = str_starts_with($raw, '+');
        $digits = preg_replace('/\D+/', '', $raw);

        if ($digits === '') {
            return $raw;
        }

        if ($plus) {
            return '+'.$digits;
        }

        if (str_starts_with($digits, '00')) {
            return '+'.substr($digits, 2);
        }

        [$code, $length] = self::COUNTRIES[strtoupper((string) $country)] ?? [null, null];

        if ($code !== null) {
            if (str_starts_with($digits, '0') && strlen($digits) === $length + 1) {
                return '+'.$code.substr($digits, 1);
            }
            if (strlen($digits) === $length) {
                return '+'.$code.$digits;
            }
            if (str_starts_with($digits, $code) && strlen($digits) === strlen($code) + $length) {
                return '+'.$digits;
            }
        }

        return $raw;      // not recognised: kept as typed
    }
}
