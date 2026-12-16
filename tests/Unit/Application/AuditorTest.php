<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The auditor forwards entries to the sink and never lets a failing sink break the action.
 */
#[CoversClass(Auditor::class)]
final class AuditorTest extends TestCase
{
    public function testRecordsTheEntry(): void
    {
        $sink = new RecordingAuditSink();
        (new Auditor($sink))->record(AuditEntry::APPROVE, AuditEntry::OUTCOME_ALLOWED, new TenantId('acme'), new ActorId('bob'), SequentialIdGenerator::id(3), 'why', ['k' => 'v']);

        self::assertCount(1, $sink->entries);
        $entry = $sink->entries[0];
        self::assertSame(AuditEntry::APPROVE, $entry->action);
        self::assertSame(AuditEntry::OUTCOME_ALLOWED, $entry->outcome);
        self::assertSame('acme', $entry->tenant->value);
        self::assertSame('bob', $entry->actor->value);
        self::assertSame(SequentialIdGenerator::id(3)->value, $entry->documentId?->value);
        self::assertSame('why', $entry->reason);
        self::assertSame(['k' => 'v'], $entry->context);
    }

    public function testSwallowsSinkErrorsAndLogsTheClassOnly(): void
    {
        $sink          = new RecordingAuditSink();
        $sink->failure = new RuntimeException('secret detail');
        $logger        = new RecordingLogger();

        (new Auditor($sink, $logger))->record(AuditEntry::UPLOAD, AuditEntry::OUTCOME_DENIED, new TenantId('acme'), new ActorId('bob'));

        self::assertSame([], $sink->entries);
        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0][0]);
        self::assertSame(['action' => AuditEntry::UPLOAD, 'exception_class' => RuntimeException::class], $logger->records[0][2]);
    }
}
