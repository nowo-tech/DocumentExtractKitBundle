<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Support;

use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractAuditSinkInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * The default audit sink: one log record on the `document_extract` channel at `audit.log_level` (default `notice`),
 * with the entry's flat context (ids, codes, field names, counts — no document value).
 */
final readonly class PsrLogAuditSink implements DocumentExtractAuditSinkInterface
{
    /**
     * @param string $level a PSR-3 level
     */
    public function __construct(private ?LoggerInterface $logger, private string $level = LogLevel::NOTICE)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function record(AuditEntry $entry): void
    {
        $this->logger?->log($this->level, 'Document extract audit: {action} {outcome}.', $entry->toArray());
    }
}
