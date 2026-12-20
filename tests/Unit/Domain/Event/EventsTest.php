<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Event;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentApproved;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentCorrected;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentErased;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentExtracted;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentRejected;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentReopened;
use Nowo\DocumentExtractKitBundle\Domain\Event\ExtractionUsageRecorded;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Domain events carry their payload unchanged.
 */
#[CoversClass(DocumentApproved::class)]
#[CoversClass(DocumentCorrected::class)]
#[CoversClass(DocumentErased::class)]
#[CoversClass(DocumentExtracted::class)]
#[CoversClass(DocumentRejected::class)]
#[CoversClass(DocumentReopened::class)]
#[CoversClass(ExtractionUsageRecorded::class)]
final class EventsTest extends TestCase
{
    private const ID = '123e4567-e89b-42d3-a456-426614174000';

    public function testApprovedAndRejected(): void
    {
        $at       = new DateTimeImmutable('2026-01-01');
        $subjects = [new SubjectRef('a', '1')];
        $a        = new DocumentApproved('ev1', $at, new DocumentId(self::ID), new TenantId('t'), 4, 'invoice', new ActorId('rev'), $subjects);
        $r        = new DocumentRejected('ev2', $at, new DocumentId(self::ID), new TenantId('t'), 5, 'receipt', new ActorId('rev'), $subjects);
        self::assertSame(4, $a->extractionVersion);
        self::assertSame('invoice', $a->documentType);
        self::assertSame($subjects, $a->subjects);
        self::assertSame('rev', $a->reviewer->value);
        self::assertSame('ev2', $r->eventId);
        self::assertSame(5, $r->extractionVersion);
        self::assertSame($at, $r->occurredAt);
        self::assertFalse($a->automatic, 'a person by default');
        self::assertTrue((new DocumentApproved('ev3', $at, new DocumentId(self::ID), new TenantId('t'), 4, 'invoice', new ActorId('system:auto-approval'), [], true))->automatic);
    }

    public function testReopened(): void
    {
        $at       = new DateTimeImmutable('2026-01-01');
        $subjects = [new SubjectRef('a', '1')];
        $e        = new DocumentReopened('ev4', $at, new DocumentId(self::ID), new TenantId('t'), 6, 'bank_statement', new ActorId('rev'), 5, $subjects);
        self::assertSame(['ev4', 6, 5, 'bank_statement', 'rev', 't', self::ID], [$e->eventId, $e->extractionVersion, $e->approvedVersion, $e->documentType, $e->actor->value, $e->tenant->value, $e->documentId->value]);
        self::assertSame($at, $e->occurredAt);
        self::assertSame($subjects, $e->subjects);
    }

    public function testCorrected(): void
    {
        $at     = new DateTimeImmutable('2026-01-01');
        $fields = new DocumentCorrected('ev3', $at, new DocumentId(self::ID), new TenantId('t'), 6, 'invoice', new ActorId('rev'), [], 2);
        self::assertSame(2, $fields->fieldsChanged);
        self::assertNull($fields->collection);
        self::assertSame([0, 0, 0], [$fields->rowsAdded, $fields->rowsRemoved, $fields->rowsChanged]);
        $rows = new DocumentCorrected('ev4', $at, new DocumentId(self::ID), new TenantId('t'), 7, 'bank_statement', new ActorId('rev'), [], 0, 'movements', 1, 2, 3);
        self::assertSame('movements', $rows->collection);
        self::assertSame([1, 2, 3], [$rows->rowsAdded, $rows->rowsRemoved, $rows->rowsChanged]);
        self::assertSame(7, $rows->extractionVersion);
        self::assertSame('rev', $rows->reviewer->value);
    }

    public function testErased(): void
    {
        $e = new DocumentErased('ev', new DateTimeImmutable('2026-01-01'), new DocumentId(self::ID), new TenantId('t'), 'invoice', [], DocumentErased::REASON_SUBJECT);
        self::assertSame('subject', $e->reason);
        self::assertSame('invoice', $e->documentType);
    }

    public function testExtracted(): void
    {
        $at = new DateTimeImmutable('2026-01-01');
        $e  = new DocumentExtracted('ev', $at, new DocumentId(self::ID), new TenantId('t'), 1, 'invoice', ExtractionStatus::PendingReview, 'parser', 0.9, 2, []);
        self::assertSame(ExtractionStatus::PendingReview, $e->status);
        self::assertSame(0.9, $e->confidence);
        self::assertNull($e->reason);
        self::assertNull($e->retryAfter);
        $d = new DocumentExtracted('ev', $at, new DocumentId(self::ID), new TenantId('t'), 1, 'invoice', ExtractionStatus::Deferred, null, null, 0, [], 'daily_cap', $at);
        self::assertSame('daily_cap', $d->reason);
        self::assertSame($at, $d->retryAfter);
        self::assertNull($d->engine);
    }

    public function testUsageRecorded(): void
    {
        $at = new DateTimeImmutable('2026-01-01');
        $e  = new ExtractionUsageRecorded('u1', $at, new DocumentId(self::ID), new TenantId('t'), new ActorId('a'), 2, 'anthropic', EngineKind::Remote, 'm', 3, 10, 5, 99, 'USD', true, 120, false, 'timeout', true, []);
        self::assertSame('u1', $e->usageId);
        self::assertSame(EngineKind::Remote, $e->kind);
        self::assertSame(99, $e->estimatedCostMicros);
        self::assertFalse($e->succeeded);
        self::assertSame('timeout', $e->failureReason);
        self::assertTrue($e->hostMetered);
        self::assertSame(120, $e->latencyMs);
    }
}
