<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use function is_numeric;
use function is_scalar;

/**
 * Typed reads of console arguments and options.
 */
final class ConsoleValue
{
    /**
     * A scalar as a string ('' for anything else).
     */
    public static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * A numeric value as an int (0 for anything else).
     */
    public static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
