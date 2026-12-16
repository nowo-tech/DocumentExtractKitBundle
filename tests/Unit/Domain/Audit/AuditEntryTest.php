<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Audit;

use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Audit entry serialisation.
 */
#[CoversClass(AuditEntry::class)]
final class AuditEntryTest extends TestCase
{
    public function testToArrayMinimal(): void
    {
        $e = new AuditEntry(AuditEntry::UPLOAD, AuditEntry::OUTCOME_ALLOWED, new TenantId('t'), new ActorId('u'));
        self::assertSame(
            ['action' => 'upload', 'outcome' => 'allowed', 'tenant' => 't', 'actor' => 'u', 'document_id' => null, 'reason' => null],
            $e->toArray(),
        );
    }

    public function testToArrayFullAndContextDoesNotOverrideCoreKeys(): void
    {
        $id = '123e4567-e89b-42d3-a456-426614174000';
        $e  = new AuditEntry(AuditEntry::ACCESS, AuditEntry::OUTCOME_DENIED, new TenantId('t'), new ActorId('u'), new DocumentId($id), 'no_grant', ['action' => 'spoof', 'bytes' => 12]);
        $a  = $e->toArray();
        self::assertSame('access', $a['action']);
        self::assertSame('denied', $a['outcome']);
        self::assertSame($id, $a['document_id']);
        self::assertSame('no_grant', $a['reason']);
        self::assertSame(12, $a['bytes']);
    }
}
