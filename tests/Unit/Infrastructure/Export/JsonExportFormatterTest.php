<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Export;

use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Export\JsonExportFormatter;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine\Fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function fopen;
use function json_decode;
use function rewind;
use function stream_get_contents;

use const JSON_THROW_ON_ERROR;

/**
 * The versioned JSON envelope.
 */
#[CoversClass(JsonExportFormatter::class)]
final class JsonExportFormatterTest extends TestCase
{
    /**
     * @param iterable<Extraction> $extractions
     *
     * @return array{int, string}
     */
    private function export(iterable $extractions): array
    {
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        $count = (new JsonExportFormatter())->write($extractions, new BankStatementType(), $out);
        rewind($out);

        return [$count, (string) stream_get_contents($out)];
    }

    public function testIdentity(): void
    {
        $formatter = new JsonExportFormatter();

        self::assertSame('json', $formatter->name());
        self::assertSame('application/json', $formatter->mediaType());
        self::assertSame('json', $formatter->extension());
    }

    public function testEnvelopeAndDocuments(): void
    {
        $type = new BankStatementType();
        $a    = ExtractionFactory::approved(['currency' => 'EUR', 'closing_balance' => '10.00'], [new SubjectRef('invoice', '42')], 0.98765);
        $b    = ExtractionFactory::approved([], [], null, '0190a1b2-c3d4-7e5f-8a6b-0123456789ac');

        [$count, $json] = $this->export([$a, $b]);
        $data           = Fixture::section(json_decode($json, true, 512, JSON_THROW_ON_ERROR));

        self::assertSame(2, $count);
        self::assertSame('nowo.document-extract', $data['format']);
        self::assertSame(1, $data['format_version']);
        self::assertSame('bank_statement', $data['document_type']);
        self::assertSame($type->schemaVersion(), $data['schema_version']);
        self::assertSame(
            ['id' => '0190a1b2-c3d4-7e5f-8a6b-0123456789ab', 'status' => 'approved', 'subjects' => [['type' => 'invoice', 'id' => '42']], 'approved_at' => '2026-02-01T10:00:00+00:00', 'engine' => 'norma43', 'confidence' => 0.988, 'data' => ['currency' => 'EUR', 'closing_balance' => '10.00']],
            Fixture::rows($data['documents'])[0],
        );
        self::assertNull(Fixture::rows($data['documents'])[1]['confidence']);
        self::assertSame([], Fixture::rows($data['documents'])[1]['subjects']);
    }

    public function testEmptyPayloadIsAnObjectAndSlashesAndUnicodeStayReadable(): void
    {
        [, $json] = $this->export([ExtractionFactory::approved([])]);
        self::assertStringContainsString('"data":{}', $json);

        [, $json] = $this->export([ExtractionFactory::approved(['bank' => 'Caja/Ñandú'])]);
        self::assertStringContainsString('"bank":"Caja/Ñandú"', $json);
    }

    public function testNoDocumentsGiveAnEmptyList(): void
    {
        [$count, $json] = $this->export([]);

        self::assertSame(0, $count);
        self::assertStringEndsWith('"documents":[]}', $json);
    }

    public function testConfidenceKeepsAZeroFraction(): void
    {
        [, $json] = $this->export([ExtractionFactory::approved([], [], 1.0)]);

        self::assertStringContainsString('"confidence":1.0', $json);
    }
}
