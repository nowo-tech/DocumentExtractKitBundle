<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\Camt053Parser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function file_get_contents;

/**
 * ISO 20022 CAMT.053 statements, including the hostile-XML refusals.
 */
#[CoversClass(Camt053Parser::class)]
final class Camt053ParserTest extends TestCase
{
    public function testIdentityAndSupports(): void
    {
        $parser = new Camt053Parser();
        $bank   = new BankStatementType();

        self::assertSame('camt053', $parser->name());
        self::assertTrue($parser->supports(Fixture::input('camt053.xml', 'application/xml'), $bank));
        self::assertFalse($parser->supports(Fixture::input('statement.ofx', 'application/xml'), $bank));
        self::assertFalse($parser->supports(Fixture::input('camt053.xml', 'application/pdf'), $bank));
    }

    public function testReadsAccountBalancesAndEntries(): void
    {
        $candidate = (new Camt053Parser())->extract(Fixture::input('camt053.xml', 'application/xml'), new BankStatementType());
        $fields    = $candidate->fields;

        self::assertSame(['name' => 'Empresa Ejemplo SL', 'iban' => 'ES9121000418450200051332'], $fields['account']);
        self::assertSame('CAIXESBBXXX', $fields['bank']);
        self::assertSame('EUR', $fields['currency']);
        self::assertSame('2026-01-01T00:00:00', $fields['period_start']);
        self::assertSame('2026-01-31T23:59:59', $fields['period_end']);
        self::assertSame('1000.00', $fields['opening_balance']);
        self::assertSame('1274.50', $fields['closing_balance']);
        self::assertCount(3, Fixture::rows($fields['movements']));
        self::assertSame(
            ['date' => '2026-01-05', 'value_date' => '2026-01-06', 'amount' => '-25.50', 'description' => 'Pago proveedor', 'reference' => 'REF-1'],
            Fixture::rows($fields['movements'])[0],
        );
        self::assertSame('Transferencia recibida', Fixture::rows($fields['movements'])[1]['description']);
        self::assertSame('300.00', Fixture::rows($fields['movements'])[1]['amount']);
        self::assertNull(Fixture::rows($fields['movements'])[1]['value_date']);
        self::assertNull(Fixture::rows($fields['movements'])[2]['amount'], 'a non-numeric amount is not guessed');
        self::assertSame(1.0, $candidate->defaultConfidence);
    }

    public function testMissingPartsAreNull(): void
    {
        $fields = (new Camt053Parser())->extract(Fixture::input('camt053-minimal.xml', 'application/xml'), new BankStatementType())->fields;

        self::assertSame('ES9121000418450200051332', Fixture::section($fields['account'])['iban']);
        self::assertNull(Fixture::section($fields['account'])['name']);
        self::assertNull($fields['bank']);
        self::assertNull($fields['opening_balance'], 'only an ITBD balance is present');
        self::assertNull($fields['closing_balance']);
        self::assertSame([], Fixture::rows($fields['movements']));
    }

    public function testRefusesADocumentType(): void
    {
        $this->expectException(EngineDeclinedException::class);

        (new Camt053Parser())->extract(Fixture::input('camt053-doctype.xml', 'application/xml'), new BankStatementType());
    }

    public function testRefusesADocumentTypeTheByteCheckCannotSee(): void
    {
        self::assertStringNotContainsString('<!DOCTYPE', (string) file_get_contents(Fixture::path('camt053-doctype-utf16.xml')));
        $this->expectException(EngineDeclinedException::class);

        (new Camt053Parser())->extract(Fixture::input('camt053-doctype-utf16.xml', 'application/xml'), new BankStatementType());
    }

    public function testDeclinesMalformedXml(): void
    {
        $this->expectException(EngineDeclinedException::class);

        (new Camt053Parser())->extract(Fixture::input('camt053-broken.xml', 'application/xml'), new BankStatementType());
    }

    public function testDeclinesADocumentWithoutAStatement(): void
    {
        $this->expectException(EngineDeclinedException::class);

        (new Camt053Parser())->extract(Fixture::input('camt053-nostmt.xml', 'application/xml'), new BankStatementType());
    }
}
