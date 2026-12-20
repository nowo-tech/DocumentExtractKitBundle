<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;

/**
 * The result of {@see IntakeService::submit()}: the extraction and whether this request stored it (false: an
 * idempotent retry or a reused duplicate returned an earlier one).
 */
final readonly class IntakeOutcome
{
    /**
     * The outcome.
     */
    public function __construct(public Extraction $extraction, public bool $created)
    {
    }
}
