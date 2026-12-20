<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use LogicException;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExtractionQueries;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\ListCursor;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use Nowo\DocumentExtractKitBundle\Tests\Support\TempDirSourceFileStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_map;
use function fclose;
use function sprintf;
use function stream_get_contents;

/**
 * Tenant-scoped read side: pages with totals, one extraction, its source stream (not after a purge) and its type.
 */
#[CoversClass(ExtractionQueries::class)]
final class ExtractionQueriesTest extends TestCase
{
    private InMemoryExtractionStore $store;

    private TempDirSourceFileStore $sources;

    private FakeDocumentType $type;

    protected function setUp(): void
    {
        $this->store   = new InMemoryExtractionStore();
        $this->sources = new TempDirSourceFileStore();
        $this->type    = new FakeDocumentType();
    }

    protected function tearDown(): void
    {
        $this->sources->cleanUp();
    }

    public function testPagesAndCounts(): void
    {
        for ($n = 1; $n <= 5; ++$n) {
            $this->store->put(Extractions::make($n, status: $n % 2 === 0 ? ExtractionStatus::Approved : ExtractionStatus::Queued, createdAt: sprintf('2026-01-01 10:00:0%d', $n), subjects: $n === 4 ? [new SubjectRef('client', '1')] : []));
        }
        $this->store->put(Extractions::make(6, tenant: 'other'));
        $queries = $this->queries();
        $ids     = self::ids(...);

        [$page, $total] = $queries->page(new TenantId('acme'), [], null, null, 2, 2);
        self::assertSame([SequentialIdGenerator::id(3)->value, SequentialIdGenerator::id(2)->value], $ids($page));
        self::assertSame(5, $total);

        [$page, $total] = $queries->page(new TenantId('acme'), [ExtractionStatus::Approved], 'fake', null, 0, 10);
        self::assertSame([SequentialIdGenerator::id(4)->value, SequentialIdGenerator::id(2)->value], $ids($page));
        self::assertSame(2, $total);

        [$page, $total] = $queries->page(new TenantId('acme'), [], null, new SubjectRef('client', '1'), -3, 10);
        self::assertSame([SequentialIdGenerator::id(4)->value], $ids($page));
        self::assertSame(1, $total);
    }

    public function testPagesByKeysetWithDateBounds(): void
    {
        for ($n = 1; $n <= 4; ++$n) {
            $this->store->put(Extractions::make($n, status: $n === 2 ? ExtractionStatus::Approved : ExtractionStatus::Queued, createdAt: sprintf('2026-01-0%d 10:00:00', $n)));
        }
        $this->store->put(Extractions::make(5, createdAt: '2026-01-04 10:00:00'));
        $this->store->put(Extractions::make(6, tenant: 'other'));
        $queries = $this->queries();
        $tenant  = new TenantId('acme');

        $page = $queries->after($tenant, [], null, null, null, 2, null);
        self::assertSame([SequentialIdGenerator::id(5)->value, SequentialIdGenerator::id(4)->value], self::ids($page));
        $page = $queries->after($tenant, [], null, null, null, 2, ListCursor::after($page[1]));
        self::assertSame([SequentialIdGenerator::id(3)->value, SequentialIdGenerator::id(2)->value], self::ids($page));
        $page = $queries->after($tenant, [ExtractionStatus::Queued], 'fake', new DateTimeImmutable('2026-01-02 00:00:00'), new DateTimeImmutable('2026-01-03 23:59:59'), 10, null);
        self::assertSame([SequentialIdGenerator::id(3)->value], self::ids($page));
    }

    public function testGetsOneExtractionOfTheTenant(): void
    {
        $doc = $this->store->put(Extractions::make(1));

        self::assertSame($doc, $this->queries()->get(new TenantId('acme'), $doc->id));
        self::assertSame($doc, $this->queries()->find(new TenantId('acme'), $doc->id));
        self::assertNull($this->queries()->find(new TenantId('other'), $doc->id));
        $this->expectException(ExtractionNotFoundException::class);
        $this->queries()->get(new TenantId('other'), $doc->id);
    }

    public function testListsTheOtherDocumentsOfASplitFile(): void
    {
        $first = $this->store->put(Extractions::make(1, splitGroup: 1, splitPart: 1));
        $this->store->put(Extractions::make(2, splitGroup: 1, splitPart: 2));
        $this->store->put(Extractions::make(3, splitGroup: 1, splitPart: 3));
        $alone = $this->store->put(Extractions::make(4));

        self::assertSame([2, 3], array_map(static fn (Extraction $e): ?int => $e->splitPart, $this->queries()->siblings($first)));
        self::assertSame([], $this->queries()->siblings($alone));
    }

    public function testStreamsTheSource(): void
    {
        $doc = $this->store->put(Extractions::make(1));
        $this->sources->seed($doc->source->reference, 'PDF BYTES');

        $stream = $this->queries()->source($doc);
        self::assertSame('PDF BYTES', stream_get_contents($stream));
        fclose($stream);
    }

    public function testAPurgedOrMissingSourceIsNotFound(): void
    {
        $purged = Extractions::make(1, sourcePurgedAt: new DateTimeImmutable('2026-01-02'));
        try {
            $this->queries()->source($purged);
            self::fail('Expected not found.');
        } catch (ExtractionNotFoundException) {
            self::assertSame([], $this->sources->calls);
        }

        $this->expectException(ExtractionNotFoundException::class);
        $this->queries()->source(Extractions::make(2));
    }

    public function testAStoreErrorOtherThanARuntimeErrorPropagates(): void
    {
        $this->sources->readFailure = new LogicException('bug');

        $this->expectException(LogicException::class);
        $this->queries()->source(Extractions::make(1));
    }

    public function testTypes(): void
    {
        self::assertSame($this->type, $this->queries()->type('fake'));
        self::assertNull($this->queries()->type('gone'));
        self::assertSame(['fake'], $this->queries()->typeNames());
    }

    /**
     * @param list<Extraction> $list
     *
     * @return list<string>
     */
    private static function ids(array $list): array
    {
        return array_map(static fn (Extraction $e): string => $e->id->value, $list);
    }

    private function queries(): ExtractionQueries
    {
        return new ExtractionQueries($this->store, $this->sources, new DocumentTypeRegistry([$this->type]));
    }
}
