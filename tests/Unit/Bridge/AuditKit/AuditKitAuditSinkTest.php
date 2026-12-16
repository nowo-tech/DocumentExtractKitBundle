<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Bridge\AuditKit;

use BackedEnum;
use Nowo\AuditKitBundle\ActionLog\AbstractActionLog;
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\DocumentExtractKitBundle\Bridge\AuditKit\AuditKitAuditSink;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Audit entries become flushed action-log rows `document_extract.<action>` scoped to the tenant.
 */
#[CoversClass(AuditKitAuditSink::class)]
final class AuditKitAuditSinkTest extends TestCase
{
    public function testRecordsAndFlushesTheEntry(): void
    {
        $recorder = new class implements ActionLogRecorderInterface {
            /** @var list<array{string, object|null, object|null, array<string, mixed>, string|null, bool}> */
            public array $calls = [];

            public function record(string|BackedEnum $action, ?object $actor = null, ?object $subject = null, array $context = [], ?string $scope = null): AbstractActionLog
            {
                return $this->log($action, $actor, $subject, $context, $scope, false);
            }

            public function recordAndFlush(string|BackedEnum $action, ?object $actor = null, ?object $subject = null, array $context = [], ?string $scope = null): AbstractActionLog
            {
                return $this->log($action, $actor, $subject, $context, $scope, true);
            }

            /**
             * @param array<string, mixed> $context
             */
            private function log(string|BackedEnum $action, ?object $actor, ?object $subject, array $context, ?string $scope, bool $flushed): AbstractActionLog
            {
                $this->calls[] = [AbstractActionLog::actionValue($action), $actor, $subject, $context, $scope, $flushed];

                return new class extends AbstractActionLog {
                };
            }
        };

        (new AuditKitAuditSink($recorder))->record(new AuditEntry(AuditEntry::EXPORT, AuditEntry::OUTCOME_ALLOWED, new TenantId('acme'), new ActorId('bob'), SequentialIdGenerator::id(2), null, ['rows' => 3]));

        self::assertSame([[
            'document_extract.export',
            null,
            null,
            ['action' => 'export', 'outcome' => 'allowed', 'tenant' => 'acme', 'actor' => 'bob', 'document_id' => SequentialIdGenerator::id(2)->value, 'reason' => null, 'rows' => 3],
            'acme',
            true,
        ]], $recorder->calls);
    }
}
