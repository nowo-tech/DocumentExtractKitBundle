<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Support;

use InvalidArgumentException;

use function abs;
use function intdiv;
use function preg_match;
use function str_pad;
use function strlen;
use function substr;

use const STR_PAD_LEFT;

/**
 * An exact decimal number with four fractional digits, held as an integer of ten-thousandths (no float rounding in
 * sums, tax checks or balances). Amounts are exported with two decimals, quantities, unit prices and rates with up to
 * four. The range is about ±9.2 × 10^14, far above any document amount; the parser refuses anything longer.
 */
final readonly class Decimal
{
    /** Units per one. */
    public const SCALE = 10000;

    /**
     * @param int $units the value times {@see self::SCALE}
     */
    private function __construct(public int $units)
    {
    }

    /**
     * Zero.
     */
    public static function zero(): self
    {
        return new self(0);
    }

    /**
     * The value of `$units` ten-thousandths.
     */
    public static function ofUnits(int $units): self
    {
        return new self($units);
    }

    /**
     * Parses a canonical decimal string (`-1234.5`, `0.0825`; dot separator, at most 4 decimals, at most 15 integer
     * digits).
     *
     * @throws InvalidArgumentException when the text is not canonical
     */
    public static function of(string $text): self
    {
        if (preg_match('/\A(-?)(\d{1,15})(?:\.(\d{1,4}))?\z/D', $text, $m) !== 1) {
            throw new InvalidArgumentException('Not a canonical decimal.');
        }
        $fraction = str_pad($m[3] ?? '', 4, '0');
        $units    = (int) $m[2] * self::SCALE + (int) $fraction;

        return new self($m[1] === '-' ? -$units : $units);
    }

    /**
     * Whether `$text` is a canonical decimal string.
     */
    public static function isCanonical(string $text): bool
    {
        return preg_match('/\A-?\d{1,15}(?:\.\d{1,4})?\z/D', $text) === 1;
    }

    /**
     * The sum.
     */
    public function plus(self $other): self
    {
        return new self($this->units + $other->units);
    }

    /**
     * The difference.
     */
    public function minus(self $other): self
    {
        return new self($this->units - $other->units);
    }

    /**
     * The product, rounded half away from zero to four decimals.
     */
    public function times(self $other): self
    {
        $product = $this->units * $other->units;
        $half    = intdiv(self::SCALE, 2);

        return new self($product >= 0 ? intdiv($product + $half, self::SCALE) : -intdiv(-$product + $half, self::SCALE));
    }

    /**
     * The percentage `$rate` of this value (`100 × 21% = 21`), rounded half away from zero to two decimals.
     */
    public function percent(self $rate): self
    {
        $product = $this->units * $rate->units;
        // units × rateUnits / SCALE gives the product in units; / 100 for the percentage; then round to cents (÷100).
        $divisor = self::SCALE * 100 * 100;
        $half    = intdiv($divisor, 2);
        $cents   = $product >= 0 ? intdiv($product + $half, $divisor) : -intdiv(-$product + $half, $divisor);

        return new self($cents * 100);
    }

    /**
     * The negated value.
     */
    public function negate(): self
    {
        return new self(-$this->units);
    }

    /**
     * Whether the value is below zero.
     */
    public function isNegative(): bool
    {
        return $this->units < 0;
    }

    /**
     * Whether both values differ by at most `$tolerance` (inclusive).
     */
    public function near(self $other, self $tolerance): bool
    {
        return abs($this->units - $other->units) <= abs($tolerance->units);
    }

    /**
     * Whether both values are equal.
     */
    public function equals(self $other): bool
    {
        return $this->units === $other->units;
    }

    /**
     * Canonical text with exactly `$decimals` decimals (0 to 4), rounded half away from zero.
     */
    public function format(int $decimals = 2): string
    {
        $decimals = $decimals < 0 ? 0 : ($decimals > 4 ? 4 : $decimals);
        $step     = 10 ** (4 - $decimals);
        $abs      = abs($this->units);
        $rounded  = intdiv($abs + intdiv($step, 2), $step) * $step;
        $integer  = (string) intdiv($rounded, self::SCALE);
        $text     = $integer;
        if ($decimals > 0) {
            $fraction = str_pad((string) ($rounded % self::SCALE), 4, '0', STR_PAD_LEFT);
            $text .= '.' . substr($fraction, 0, $decimals);
        }

        return ($this->units < 0 && $rounded !== 0 ? '-' : '') . $text;
    }

    /**
     * Shortest canonical text (trailing zeros of the fraction removed, at least two decimals kept).
     */
    public function toString(): string
    {
        $text = $this->format(4);
        while (strlen($text) > 3 && substr($text, -1) === '0' && substr($text, -3, 1) !== '.') {
            $text = substr($text, 0, -1);
        }

        return $text;
    }
}
