<?php

namespace App\Services\Releases;

/**
 * The codes stores identify music by: ISRC for a recording, ISWC for the
 * written work and UPC (or EAN) for a release. Codes are kept without
 * separators, upper case.
 */
class StoreCodes
{
    public const ISRC = 'isrc';

    public const ISWC = 'iswc';

    public const UPC = 'upc';

    /**
     * The code with spaces, dashes and dots taken out, or null when empty.
     */
    public static function normalize(?string $code): ?string
    {
        $code = strtoupper(preg_replace('/[\s.\-]/', '', (string) $code));

        return $code === '' ? null : $code;
    }

    /**
     * Whether the code is a well formed code of this kind.
     */
    public static function valid(string $kind, ?string $code): bool
    {
        $code = self::normalize($code);

        if ($code === null) {
            return false;
        }

        return match ($kind) {
            self::ISRC => (bool) preg_match('/^[A-Z]{2}[A-Z0-9]{3}\d{7}$/', $code),
            self::ISWC => (bool) preg_match('/^T\d{10}$/', $code) && self::iswcChecks($code),
            self::UPC => (bool) preg_match('/^\d{12,13}$/', $code) && self::gtinChecks($code),
            default => false,
        };
    }

    /**
     * ISWC check digit: 1 plus each of the nine digits times its place, mod 10.
     */
    protected static function iswcChecks(string $code): bool
    {
        $sum = 1;

        for ($i = 1; $i <= 9; $i++) {
            $sum += $i * (int) $code[$i];
        }

        return (10 - $sum % 10) % 10 === (int) $code[10];
    }

    /**
     * GTIN check digit: digits weighted 3 and 1 from the right, mod 10.
     */
    protected static function gtinChecks(string $code): bool
    {
        $digits = array_reverse(str_split(substr($code, 0, -1)));
        $sum = 0;

        foreach ($digits as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int) substr($code, -1);
    }
}
