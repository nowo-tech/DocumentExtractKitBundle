<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExtractionReader;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Only approved, unpurged, reviewed extractions of the tenant with a registered type are handed to the host.
 */
#[CoversClass(ExtractionReader::class)]
final class ExtractionReaderTest extends TestCase
{
    public function testHydratesAnApprovedDocument(): void
    {
        $store    = new InMemoryExtractionStore();
        $subjects = [new SubjectRef('client', '1')];
        $at       = new DateTimeImmutable('2026-01-03 09:00:00');
        $store->put(Extractions::make(1, status: ExtractionStatus::Approved, version: 4, subjects: $subjects, payload: ['total' => '12.00'], reviewedBy: 'bob', reviewedAt: $at));

        $approved = (new ExtractionReader($store, new DocumentTypeRegistry([new FakeDocumentType()])))->approved(new TenantId('acme'), SequentialIdGenerator::id(1));

        self::assertNotNull($approved);
        self::assertSame([SequentialIdGenerator::id(1)->value, 'acme', 'fake', 4, 'bob'], [$approved->documentId->value, $approved->tenant->value, $approved->documentType, $approved->version, $approved->approvedBy->value]);
        self::assertSame($at, $approved->approvedAt);
        self::assertSame(['total' => '12.00'], $approved->payload);
        self::assertSame($subjects, $approved->subjects);
        self::assertInstanceOf(stdClass::class, $approved->document);
        self::assertSame('12.00', $approved->document->total);
    }

    /**
     * @return iterable<string, array{Extraction|null, string}>
     */
    public static function notHanded(): iterable
    {
        $at = new DateTimeImmutable('2026-01-03');

        yield 'missing' => [null, 'acme'];
        yield 'other tenant' => [Extractions::make(1, status: ExtractionStatus::Approved, reviewedBy: 'bob', reviewedAt: $at), 'other'];
        yield 'pending' => [Extractions::make(1, status: ExtractionStatus::PendingReview, reviewedBy: 'bob', reviewedAt: $at), 'acme'];
        yield 'purged' => [Extractions::make(1, status: ExtractionStatus::Approved, reviewedBy: 'bob', reviewedAt: $at, dataPurgedAt: $at), 'acme'];
        yield 'type gone' => [Extractions::make(1, status: ExtractionStatus::Approved, documentType: 'gone', reviewedBy: 'bob', reviewedAt: $at), 'acme'];
        yield 'no reviewer' => [Extractions::make(1, status: ExtractionStatus::Approved, reviewedAt: $at), 'acme'];
        yield 'no decision time' => [Extractions::make(1, status: ExtractionStatus::Approved, reviewedBy: 'bob'), 'acme'];
    }

    #[DataProvider('notHanded')]
    public function testHandsNothingElse(?Extraction $stored, string $tenant): void
    {
        $store = new InMemoryExtractionStore();
        if ($stored instanceof Extraction) {
            $store->put($stored);
        }

        self::assertNull((new ExtractionReader($store, new DocumentTypeRegistry([new FakeDocumentType()])))->approved(new TenantId($tenant), SequentialIdGenerator::id(1)));
    }
}
