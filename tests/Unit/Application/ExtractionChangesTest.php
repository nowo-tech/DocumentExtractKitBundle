<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Application\ExtractionChanges;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The next version carries the changes, keeps everything else, bumps the version and stamps the time.
 */
#[CoversClass(ExtractionChanges::class)]
final class ExtractionChangesTest extends TestCase
{
    public function testAppliesChangesAndKeepsTheRest(): void
    {
        $doc  = Extractions::make(status: ExtractionStatus::PendingReview, version: 4, payload: ['total' => '1'], engine: 'ocr', idempotencyKey: 'k1');
        $now  = new DateTimeImmutable('2026-02-02 12:00:00');
        $next = ExtractionChanges::apply($doc, ['status' => ExtractionStatus::Approved, 'reviewedBy' => new ActorId('bob'), 'idempotencyKey' => null, 'subjects' => [new SubjectRef('client', '7')], 'duplicateOf' => SequentialIdGenerator::id(9), 'region' => 'eu', 'retention' => 'zdr', 'uploadedBy' => new ActorId('erased')], $now);

        self::assertSame(5, $next->version);
        self::assertSame($now, $next->updatedAt);
        self::assertSame($doc->createdAt, $next->createdAt);
        self::assertSame(ExtractionStatus::Approved, $next->status);
        self::assertSame('bob', $next->reviewedBy?->value);
        self::assertNull($next->idempotencyKey);
        self::assertSame('erased', $next->uploadedBy->value);
        self::assertSame(SequentialIdGenerator::id(9)->value, $next->duplicateOf?->value);
        self::assertSame(['eu', 'zdr'], [$next->region, $next->retention]);
        self::assertSame(['total' => '1'], $next->payload);
        self::assertSame('ocr', $next->engine);
        self::assertSame($doc->source, $next->source);
        self::assertCount(1, $next->subjects);
    }

    public function testEmptyChangesStillMakeANewVersion(): void
    {
        $doc  = Extractions::make(version: 1);
        $next = ExtractionChanges::apply($doc, [], new DateTimeImmutable('2026-03-01'));

        self::assertSame(2, $next->version);
        self::assertEquals($doc->status, $next->status);
    }
}
