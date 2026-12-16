<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Validation;

use function ord;
use function preg_match;
use function strlen;
use function substr;

/**
 * IBAN check digits (ISO 13616, mod 97 = 1) and the Spanish length (24). The number is checked piecewise, so no
 * big-integer extension is needed.
 */
final class IbanValidator
{
    /**
     * Whether a normalised IBAN (upper case, no spaces) is valid.
     */
    public static function isValid(string $iban): bool
    {
        if (preg_match('/\A[A-Z]{2}\d{2}[A-Z0-9]{11,30}\z/D', $iban) !== 1) {
            return false;
        }
        if (substr($iban, 0, 2) === 'ES' && strlen($iban) !== 24) {
            return false;
        }
        $rearranged = substr($iban, 4) . substr($iban, 0, 4);
        $remainder  = 0;
        $length     = strlen($rearranged);
        for ($i = 0; $i < $length; ++$i) {
            $char  = $rearranged[$i];
            $value = $char >= 'A' ? (string) (ord($char) - 55) : $char;
            for ($j = 0, $n = strlen($value); $j < $n; ++$j) {
                $remainder = ($remainder * 10 + (int) $value[$j]) % 97;
            }
        }

        return $remainder === 1;
    }
}
