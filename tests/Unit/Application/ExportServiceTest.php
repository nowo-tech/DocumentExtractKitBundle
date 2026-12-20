<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExportService;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExportRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingExportFormatter;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function fclose;
use function fopen;
use function intdiv;
use function rewind;
use function sprintf;
use function stream_get_contents;

/**
 * Exports carry only approved, unpurged, visible extractions, page by page, in the tenant's dialect.
 */
#[CoversClass(ExportService::class)]
final class ExportServiceTest extends TestCase
{
    private InMemoryExtractionStore $store;

    private RecordingExportFormatter $csv;

    private FakeConfigProvider $config;

    protected function setUp(): void
    {
        $this->store  = new InMemoryExtractionStore();
        $this->csv    = new RecordingExportFormatter();
        $this->config = new FakeConfigProvider(csvDelimiter: ';', csvDecimal: ',');
    }

    public function testExportsApprovedVisibleUnpurgedExtractions(): void
    {
        $this->store->put(Extractions::make(1, status: ExtractionStatus::Approved, createdAt: '2026-01-01 10:00:01'));
        $this->store->put(Extractions::make(2, status: ExtractionStatus::PendingReview, createdAt: '2026-01-01 10:00:02'));
        $this->store->put(Extractions::make(3, status: ExtractionStatus::Approved, createdAt: '2026-01-01 10:00:03', dataPurgedAt: new DateTimeImmutable('2026-01-02')));
        $this->store->put(Extractions::make(4, status: ExtractionStatus::Approved, uploadedBy: 'hidden', createdAt: '2026-01-01 10:00:04'));
        $this->store->put(Extractions::make(5, status: ExtractionStatus::Approved, documentType: 'other', createdAt: '2026-01-01 10:00:05'));
        $this->store->put(Extractions::make(6, status: ExtractionStatus::Approved, tenant: 'other', createdAt: '2026-01-01 10:00:06'));
        $this->store->put(Extractions::make(7, status: ExtractionStatus::Approved, createdAt: '2026-01-01 10:00:07'));
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);

        $count = $this->service(csvBom: true)->export(new TenantId('acme'), 'fake', 'csv', $out, 'lines', null, static fn (Extraction $e): bool => $e->uploadedBy->value !== 'hidden');

        self::assertSame(2, $count);
        self::assertSame([SequentialIdGenerator::id(7)->value, SequentialIdGenerator::id(1)->value], $this->csv->written);
        rewind($out);
        self::assertSame(SequentialIdGenerator::id(7)->value . "\n" . SequentialIdGenerator::id(1)->value . "\n", stream_get_contents($out));
        fclose($out);
        self::assertSame('lines', $this->csv->table);
        self::assertSame([';', ',', true], [$this->csv->options?->delimiter, $this->csv->options?->decimal, $this->csv->options?->bom]);
        self::assertSame('fake', $this->csv->type?->name());
    }

    public function testFiltersBySubjectAndWorksWithoutAVisibilityCheck(): void
    {
        $client = new SubjectRef('client', '7');
        $this->store->put(Extractions::make(1, status: ExtractionStatus::Approved, subjects: [$client]));
        $this->store->put(Extractions::make(2, status: ExtractionStatus::Approved));
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);

        self::assertSame(1, $this->service()->export(new TenantId('acme'), 'fake', 'csv', $out, 'header', $client));
        self::assertSame([SequentialIdGenerator::id(1)->value], $this->csv->written);
        self::assertFalse($this->csv->options?->bom);
    }

    public function testReadsPageByPageUpToTheCap(): void
    {
        for ($n = 1; $n <= 450; ++$n) {
            $this->store->put(Extractions::make($n, status: ExtractionStatus::Approved, createdAt: sprintf('2026-01-01 10:%02d:%02d', intdiv($n, 60), $n % 60)));
        }
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);

        self::assertSame(450, $this->service()->export(new TenantId('acme'), 'fake', 'csv', $out));
        self::assertSame(400, $this->service(maxDocuments: 400)->export(new TenantId('acme'), 'fake', 'csv', $out));
        self::assertSame(200, $this->service(maxDocuments: 200)->export(new TenantId('acme'), 'fake', 'csv', $out));
    }

    public function testAFullLastPageEndsOnTheEmptyNextPage(): void
    {
        for ($n = 1; $n <= 200; ++$n) {
            $this->store->put(Extractions::make($n, status: ExtractionStatus::Approved));
        }
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);

        self::assertSame(200, $this->service()->export(new TenantId('acme'), 'fake', 'csv', $out));
    }

    public function testRefusesUnknownFormatsTypesAndTables(): void
    {
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        $service = $this->service();

        foreach ([['fake', 'xml', 'header'], ['nope', 'csv', 'header'], ['fake', 'csv', 'missing'], ['fake', 'csv', 'Bad-Table']] as [$type, $format, $table]) {
            try {
                $service->export(new TenantId('acme'), $type, $format, $out, $table);
                self::fail('Expected a refusal.');
            } catch (ExportRefusedException) {
            }
        }
        self::assertSame([], $this->csv->written);
    }

    public function testExportsOneExtractionInTheTenantDialect(): void
    {
        $doc    = Extractions::make(1, status: ExtractionStatus::PendingReview);
        $purged = Extractions::make(2, status: ExtractionStatus::Approved, dataPurgedAt: new DateTimeImmutable('2026-01-02'));
        $out    = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        $service = $this->service();

        self::assertTrue($service->exportOne($doc, 'csv', $out, 'lines'));
        self::assertSame([SequentialIdGenerator::id(1)->value], $this->csv->written);
        self::assertSame(['lines', ';'], [$this->csv->table, $this->csv->options?->delimiter]);
        self::assertFalse($service->exportOne($purged, 'csv', $out));
        foreach ([[$doc, 'xml', 'header'], [$doc, 'csv', 'missing'], [$doc, 'csv', 'Bad-Table'], [Extractions::make(3, documentType: 'nope'), 'csv', 'header']] as [$extraction, $format, $table]) {
            try {
                $service->exportOne($extraction, $format, $out, $table);
                self::fail('Expected a refusal.');
            } catch (ExportRefusedException) {
            }
        }
        self::assertCount(1, $this->csv->written);
    }

    public function testFormatterAndFileName(): void
    {
        $json    = new RecordingExportFormatter('json', 'json');
        $service = new ExportService($this->store, new DocumentTypeRegistry([new FakeDocumentType()]), new Settings($this->config), [$this->csv, $json]);

        self::assertSame($json, $service->formatter('json'));
        self::assertSame('fake-lines.csv', $service->fileName('fake', 'csv', 'lines'));
        self::assertSame('fake-export.json', $service->fileName('fake', 'json', 'lines'));
        $this->expectException(ExportRefusedException::class);
        $service->formatter('xml');
    }

    private function service(int $maxDocuments = 10000, bool $csvBom = false): ExportService
    {
        return new ExportService($this->store, new DocumentTypeRegistry([new FakeDocumentType(), new FakeDocumentType('other')]), new Settings($this->config), [$this->csv], $maxDocuments, $csvBom);
    }
}
