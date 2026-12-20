<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Model;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ApprovedDocument;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SourceFile;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Extraction aggregate helpers, status predicates and the approved-document carrier.
 */
#[CoversClass(Extraction::class)]
#[CoversClass(ExtractionStatus::class)]
#[CoversClass(ApprovedDocument::class)]
final class ExtractionTest extends TestCase
{
    private const ID = '123e4567-e89b-42d3-a456-426614174000';

    /**
     * @param list<SubjectRef> $subjects
     * @param list<Issue> $issues
     */
    private function make(?DateTimeImmutable $sourcePurged = null, ?DateTimeImmutable $dataPurged = null, array $subjects = [], array $issues = []): Extraction
    {
        $now = new DateTimeImmutable('2026-01-01T00:00:00+00:00');

        return new Extraction(
            new DocumentId(self::ID),
            new TenantId('t'),
            'invoice',
            ExtractionStatus::PendingReview,
            new SourceFile('ref', 'application/pdf', 10, str_repeat('b', 64), 1),
            new ActorId('u'),
            $now,
            $now,
            subjects: $subjects,
            issues: $issues,
            sourcePurgedAt: $sourcePurged,
            dataPurgedAt: $dataPurged,
        );
    }

    public function testDefaults(): void
    {
        $e = $this->make();
        self::assertSame(1, $e->version);
        self::assertSame(0, $e->attempts);
        self::assertSame([], $e->payload);
        self::assertFalse($e->isSourcePurged());
        self::assertFalse($e->isDataPurged());
    }

    public function testOnlyAnAutomaticApprovalInItsWindowIsReopenable(): void
    {
        $now   = new DateTimeImmutable('2026-01-02T00:00:00+00:00');
        $until = new DateTimeImmutable('2026-01-03T00:00:00+00:00');
        $make  = static fn (ExtractionStatus $status = ExtractionStatus::Approved, bool $automatic = true, ?DateTimeImmutable $reopenUntil = null, ?DateTimeImmutable $dataPurged = null): Extraction => new Extraction(
            new DocumentId(self::ID),
            new TenantId('t'),
            'invoice',
            $status,
            new SourceFile('ref', 'application/pdf', 10, str_repeat('b', 64), 1),
            new ActorId('u'),
            $now,
            $now,
            dataPurgedAt: $dataPurged,
            decidedAutomatically: $automatic,
            reopenUntil: $reopenUntil,
        );

        self::assertFalse($this->make()->decidedAutomatically);
        self::assertNull($this->make()->reopenUntil);
        self::assertTrue($make(reopenUntil: $until)->isReopenable($now));
        self::assertFalse($make(reopenUntil: $until)->isReopenable($until), 'the window end is excluded');
        self::assertFalse($make()->isReopenable($now), 'no window');
        self::assertFalse($make(automatic: false, reopenUntil: $until)->isReopenable($now), 'a person decided');
        self::assertFalse($make(ExtractionStatus::Rejected, reopenUntil: $until)->isReopenable($now));
        self::assertFalse($make(reopenUntil: $until, dataPurged: $now)->isReopenable($now), 'nothing left to review');
    }

    public function testPurgeFlags(): void
    {
        $at = new DateTimeImmutable('2026-02-01');
        self::assertTrue($this->make($at)->isSourcePurged());
        self::assertFalse($this->make($at)->isDataPurged());
        self::assertTrue($this->make(null, $at)->isDataPurged());
    }

    public function testHasSubject(): void
    {
        $e = $this->make(subjects: [new SubjectRef('a', '1'), new SubjectRef('b', '2')]);
        self::assertTrue($e->hasSubject(new SubjectRef('b', '2')));
        self::assertFalse($e->hasSubject(new SubjectRef('b', '1')));
        self::assertFalse($this->make()->hasSubject(new SubjectRef('a', '1')));
    }

    public function testErrorCountIgnoresWarnings(): void
    {
        $e = $this->make(issues: [Issue::error('E_ONE'), Issue::warning('W_ONE'), Issue::error('E_TWO', 'total')]);
        self::assertSame(2, $e->errorCount());
        self::assertSame(0, $this->make()->errorCount());
    }

    public function testStatusPredicates(): void
    {
        foreach (ExtractionStatus::cases() as $status) {
            self::assertSame($status === ExtractionStatus::PendingReview, $status->isReviewable(), $status->value);
            self::assertSame($status === ExtractionStatus::Approved || $status === ExtractionStatus::Rejected, $status->isFinal(), $status->value);
            self::assertSame($status === ExtractionStatus::Queued || $status === ExtractionStatus::Deferred, $status->isClaimable(), $status->value);
        }
        self::assertSame(ExtractionStatus::PendingReview, ExtractionStatus::from('pending_review'));
    }

    public function testApprovedDocument(): void
    {
        $doc = new stdClass();
        $at  = new DateTimeImmutable('2026-03-03');
        $a   = new ApprovedDocument(new DocumentId(self::ID), new TenantId('t'), 'invoice', 3, $doc, ['x' => 1], [new SubjectRef('a', '1')], new ActorId('rev'), $at);
        self::assertSame($doc, $a->document);
        self::assertSame(3, $a->version);
        self::assertSame($at, $a->approvedAt);
        self::assertSame('rev', $a->approvedBy->value);
    }
}
