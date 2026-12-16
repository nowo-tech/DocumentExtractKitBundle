<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;

/**
 * Where audit entries go: the log by default (`document_extract` channel), the host's audit log through the bridge,
 * or a host sink (`audit.sink`). Entries carry ids, codes and counts only. A sink never throws into the caller.
 */
interface DocumentExtractAuditSinkInterface
{
    /**
     * Records one entry.
     */
    public function record(AuditEntry $entry): void;
}
