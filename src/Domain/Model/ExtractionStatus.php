<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

/**
 * Life cycle of an extraction: `queued` → `processing` → `pending_review` → `approved` | `rejected`; `deferred` when a
 * cap stopped it until later; `failed` when no engine could read it.
 */
enum ExtractionStatus: string
{
    case Queued        = 'queued';
    case Deferred      = 'deferred';
    case Processing    = 'processing';
    case PendingReview = 'pending_review';
    case Approved      = 'approved';
    case Rejected      = 'rejected';
    case Failed        = 'failed';

    /**
     * Whether a reviewer may still change, approve or reject it.
     */
    public function isReviewable(): bool
    {
        return $this === self::PendingReview;
    }

    /**
     * Whether the decision is final.
     */
    public function isFinal(): bool
    {
        return $this === self::Approved || $this === self::Rejected;
    }

    /**
     * Whether the pipeline may (re)start it.
     */
    public function isClaimable(): bool
    {
        return $this === self::Queued || $this === self::Deferred;
    }
}
