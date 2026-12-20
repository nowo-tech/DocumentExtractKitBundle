<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Support;

use Nowo\DocumentExtractKitBundle\Domain\Validation\IbanValidator;

use function array_reverse;
use function count;
use function is_array;
use function is_string;
use function mb_chr;
use function mb_ord;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function str_replace;
use function strlen;
use function strtoupper;
use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * Masks payment card numbers (PANs) in extracted text, in every document type (owner decision Q-DX2-11).
 *
 * The text is read as chains of digit groups joined by a single space or hyphen (`4111 1111 1111 1111 12/26` is the
 * chain `4111 1111 1111 1111 12`). In each chain, every window of whole groups holding 13 to 19 digits that passes the
 * Luhn check is a card number: the longest one from each starting group keeps its last four digits and has the others
 * replaced by `*` (separators kept: `**** **** **** 4242 12/26`). So a card number followed by an expiry date, a CVV,
 * an amount or a date is masked too. Storing a full card number would bring card-data duties; the last four are
 * enough to tell cards apart.
 *
 * A window starts at the first group of a chain, or at a later group after a space; it ends at the last group, or
 * before a space. A window that is only part of its chain must also start with 2 to 6 (the card industries of
 * ISO/IEC 7812), so account numbers, dates and references next to other digits are not taken for cards.
 *
 * Not masked: a chain glued to a letter or an identifier character (`_`, `/`, `.`, `,`, a hyphen after a letter or
 * digit) on the side of the window — invoice numbers, references and end-to-end ids such as `INV-…`, `ES00…AA`; the
 * integer part of a decimal (`….25`); a single group longer than 19 digits; and any part of a valid IBAN, written
 * compact or in groups of four.
 *
 * Before the scan, Unicode decimal digits (`\p{Nd}`: full-width `４`, Arabic-Indic `٤`, Devanagari…) are read as ASCII
 * digits and Unicode dashes between two digits (en and em dash, minus sign, non-breaking hyphen and the other
 * `\p{Pd}`) as `-`, so
 * `４１１１…` and `4111–1111–1111–1111` (4-4-4-4, or any whole-group layout) are masked like their ASCII spellings
 * (ZNT-L5). A text in which a card number was masked is returned in that folded form; any other text is returned
 * unchanged. Stateless.
 */
final class PanMasker
{
    /** A chain of digit groups joined by single spaces or hyphens. */
    private const CHAIN = '/\d+(?:[ -]\d+)*/';

    /** What may not come right before a chain whose first group starts a window. */
    private const GLUED_BEFORE = '/(?:[\p{L}\p{N}_\/.,]|[\p{L}\p{N}]-)$/u';

    /** What may not come right after a chain whose last group ends a window. */
    private const GLUED_AFTER = '/^(?:[\p{L}_\/]|[.,]\p{N}|-\p{L})/u';

    /**
     * Unicode dashes read as `-` between two digits (any script): dash punctuation (en and em dash, non-breaking
     * hyphen…) and the minus sign. A dash next to a letter or a space is kept, so `VISA–4111 …` still reads as a word
     * followed by a card number (ZNT-v-I1).
     */
    private const DASHES = '/(?<=\p{Nd})[\p{Pd}\x{2212}](?=\p{Nd})/u';

    /** A decimal digit that is not ASCII. */
    private const WIDE_DIGIT = '/(?![0-9])\p{Nd}/u';

    /** An IBAN candidate: country, check digits, then groups of up to four alphanumerics (compact or spaced). */
    private const IBAN = '/(?<![\p{L}\p{N}])[A-Z]{2}\d{2}(?: ?[A-Z0-9]{1,4}){3,8}(?![\p{L}\p{N}])/u';

    /**
     * The text with every card number masked.
     */
    public static function text(string $text): string
    {
        $folded = self::folded($text);
        if (preg_match_all('/\d/', $folded) < 13) {
            return $text;
        }
        $protected = self::ibanSpans($folded);
        $masked    = (string) preg_replace_callback(self::CHAIN, static function (array $m) use ($folded, $protected): string {
            [$chain, $offset] = $m[0];

            return strlen($chain) < 13 ? $chain : self::chain($chain, $offset, $folded, $protected);
        }, $folded, -1, $count, PREG_OFFSET_CAPTURE);

        return $masked === $folded ? $text : $masked;
    }

    /**
     * The text with Unicode decimal digits as ASCII digits and Unicode dashes as `-` (ASCII text, and text that is not
     * valid UTF-8, unchanged).
     */
    private static function folded(string $text): string
    {
        if (preg_match('/[^\x00-\x7F]/', $text) !== 1) {
            return $text;
        }
        $dashed = preg_replace(self::DASHES, '-', $text);
        $folded = $dashed === null ? null : preg_replace_callback(self::WIDE_DIGIT, static fn (array $m): string => (string) self::digitValue($m[0]), $dashed);

        return $folded ?? $text;
    }

    /**
     * The value of a Unicode decimal digit. Every `\p{Nd}` range is made of whole runs of ten code points 0 to 9
     * (Unicode stability policy), so the value is the distance to the start of its range, modulo 10.
     */
    private static function digitValue(string $digit): int
    {
        $code  = mb_ord($digit, 'UTF-8');
        $start = $code;
        while (preg_match('/\A\p{Nd}\z/u', mb_chr($start - 1, 'UTF-8')) === 1) {
            --$start;
        }

        return ($code - $start) % 10;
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
     * One chain with its card numbers masked.
     *
     * @param list<array{int, int}> $protected byte ranges of valid IBANs in the text
     */
    private static function chain(string $chain, int $offset, string $text, array $protected): string
    {
        preg_match_all('/\d+/', $chain, $m, PREG_OFFSET_CAPTURE);
        /** @var list<array{string, int}> $groups */
        $groups = $m[0];
        $last   = count($groups) - 1;
        $start  = preg_match(self::GLUED_BEFORE, substr($text, 0, $offset)) !== 1;
        $end    = preg_match(self::GLUED_AFTER, substr($text, $offset + strlen($chain))) !== 1;
        /** @var int<0, max> $i */
        $i = 0;
        while ($i <= $last) {
            $opens = $i === 0 ? $start : $chain[$groups[$i][1] - 1] === ' ';
            $j     = $opens ? self::window($chain, $offset, $groups, $i, $end, $protected) : null;
            if ($j === null) {
                ++$i;
                continue;
            }
            $from  = $groups[$i][1];
            $to    = $groups[$j][1] + strlen($groups[$j][0]);
            $chain = substr($chain, 0, $from) . self::mask(substr($chain, $from, $to - $from)) . substr($chain, $to);
            $i     = $j + 1;
        }

        return $chain;
    }

    /**
     * The last group of the longest card number starting at group `$i`, if any.
     *
     * @param list<array{string, int}> $groups
     * @param int<0, max> $i
     * @param list<array{int, int}> $protected
     *
     * @return int<0, max>|null
     */
    private static function window(string $chain, int $offset, array $groups, int $i, bool $endFree, array $protected): ?int
    {
        $last   = count($groups) - 1;
        $digits = 0;
        $ends   = [];
        for ($j = $i; $j <= $last; ++$j) {
            $digits += strlen($groups[$j][0]);
            if ($digits > 19) {
                break;
            }
            if ($digits >= 13 && ($j === $last ? $endFree : $chain[$groups[$j][1] + strlen($groups[$j][0])] === ' ')) {
                $ends[] = $j;
            }
        }
        $from = $groups[$i][1];
        foreach (array_reverse($ends) as $j) {
            $to     = $groups[$j][1] + strlen($groups[$j][0]);
            $window = substr($chain, $from, $to - $from);
            if (($i > 0 || $j < $last) && ($window[0] < '2' || $window[0] > '6')) {
                continue;
            }
            if (self::overlaps($offset + $from, $offset + $to, $protected) || !self::luhn($window)) {
                continue;
            }

            return $j;
        }

        return null;
    }

    /**
     * Whether a byte range touches a protected range.
     *
     * @param list<array{int, int}> $protected
     */
    private static function overlaps(int $from, int $to, array $protected): bool
    {
        foreach ($protected as [$a, $b]) {
            if ($from < $b && $to > $a) {
                return true;
            }
        }

        return false;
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
