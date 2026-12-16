<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\AuditKit;

use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractAuditSinkInterface;

/**
 * Records audit entries in the audit bundle's action log (`audit.auditkit`): action `document_extract.<action>`, the
 * tenant as scope, the entry's flat context (no document value). Switched on only when the recorder service exists.
 */
final readonly class AuditKitAuditSink implements DocumentExtractAuditSinkInterface
{
    /**
     * Builds the sink.
     */
    public function __construct(private ActionLogRecorderInterface $recorder)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function record(AuditEntry $entry): void
    {
        $this->recorder->recordAndFlush('document_extract.' . $entry->action, null, null, $entry->toArray(), $entry->tenant->value);
    }
}
