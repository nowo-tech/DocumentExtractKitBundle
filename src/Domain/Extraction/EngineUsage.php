<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Extraction;

use InvalidArgumentException;

use function preg_match;

/**
 * What an engine call consumed (or, as an estimate before the call, may consume). Costs are integers in millionths
 * of an ISO 4217 currency: never a float.
 */
final readonly class EngineUsage
{
    /**
     * @param int|null $inputTokens tokens sent (estimate: expected input)
     * @param int|null $outputTokens tokens received (estimate: the most it may produce)
     * @param int|null $estimatedCostMicros cost in millionths of `$costCurrency`; null when unknown
     * @param string|null $costCurrency ISO 4217, upper case
     * @param bool $costEstimated whether the cost is an estimate rather than the provider's figure
     *
     * @throws InvalidArgumentException on negative figures or a malformed currency
     */
    public function __construct(
        public int $pages = 0,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
        public ?int $estimatedCostMicros = null,
        public ?string $costCurrency = null,
        public bool $costEstimated = true,
    ) {
        if ($pages < 0 || ($inputTokens ?? 0) < 0 || ($outputTokens ?? 0) < 0 || ($estimatedCostMicros ?? 0) < 0) {
            throw new InvalidArgumentException('Usage figures cannot be negative.');
        }
        if ($costCurrency !== null && preg_match('/\A[A-Z]{3}\z/D', $costCurrency) !== 1) {
            throw new InvalidArgumentException('The cost currency must be an upper-case ISO 4217 code.');
        }
        if ($estimatedCostMicros !== null && $costCurrency === null) {
            throw new InvalidArgumentException('A cost needs its currency.');
        }
    }
}
