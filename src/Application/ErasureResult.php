<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

/**
 * The outcome of an erasure: how many documents were erased or changed, and how many still match after the bounded
 * retries (concurrent changes kept winning). A result with `remaining > 0` is not a completed erasure: run it again.
 */
final readonly class ErasureResult
{
    /**
     * The counts.
     */
    public function __construct(public int $done, public int $remaining = 0)
    {
    }

    /**
     * Whether nothing is left.
     */
    public function isComplete(): bool
    {
        return $this->remaining === 0;
    }
}
