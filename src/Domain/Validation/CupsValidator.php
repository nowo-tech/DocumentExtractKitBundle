<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Validation;

use function intdiv;
use function preg_match;

/**
 * Control letters of a Spanish supply point code (CUPS): `ES`, 16 digits, 2 control letters and an optional border
 * point (a digit and a letter, `0F`, `1P`). The 16 digits taken as a number N give R = N mod 529; the letters are the
 * table entries of R div 23 and R mod 23. The number fits in a 64-bit integer, so no big-integer extension is needed.
 */
final class CupsValidator
{
    private const LETTERS = 'TRWAGMYFPDXBNJZSQVHLCKE';

    /**
     * Whether a normalised identifier (upper case, no spaces) has the shape of a Spanish CUPS and should be checked.
     */
    public static function looksLike(string $id): bool
    {
        return preg_match('/\AES\d{16}[A-Z]{2}(?:[A-Z0-9]{2})?\z/D', $id) === 1;
    }

    /**
     * Whether a normalised CUPS is valid (shape, border point and control letters).
     */
    public static function isValid(string $cups): bool
    {
        if (preg_match('/\AES(\d{16})([A-Z]{2})(?:\d[A-Z])?\z/D', $cups, $m) !== 1) {
            return false;
        }
        $remainder = (int) $m[1] % 529;

        return self::LETTERS[intdiv($remainder, 23)] . self::LETTERS[$remainder % 23] === $m[2];
    }
}
