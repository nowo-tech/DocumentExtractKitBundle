<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

/**
 * The reviewer's answer to a three-way match proposal (0.2.1): still a proposal, confirmed or rejected. A decision
 * never changes the documents themselves: it only says whether the reviewer agrees that they belong together.
 */
enum MatchDecision: string
{
    case Proposed  = 'proposed';
    case Confirmed = 'confirmed';
    case Rejected  = 'rejected';
}
