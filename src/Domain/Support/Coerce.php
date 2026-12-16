<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Support;

use DateTimeImmutable;

use function checkdate;
use function count;
use function explode;
use function is_float;
use function is_int;
use function is_string;
use function mb_substr;
use function number_format;
use function preg_match;
use function preg_replace;
use function str_contains;
use function str_replace;
use function strlen;
use function strrpos;
use function strtoupper;
use function substr;
use function trim;

/**
 * Tolerant conversion of untrusted engine output (OCR text, a parser, a model answer) into canonical values. Every
 * method returns null for anything it cannot read with certainty: a wrong value is worse than a missing one, because a
 * missing value is flagged for the reviewer.
 */
final class Coerce
{
    /** Longest free text kept from a document field. */
    public const MAX_TEXT = 500;

    /**
     * A decimal from a number or a text in the usual notations: `1234.56`, `1,234.56`, `1.234,56`, `1234,56`,
     * `-12`, `(12.00)` (negative), `12.00-` (negative), a currency sign or code around it.
     */
    public static function decimal(mixed $value): ?Decimal
    {
        if (is_int($value)) {
            return $value > -1_000_000_000_000_000 && $value < 1_000_000_000_000_000 ? Decimal::of((string) $value) : null;
        }
        if (is_float($value)) {
            return is_finite($value) && $value > -1e15 && $value < 1e15 ? Decimal::of(number_format($value, 4, '.', '')) : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $text     = trim((string) preg_replace('/[\s\x{00A0}\x{202F}]|EUR|USD|GBP|€|\$|£/u', '', $value));
        $negative = false;
        if (preg_match('/\A\((.+)\)\z/D', $text, $m) === 1) {
            $text     = $m[1];
            $negative = true;
        }
        if (preg_match('/\A(.+)-\z/D', $text, $m) === 1) {
            $text     = $m[1];
            $negative = !$negative;
        }
        if (preg_match('/\A([+-])(.+)\z/D', $text, $m) === 1) {
            $text     = $m[2];
            $negative = $m[1] === '-' ? !$negative : $negative;
        }
        $normalised = self::separators($text);
        if ($normalised === null || !Decimal::isCanonical($normalised)) {
            return null;
        }
        $decimal = Decimal::of($normalised);

        return $negative ? $decimal->negate() : $decimal;
    }

    /**
     * Normalises the thousands / decimal separators to a plain dot number, or null when ambiguous or malformed.
     */
    private static function separators(string $text): ?string
    {
        if (preg_match('/\A\d[\d.,\']*\z/D', $text) !== 1) {
            return null;
        }
        $text  = str_replace("'", '', $text);
        $dot   = strrpos($text, '.');
        $comma = strrpos($text, ',');
        if ($dot !== false && $comma !== false) {
            // The last separator is the decimal one; the other groups thousands.
            [$decimal, $group] = $dot > $comma ? ['.', ','] : [',', '.'];

            return self::grouped($text, $group, $decimal);
        }
        $separator = $dot !== false ? '.' : ($comma !== false ? ',' : null);
        if ($separator === null) {
            return $text;
        }
        $parts = explode($separator, $text);
        if (count($parts) > 2) {
            // 1.234.567 or 1,234,567: thousands only.
            $other = $separator === '.' ? ',' : '.';

            return self::grouped($text . $other . '0', $separator, $other) === null ? null : str_replace($separator, '', $text);
        }
        // One separator: decimal unless it groups exactly three digits after a short integer part (1.234 / 1,234 stay
        // ambiguous and are read as decimals only with a comma or dot followed by 1, 2 or 4 digits).
        $fraction = $parts[1];
        if (strlen($fraction) === 3) {
            return null;
        }

        return $parts[0] . '.' . $fraction;
    }

    /**
     * Removes `$group` separators (checked to group by three) and turns `$decimal` into a dot.
     *
     * @param non-empty-string $group
     * @param non-empty-string $decimal
     */
    private static function grouped(string $text, string $group, string $decimal): ?string
    {
        $parts = explode($decimal, $text);
        if (count($parts) !== 2) {
            return null;
        }
        $groups = explode($group, $parts[0]);
        foreach ($groups as $i => $digits) {
            if (($i === 0 && ($digits === '' || strlen($digits) > 3)) || ($i > 0 && strlen($digits) !== 3)) {
                return null;
            }
        }

        return str_replace($group, '', $parts[0]) . '.' . $parts[1];
    }

    /**
     * A calendar date as `Y-m-d` from `Y-m-d`, `Ymd`, `d/m/Y`, `d-m-Y`, `d.m.Y`, `d/m/y` (20yy) or an ISO date-time.
     */
    public static function date(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $text = trim($value);
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})(?:[T ][\d:.]+(?:Z|[+-]\d{2}:?\d{2})?)?\z/D', $text, $m) === 1) {
            return self::ymd((int) $m[1], (int) $m[2], (int) $m[3]);
        }
        if (preg_match('/\A(\d{4})(\d{2})(\d{2})\z/D', $text, $m) === 1) {
            return self::ymd((int) $m[1], (int) $m[2], (int) $m[3]);
        }
        if (preg_match('/\A(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4}|\d{2})\z/D', $text, $m) === 1) {
            $year = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];

            return self::ymd($year, (int) $m[2], (int) $m[1]);
        }

        return null;
    }

    /**
     * `Y-m-d` when the date exists.
     */
    private static function ymd(int $year, int $month, int $day): ?string
    {
        if ($year < 1900 || $year > 2199 || !checkdate($month, $day, $year)) {
            return null;
        }

        return (new DateTimeImmutable())->setDate($year, $month, $day)->format('Y-m-d');
    }

    /**
     * Single-line text: control characters removed, white space collapsed, at most `$max` characters; null when empty.
     */
    public static function text(mixed $value, int $max = self::MAX_TEXT): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $text = trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $value));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /**
     * An ISO 4217 code (`EUR`); `€`, `$` and `£` are read as EUR, USD and GBP.
     */
    public static function currency(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $text = strtoupper(trim($value));
        $text = match ($text) {
            '€'     => 'EUR',
            '$'     => 'USD',
            '£'     => 'GBP',
            default => $text,
        };

        return preg_match('/\A[A-Z]{3}\z/D', $text) === 1 ? $text : null;
    }

    /**
     * A tax id or an IBAN as written without separators: upper case, spaces, dots, dashes and slashes removed.
     */
    public static function identifier(mixed $value, int $max = 34): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $text = strtoupper((string) preg_replace('/[\s.\-\/]+/u', '', $value));
        if ($text === '' || strlen($text) > $max || preg_match('/\A[A-Z0-9]+\z/D', $text) !== 1) {
            return null;
        }

        return $text;
    }

    /**
     * The value of a key of an untrusted array, or null.
     *
     * @param array<array-key, mixed> $data
     */
    public static function field(array $data, string $key): mixed
    {
        return $data[$key] ?? null;
    }

    /**
     * Whether the text contains the needle, case-insensitively (ASCII).
     */
    public static function containsWord(string $haystack, string $needle): bool
    {
        return str_contains(strtoupper($haystack), strtoupper($needle));
    }

    /**
     * The first character of a non-empty string.
     */
    public static function head(string $text): string
    {
        return substr($text, 0, 1);
    }
}
