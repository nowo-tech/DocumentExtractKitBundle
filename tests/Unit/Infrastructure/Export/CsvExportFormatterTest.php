<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Export;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportOptions;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Export\CsvExportFormatter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function fopen;
use function rewind;
use function stream_get_contents;

/**
 * CSV dialect, subjects column, formula-injection guard and number formats.
 */
#[CoversClass(CsvExportFormatter::class)]
final class CsvExportFormatterTest extends TestCase
{
    /**
     * @param iterable<Extraction> $extractions
     *
     * @return array{int, string}
     */
    private function export(iterable $extractions, string $table = 'movements', ExportOptions $options = new ExportOptions()): array
    {
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        $count = (new CsvExportFormatter())->write($extractions, new BankStatementType(), $out, $table, $options);
        rewind($out);

        return [$count, (string) stream_get_contents($out)];
    }

    public function testIdentity(): void
    {
        $formatter = new CsvExportFormatter();

        self::assertSame('csv', $formatter->name());
        self::assertSame('text/csv; charset=utf-8', $formatter->mediaType());
        self::assertSame('csv', $formatter->extension());
    }

    public function testMovementsTableHasOneRowPerMovementWithMetaColumns(): void
    {
        $extraction = ExtractionFactory::approved(
            ['movements' => [
                ['date' => '2026-01-05', 'amount' => '-25.50', 'description' => 'Pago', 'reference' => 'R1', 'balance' => '974.50'],
                ['date' => '2026-01-10', 'amount' => '300.00'],
            ]],
            [new SubjectRef('invoice', '42'), new SubjectRef('customer', 'c-1')],
        );

        [$count, $csv] = $this->export([$extraction]);

        self::assertSame(1, $count);
        self::assertSame(
            "document_id,subjects,approved_at,position,date,value_date,amount,description,reference,balance\r\n"
            . "0190a1b2-c3d4-7e5f-8a6b-0123456789ab,invoice:42 customer:c-1,2026-02-01T10:00:00+00:00,1,2026-01-05,,-25.50,Pago,R1,974.50\r\n"
            . "0190a1b2-c3d4-7e5f-8a6b-0123456789ab,invoice:42 customer:c-1,2026-02-01T10:00:00+00:00,2,2026-01-10,,300.00,,,\r\n",
            $csv,
        );
    }

    public function testHeaderTableHasOneRowPerDocumentAndEmptySubjects(): void
    {
        $payload = ['account' => ['name' => 'ACME', 'iban' => 'ES9121000418450200051332'], 'currency' => 'EUR', 'closing_balance' => '10.00'];

        [$count, $csv] = $this->export([ExtractionFactory::approved($payload), ExtractionFactory::approved($payload, id: '0190a1b2-c3d4-7e5f-8a6b-0123456789ac')], 'header');

        self::assertSame(2, $count);
        $rows = explode("\r\n", rtrim($csv, "\r\n"));
        self::assertCount(3, $rows);
        self::assertStringStartsWith('document_id,subjects,approved_at,account_name,', $rows[0]);
        self::assertStringStartsWith('0190a1b2-c3d4-7e5f-8a6b-0123456789ab,,2026-02-01T10:00:00+00:00,ACME,,ES9121000418450200051332,', $rows[1]);
    }

    public function testUnknownTableWritesOnlyTheMetaHeader(): void
    {
        [$count, $csv] = $this->export([ExtractionFactory::approved([])], 'nope');

        self::assertSame(1, $count);
        self::assertSame("document_id,subjects,approved_at\r\n", $csv);
    }

    public function testNoExtractionsStillWritesTheHeader(): void
    {
        [$count, $csv] = $this->export([], 'movements');

        self::assertSame(0, $count);
        self::assertStringStartsWith('document_id,subjects,approved_at,position,date,', $csv);
    }

    public function testSemicolonDialectWithCommaDecimalAndBom(): void
    {
        $extraction = ExtractionFactory::approved(['movements' => [['date' => '2026-01-05', 'amount' => '-1234.50', 'description' => 'a;b']]]);

        [, $csv] = $this->export([$extraction], 'movements', new ExportOptions(';', ',', true));

        self::assertStringStartsWith("\xEF\xBB\xBFdocument_id;subjects;approved_at;position;", $csv);
        self::assertStringContainsString(";2026-01-05;;-1234,50;\"a;b\";;\r\n", $csv);
    }

    public function testNoBomByDefault(): void
    {
        [, $csv] = $this->export([ExtractionFactory::approved([])], 'header');

        self::assertStringStartsWith('document_id', $csv);
    }

    #[DataProvider('cells')]
    public function testCellEscaping(?string $value, string $expected): void
    {
        self::assertSame($expected, CsvExportFormatter::cell($value));
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function cells(): iterable
    {
        yield 'null' => [null, ''];
        yield 'empty' => ['', ''];
        yield 'plain' => ['Pago', 'Pago'];
        yield 'delimiter' => ['a,b', '"a,b"'];
        yield 'quote doubled' => ['say "hi"', '"say ""hi"""'];
        yield 'line feed' => ["a\nb", "\"a\nb\""];
        yield 'carriage return' => ["a\rb", "\"a\rb\""];
        yield 'number stays number' => ['-25.50', '-25.50'];
        yield 'integer stays number' => ['300', '300'];
        yield 'equals formula' => ['=SUM(A1)', "'=SUM(A1)"];
        yield 'plus formula' => ['+1+1x', "'+1+1x"];
        yield 'minus formula' => ['-cmd', "'-cmd"];
        yield 'at formula' => ['@SUM(1)', "'@SUM(1)"];
        yield 'tab formula' => ["\tx", "'\tx"];
        yield 'cr formula quoted' => ["\rx", "\"'\rx\""];
        yield 'formula with comma' => ['=A1,B1', "\"'=A1,B1\""];
        yield 'number-like with e' => ['1e5', '1e5'];
    }

    public function testDecimalSeparatorOnlyAppliesToPlainNumbers(): void
    {
        $options = new ExportOptions(';', ',');

        self::assertSame('12,50', CsvExportFormatter::cell('12.50', $options));
        self::assertSame('1.2.3', CsvExportFormatter::cell('1.2.3', $options));
        self::assertSame('"a;b"', CsvExportFormatter::cell('a;b', $options));
        self::assertSame('a,b', CsvExportFormatter::cell('a,b', $options));
    }

    public function testFormulaInDescriptionIsNeutralisedInTheExport(): void
    {
        $extraction = ExtractionFactory::approved(['movements' => [['description' => '=HYPERLINK("http://x")']]]);

        [, $csv] = $this->export([$extraction]);

        self::assertStringContainsString(",\"'=HYPERLINK(\"\"http://x\"\")\",", $csv);
    }

    public function testInvalidDialectsAreRefusedByTheOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ExportOptions(',', ',');
    }
}
