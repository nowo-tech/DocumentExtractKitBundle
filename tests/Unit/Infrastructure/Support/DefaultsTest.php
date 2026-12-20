<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Support;

use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Application\PartyMatcher;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\AbstractTenantPolicy;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractAuditSinkInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionBudgetGuardInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\PartyResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScratchFilesInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantPolicyInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\ConfiguredTenantPolicy;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\NullPartyResolver;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\OpenSubjectAccess;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\PsrLogAuditSink;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\SynchronousQueue;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\UuidV7IdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Stringable;
use Symfony\Component\Clock\MockClock;

/**
 * The small default collaborators of the bundle.
 */
#[CoversClass(UuidV7IdGenerator::class)]
#[CoversClass(ConfiguredTenantPolicy::class)]
#[CoversClass(AbstractTenantPolicy::class)]
#[CoversClass(PsrLogAuditSink::class)]
#[CoversClass(OpenSubjectAccess::class)]
#[CoversClass(NullPartyResolver::class)]
#[CoversClass(SynchronousQueue::class)]
final class DefaultsTest extends TestCase
{
    public function testIdGeneratorProducesTimeOrderedUuidV7(): void
    {
        $generator = new UuidV7IdGenerator();
        $id        = $generator->next();

        self::assertTrue(DocumentId::isValid($id->value));
        self::assertSame('7', $id->value[14], 'version nibble');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $generator->uuid());
        self::assertNotSame($generator->uuid(), $generator->uuid());
        self::assertNotSame($generator->next()->value, $generator->next()->value);
    }

    public function testTenantPolicyAllowsOnlyListedTenants(): void
    {
        $policy = new ConfiguredTenantPolicy(['acme', '0']);

        self::assertTrue($policy->allowsRemote(new TenantId('acme'), 'anthropic'));
        self::assertTrue($policy->allowsRemote(new TenantId('0'), 'anthropic'), 'strict comparison');
        self::assertFalse($policy->allowsRemote(new TenantId('globex'), 'anthropic'));
        self::assertFalse((new ConfiguredTenantPolicy())->allowsRemote(new TenantId('acme'), 'anthropic'));
    }

    public function testAutoApprovalOnlyForTenantsListedForIt(): void
    {
        $policy = new ConfiguredTenantPolicy(['acme'], ['globex', '0']);

        self::assertFalse($policy->autoApproval(new TenantId('acme'), 'bank_statement'), 'remote engines do not imply auto-approval');
        self::assertTrue($policy->autoApproval(new TenantId('globex'), 'bank_statement'));
        self::assertTrue($policy->autoApproval(new TenantId('0'), 'bank_statement'));
        self::assertFalse($policy->autoApproval(new TenantId('00'), 'bank_statement'), 'strict comparison');
        self::assertFalse((new ConfiguredTenantPolicy())->autoApproval(new TenantId('acme'), 'bank_statement'));
    }

    public function testAHostPolicyExtendingTheBaseNeverAutoApproves(): void
    {
        $policy = new class extends AbstractTenantPolicy {
            public function allowsRemote(TenantId $tenant, string $engine): bool
            {
                return true;
            }
        };

        self::assertTrue($policy->allowsRemote(new TenantId('acme'), 'anthropic'));
        self::assertFalse($policy->autoApproval(new TenantId('acme'), 'bank_statement'));
    }

    public function testAuditSinkLogsTheEntryContextAtTheConfiguredLevel(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<array-key, mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $entry = new AuditEntry(AuditEntry::APPROVE, AuditEntry::OUTCOME_ALLOWED, new TenantId('acme'), new ActorId('u1'), new DocumentId('0190a1b2-c3d4-7e5f-8a6b-0123456789ab'), null, ['fields' => 3]);

        (new PsrLogAuditSink($logger))->record($entry);
        (new PsrLogAuditSink($logger, LogLevel::WARNING))->record($entry);

        self::assertCount(2, $logger->records);
        self::assertSame(LogLevel::NOTICE, $logger->records[0][0]);
        self::assertSame(LogLevel::WARNING, $logger->records[1][0]);
        self::assertSame('Document extract audit: {action} {outcome}.', $logger->records[0][1]);
        self::assertSame($entry->toArray(), $logger->records[0][2]);
        self::assertSame(3, $logger->records[0][2]['fields']);
    }

    public function testAuditSinkWithoutALoggerDoesNothing(): void
    {
        (new PsrLogAuditSink(null))->record(new AuditEntry(AuditEntry::UPLOAD, AuditEntry::OUTCOME_ALLOWED, new TenantId('acme'), new ActorId('u1')));

        $this->addToAssertionCount(1);
    }

    public function testOpenSubjectAccessAllowsEveryLinkAndLabelsByTypeAndId(): void
    {
        $access  = new OpenSubjectAccess();
        $subject = new SubjectRef('invoice', '42');

        self::assertTrue($access->canLink(new ActorId('u1'), new TenantId('acme'), $subject));
        self::assertSame('invoice #42', $access->label(new ActorId('u1'), new TenantId('acme'), $subject));
    }

    public function testNullPartyResolverNeverFindsCandidates(): void
    {
        self::assertSame([], (new NullPartyResolver())->resolve(new TenantId('acme'), new ActorId('u1'), 'invoice', 'supplier', new Party('ACME', 'B12345674')));
    }

    private function pipeline(ExtractionStoreInterface $store): ExtractionPipeline
    {
        $clock = new MockClock('2026-02-01 10:00:00');

        return new ExtractionPipeline(
            $store,
            $this->createStub(SourceFileStoreInterface::class),
            $this->createStub(ScratchFilesInterface::class),
            new DocumentTypeRegistry([]),
            new EngineRegistry([]),
            new Settings($this->createStub(DocumentExtractKitConfigProviderInterface::class)),
            $this->createStub(TenantPolicyInterface::class),
            $this->createStub(ExtractionBudgetGuardInterface::class),
            new PartyMatcher($this->createStub(PartyResolverInterface::class)),
            $this->createStub(IdGeneratorInterface::class),
            $this->createStub(WriteRunnerInterface::class),
            $this->createStub(ExtractionQueueInterface::class),
            $this->createStub(EventDispatcherInterface::class),
            new Auditor($this->createStub(DocumentExtractAuditSinkInterface::class)),
            $clock,
        );
    }

    public function testSynchronousQueueProcessesAtOnceThroughTheLazyPipeline(): void
    {
        $id    = new DocumentId('0190a1b2-c3d4-7e5f-8a6b-0123456789ab');
        $store = $this->createMock(ExtractionStoreInterface::class);
        $store->expects(self::once())->method('find')->with(self::callback(static fn (DocumentId $given): bool => $given->value === $id->value))->willReturn(null);
        $built = 0;

        (new SynchronousQueue(function () use ($store, &$built): ExtractionPipeline {
            ++$built;

            return $this->pipeline($store);
        }))->enqueue($id);

        self::assertSame(1, $built);
    }

    public function testSynchronousQueueLeavesDelayedRetriesForTheRequeueCommand(): void
    {
        $store = $this->createMock(ExtractionStoreInterface::class);
        $store->expects(self::never())->method('find');
        $built = 0;

        (new SynchronousQueue(function () use ($store, &$built): ExtractionPipeline {
            ++$built;

            return $this->pipeline($store);
        }))->enqueue(new DocumentId('0190a1b2-c3d4-7e5f-8a6b-0123456789ab'), 300);

        self::assertSame(0, $built, 'the pipeline is not even built');
    }
}
