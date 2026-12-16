<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractAuditSinkInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Writes audit entries through the sink; a failing sink is logged (class only) and never breaks the action.
 */
final readonly class Auditor
{
    /**
     * Collaborators.
     */
    public function __construct(private DocumentExtractAuditSinkInterface $sink, private LoggerInterface $logger = new NullLogger())
    {
    }

    /**
     * Records an entry.
     *
     * @param array<string, list<string>|scalar|null> $context
     */
    public function record(string $action, string $outcome, TenantId $tenant, ActorId $actor, ?DocumentId $id = null, ?string $reason = null, array $context = []): void
    {
        try {
            $this->sink->record(new AuditEntry($action, $outcome, $tenant, $actor, $id, $reason, $context));
        } catch (Throwable $e) {
            $this->logger->error('Document extract: the audit sink failed.', ['action' => $action, 'exception_class' => $e::class]);
        }
    }
}
