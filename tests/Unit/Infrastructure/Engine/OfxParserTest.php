<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\OfxParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * OFX 1.x (SGML) and 2.x (XML) statements.
 */
#[CoversClass(OfxParser::class)]
final class OfxParserTest extends TestCase
{
    public function testIdentityAndSupports(): void
    {
        $parser = new OfxParser();
        $bank   = new BankStatementType();

        self::assertSame('ofx', $parser->name());
        self::assertTrue($parser->supports(Fixture::input('statement.ofx', 'text/plain'), $bank));
        self::assertTrue($parser->supports(Fixture::input('statement-complete.ofx', 'application/xml'), $bank));
        self::assertFalse($parser->supports(Fixture::input('norma43.txt', 'text/plain'), $bank));
    }

    public function testReadsSgmlStatementAndLeavesOpeningBalanceUnconfirmedWhenAnAmountIsBad(): void
    {
        $candidate = (new OfxParser())->extract(Fixture::input('statement.ofx', 'text/plain'), new BankStatementType());
        $fields    = $candidate->fields;

        self::assertSame(['iban' => 'ES9121000418450200051332'], $fields['account']);
        self::assertSame('2100', $fields['bank']);
        self::assertSame('EUR', $fields['currency']);
        self::assertSame('2026-01-01', $fields['period_start']);
        self::assertSame('2026-01-31', $fields['period_end']);
        self::assertSame('1274.50', $fields['closing_balance']);
        self::assertNull($fields['opening_balance'], 'a non-canonical amount makes the sum unreliable');
        self::assertCount(3, Fixture::rows($fields['movements']));
        self::assertSame(
            ['date' => '2026-01-05', 'value_date' => '2026-01-06', 'amount' => '-25.50', 'description' => 'Pago & proveedor Enero', 'reference' => 'F1'],
            Fixture::rows($fields['movements'])[0],
        );
        self::assertSame('Cliente', Fixture::rows($fields['movements'])[1]['description']);
        self::assertNull(Fixture::rows($fields['movements'])[1]['value_date']);
        self::assertNull(Fixture::rows($fields['movements'])[2]['date']);
        self::assertNull(Fixture::rows($fields['movements'])[2]['description']);
        self::assertSame(['opening_balance' => 0.9], $candidate->fieldConfidence);
        self::assertSame(1.0, $candidate->defaultConfidence);
        self::assertSame(1, $candidate->usage->pages);
    }

    public function testDerivesTheOpeningBalanceFromAClosedXmlStatement(): void
    {
        $fields = (new OfxParser())->extract(Fixture::input('statement-complete.ofx', 'application/xml'), new BankStatementType())->fields;

        // closing 1274.50 - (-25.50 + 300.00) = 1000.00
        self::assertSame('1000.00', $fields['opening_balance']);
        self::assertSame('1274.50', $fields['closing_balance']);
        self::assertCount(2, Fixture::rows($fields['movements']));
        self::assertNull(Fixture::rows($fields['movements'])[1]['description']);
    }

    public function testDeclinesAFileWithoutAStatement(): void
    {
        $this->expectException(EngineDeclinedException::class);

        (new OfxParser())->extract(Fixture::input('nostatement.ofx', 'text/plain'), new BankStatementType());
    }
}
