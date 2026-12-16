<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Fixtures\App;

use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractAuditSinkInterface;

use function array_filter;
use function array_values;

/**
 * Test audit sink: keeps every entry.
 */
final class RecordingAuditSink implements DocumentExtractAuditSinkInterface
{
    /** @var list<AuditEntry> */
    public array $entries = [];

    public function record(AuditEntry $entry): void
    {
        $this->entries[] = $entry;
    }

    /**
     * The entries of an action (and outcome).
     *
     * @return list<AuditEntry>
     */
    public function of(string $action, ?string $outcome = null): array
    {
        return array_values(array_filter($this->entries, static fn (AuditEntry $e): bool => $e->action === $action && ($outcome === null || $e->outcome === $outcome)));
    }
}
