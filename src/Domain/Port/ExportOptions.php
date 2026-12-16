<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use InvalidArgumentException;

use function in_array;

/**
 * Per-export options of the CSV dialect (the tenant's setting; formats with one output ignore them).
 */
final readonly class ExportOptions
{
    /** Allowed delimiters. */
    public const DELIMITERS = [',', ';', '|', "\t"];

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(public string $delimiter = ',', public string $decimal = '.', public bool $bom = false)
    {
        if (!in_array($delimiter, self::DELIMITERS, true) || !in_array($decimal, ['.', ','], true) || $delimiter === $decimal) {
            throw new InvalidArgumentException('Invalid CSV dialect.');
        }
    }
}
