<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Exception;

use DateTimeImmutable;

/**
 * Thrown by an engine whose host cap refused the call (a host-metered engine over the host's AI gateway): the
 * pipeline defers the document (`deferred`, reason `budget`) until `retryAfter` instead of spending an attempt.
 */
final class EngineBudgetExceededException extends DocumentExtractKitException
{
    /**
     * @param string $reason the cap code (`org_month_cost`, `user_day_tokens`…)
     */
    public function __construct(public readonly string $reason, public readonly ?DateTimeImmutable $retryAfter = null)
    {
        parent::__construct('A budget cap refused the engine call.');
    }

    /**
     * {@inheritDoc}
     */
    public function errorCode(): string
    {
        return 'DOCX_009';
    }
}
