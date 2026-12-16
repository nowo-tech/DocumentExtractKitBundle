<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractAuditSinkInterface;
use Throwable;

use function array_map;

/**
 * {@see DocumentExtractAuditSinkInterface} that records the entries; `$failure` makes it throw.
 */
final class RecordingAuditSink implements DocumentExtractAuditSinkInterface
{
    /** @var list<AuditEntry> */
    public array $entries = [];

    public ?Throwable $failure = null;

    public function record(AuditEntry $entry): void
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }
        $this->entries[] = $entry;
    }

    /**
     * `action:outcome` of every entry, in order.
     *
     * @return list<string>
     */
    public function summary(): array
    {
        return array_map(static fn (AuditEntry $e): string => $e->action . ':' . $e->outcome, $this->entries);
    }
}
