<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Support;

use Nowo\DocumentExtractKitBundle\Domain\Validation\IbanValidator;

use function is_array;
use function is_string;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function str_replace;
use function strlen;
use function strtoupper;
use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * Masks payment card numbers (PANs) in extracted text, in every document type (owner decision Q-DX2-11): every run of
 * 13 to 19 digits, optionally grouped by single spaces or hyphens, that passes the Luhn check keeps its last four
 * digits and has the others replaced by `*` (separators kept: `**** **** **** 4242`). Storing a full card number would
 * bring card-data duties; the last four are enough to tell cards apart.
 *
 * Not masked: a run touching a letter, a digit or an identifier character (`_`, `/`, `.`, a hyphen after a letter or
 * digit) on either side — invoice numbers, references and end-to-end ids such as `INV-…`, `ES00…AA`; a run that is the
 * integer part of a decimal (`….25`); a run longer than 19 digits; and any part of a valid IBAN, written compact or in
 * groups of four. Stateless.
 */
final class PanMasker
{
    /** A digit run of 13–19 digits, single space / hyphen separators, not glued to an identifier. */
    private const RUN = '/(?<![\p{L}\p{N}_\/.,])(?<![\p{L}\p{N}]-)(?<!\p{N} )\d(?:[ -]?\d){12,18}(?![ -]?\p{N})(?![\p{L}_\/])(?![.,]\p{N})(?!-\p{L})/u';

    /** An IBAN candidate: country, check digits, then groups of up to four alphanumerics (compact or spaced). */
    private const IBAN = '/(?<![\p{L}\p{N}])[A-Z]{2}\d{2}(?: ?[A-Z0-9]{1,4}){3,8}(?![\p{L}\p{N}])/u';

    /**
     * The text with every card number masked.
     */
    public static function text(string $text): string
    {
        if (preg_match_all('/\d/', $text) < 13) {
            return $text;
        }
        $protected = self::ibanSpans($text);

        return (string) preg_replace_callback(self::RUN, static function (array $m) use ($protected): string {
            [$run, $offset] = $m[0];
            $end            = $offset + strlen($run);
            foreach ($protected as [$from, $to]) {
                if ($offset < $to && $end > $from) {
                    return $run;
                }
            }

            return self::luhn($run) ? self::mask($run) : $run;
        }, $text, -1, $count, PREG_OFFSET_CAPTURE);
    }

    /**
     * A payload (or any nested array) with every string leaf masked; keys and non-string values are kept.
     *
     * @template K of array-key
     *
     * @param array<K, mixed> $payload
     *
     * @return array<K, mixed>
     */
    public static function payload(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_string($value)) {
                $payload[$key] = self::text($value);
            } elseif (is_array($value)) {
                $payload[$key] = self::payload($value);
            }
        }

        return $payload;
    }

    /**
     * Whether the digits of a run pass the Luhn check.
     */
    public static function luhn(string $run): bool
    {
        $digits = (string) preg_replace('/\D/', '', $run);
        $sum    = 0;
        $double = false;
        for ($i = strlen($digits) - 1; $i >= 0; --$i) {
            $d = (int) $digits[$i];
            if ($double) {
                $d *= 2;
                $d -= $d > 9 ? 9 : 0;
            }
            $sum += $d;
            $double = !$double;
        }

        return $sum % 10 === 0;
    }

    /**
     * Every digit but the last four replaced by `*`.
     */
    private static function mask(string $run): string
    {
        $keep = 4;
        $out  = '';
        for ($i = strlen($run) - 1; $i >= 0; --$i) {
            $c = $run[$i];
            if ($c >= '0' && $c <= '9') {
                $c = $keep > 0 ? $c : '*';
                --$keep;
            }
            $out = $c . $out;
        }

        return $out;
    }

    /**
     * Byte ranges `[from, to)` of the valid IBANs of a text (upper-cased for the check).
     *
     * @return list<array{int, int}>
     */
    private static function ibanSpans(string $text): array
    {
        $upper = strtoupper($text);
        if (preg_match_all(self::IBAN, $upper, $m, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }
        $spans = [];
        foreach ($m[0] as [$candidate, $offset]) {
            // The longest valid IBAN that starts the candidate (a spaced IBAN may be followed by other words).
            for ($len = strlen($candidate); $len >= 15; --$len) {
                $piece = substr($candidate, 0, $len);
                if ($piece[$len - 1] !== ' ' && IbanValidator::isValid(str_replace(' ', '', $piece))) {
                    $spans[] = [$offset, $offset + $len];
                    break;
                }
            }
        }

        return $spans;
    }
}
