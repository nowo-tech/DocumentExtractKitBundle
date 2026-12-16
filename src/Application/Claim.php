<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;

/**
 * The row one run of {@see ExtractionPipeline} holds while it works (renewed before each paid call). Local to that
 * run, never kept by a service.
 *
 * @internal
 */
final class Claim
{
    /**
     * The claimed row.
     */
    public function __construct(public Extraction $doc)
    {
    }
}
