<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Validation;

use function ctype_digit;
use function intdiv;
use function preg_match;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;

/**
 * Check digits of Spanish tax ids (NIF of a person, NIE of a foreigner, CIF / NIF of a legal entity), with or without
 * the `ES` prefix of an EU VAT number. Other countries' ids are only recognised by shape (`XX` + 2–13 characters) and
 * reported as unverified.
 */
final class TaxIdValidator
{
    /** Result: valid Spanish id. */
    public const VALID = 'valid';

    /** Result: a Spanish id with a wrong check digit or shape. */
    public const INVALID = 'invalid';

    /** Result: a foreign id the bundle cannot verify. */
    public const UNVERIFIED = 'unverified';

    private const LETTERS = 'TRWAGMYFPDXBNJZSQVHLCKE';

    /**
     * Classifies a normalised id (upper case, no separators).
     */
    public static function check(string $id): string
    {
        $spanish = str_starts_with($id, 'ES') ? substr($id, 2) : $id;
        if (strlen($spanish) === 9 && preg_match('/\A[0-9XYZKLM]\d{7}[A-Z]\z/D', $spanish) === 1) {
            return self::nifOrNie($spanish) ? self::VALID : self::INVALID;
        }
        if (strlen($spanish) === 9 && preg_match('/\A[ABCDEFGHJNPQRSUVW]\d{7}[0-9A-J]\z/D', $spanish) === 1) {
            return self::cif($spanish) ? self::VALID : self::INVALID;
        }
        if (!str_starts_with($id, 'ES') && preg_match('/\A[A-Z]{2}[A-Z0-9]{2,13}\z/D', $id) === 1) {
            return self::UNVERIFIED;
        }

        return self::INVALID;
    }

    /**
     * NIF (8 digits + letter; K, L, M prefixes of special NIFs) and NIE (X / Y / Z + 7 digits + letter).
     */
    private static function nifOrNie(string $id): bool
    {
        $first  = $id[0];
        $prefix = strpos('XYZ', $first);
        $number = $prefix !== false ? $prefix . substr($id, 1, 7) : (ctype_digit($first) ? substr($id, 0, 8) : substr($id, 1, 7));

        return self::LETTERS[(int) $number % 23] === $id[8];
    }

    /**
     * CIF: the control is a digit or a letter (J = 0 … A = 1) by the organisation type.
     */
    private static function cif(string $id): bool
    {
        $digits = substr($id, 1, 7);
        $sum    = 0;
        for ($i = 0; $i < 7; ++$i) {
            $n = (int) $digits[$i];
            if ($i % 2 === 0) {
                $n *= 2;
                $n = intdiv($n, 10) + $n % 10;
            }
            $sum += $n;
        }
        $control = (10 - $sum % 10) % 10;
        $letter  = 'JABCDEFGHI'[$control];
        $last    = $id[8];
        if (strpos('PQRSNW', $id[0]) !== false) {
            return $last === $letter;
        }
        if (strpos('ABEH', $id[0]) !== false) {
            return $last === (string) $control;
        }

        return $last === (string) $control || $last === $letter;
    }
}
