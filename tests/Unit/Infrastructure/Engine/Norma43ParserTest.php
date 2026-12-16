<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\AbstractBankFileParser;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\Norma43Parser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * AEB Norma 43 parsing on hand-made fixed-width files, plus the shared bank-parser defaults.
 */
#[CoversClass(Norma43Parser::class)]
#[CoversClass(AbstractBankFileParser::class)]
final class Norma43ParserTest extends TestCase
{
    public function testIdentityAndDefaults(): void
    {
        $parser = new Norma43Parser();
        $tenant = new TenantId('acme');

        self::assertSame('norma43', $parser->name());
        self::assertSame(EngineKind::Parser, $parser->kind());
        self::assertTrue($parser->isAvailable($tenant));
        self::assertNull($parser->region($tenant));
        self::assertNull($parser->retention($tenant));
        self::assertFalse($parser->meteredByHost());
        self::assertSame(0, $parser->estimate(Fixture::input('norma43.txt', 'text/plain'), new BankStatementType())->pages);
    }

    public function testSupportsOnlyBankStatementsOfTextTypesThatLookLikeNorma43(): void
    {
        $parser = new Norma43Parser();
        $bank   = new BankStatementType();

        self::assertTrue($parser->supports(Fixture::input('norma43.txt', 'text/plain'), $bank));
        self::assertTrue($parser->supports(Fixture::input('norma43.txt', 'text/csv'), $bank));
        self::assertFalse($parser->supports(Fixture::input('norma43.txt', 'application/pdf'), $bank));
        self::assertFalse($parser->supports(Fixture::input('norma43.txt', 'text/plain'), new ReceiptType()));
        self::assertFalse($parser->supports(Fixture::input('receipt.txt', 'text/plain'), $bank));
    }

    public function testExtractsHeaderMovementsExtraConceptAndBalances(): void
    {
        $candidate = (new Norma43Parser())->extract(Fixture::input('norma43.txt', 'text/plain'), new BankStatementType());

        self::assertSame(1.0, $candidate->defaultConfidence);
        self::assertSame(1, $candidate->usage->pages);
        self::assertNull($candidate->text);
        self::assertSame(
            [
                'account'         => ['name' => 'EMPRESA EJEMPLO SL', 'iban' => Norma43Parser::iban('2100', '0418', '0200051332')],
                'currency'        => 'EUR',
                'period_start'    => '2026-01-01',
                'period_end'      => '2026-01-31',
                'opening_balance' => '1000.00',
                'closing_balance' => '1274.50',
                'movements'       => [
                    [
                        'date'        => '2026-01-05',
                        'value_date'  => '2026-01-06',
                        'amount'      => '-25.50',
                        'description' => 'FACTURA 2026-001 ALQUILER ENERO',
                        'reference'   => 'REF000000001 PAGO PROVEEDOR',
                    ],
                    [
                        'date'        => '2026-01-10',
                        'value_date'  => '2026-01-10',
                        'amount'      => '300.00',
                        'description' => null,
                        'reference'   => null,
                    ],
                ],
            ],
            $candidate->fields,
        );
    }

    public function testBuildsTheKnownSpanishIban(): void
    {
        self::assertSame('ES9121000418450200051332', Norma43Parser::iban('2100', '0418', '0200051332'));
        self::assertNull(Norma43Parser::iban('21', '0418', '0200051332'));
        self::assertNull(Norma43Parser::iban('2100', 'ABCD', '0200051332'));
        self::assertNull(Norma43Parser::iban('2100', '0418', '02000'));
    }

    #[DataProvider('controlDigitAccounts')]
    public function testControlDigitBranches(string $bank, string $branch, string $account): void
    {
        $iban = Norma43Parser::iban($bank, $branch, $account);

        self::assertNotNull($iban);
        self::assertMatchesRegularExpression('/\AES\d{22}\z/', $iban);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function controlDigitAccounts(): iterable
    {
        // 11 - sum % 11 == 11 (sum % 11 == 0), == 10, and an ordinary digit.
        yield 'sum multiple of 11' => ['0000', '0000', '0000000000'];
        yield 'digit ten' => ['0000', '0000', '0000000001'];
        yield 'ordinary digit' => ['2100', '0418', '0200051332'];
        yield 'another account' => ['0049', '1500', '0512345678'];
    }

    public function testLatin1FileIsConvertedToUtf8(): void
    {
        $candidate = (new Norma43Parser())->extract(Fixture::input('norma43-latin1.txt', 'text/plain'), new BankStatementType());

        self::assertSame('EMPRESA AÑO SL', Fixture::section($candidate->fields['account'])['name']);
        self::assertCount(1, Fixture::rows($candidate->fields['movements']));
        self::assertSame('300.00', Fixture::rows($candidate->fields['movements'])[0]['amount']);
    }

    public function testIgnoresRecordsOutsideTheAccountAndStopsAtASecondHeader(): void
    {
        $candidate = (new Norma43Parser())->extract(Fixture::input('norma43-edge.txt', 'text/plain'), new BankStatementType());

        self::assertNull($candidate->fields['currency']);
        self::assertCount(1, Fixture::rows($candidate->fields['movements']));
        self::assertNull(Fixture::rows($candidate->fields['movements'])[0]['date']);
        self::assertNull(Fixture::rows($candidate->fields['movements'])[0]['amount']);
        self::assertSame('MORE', Fixture::rows($candidate->fields['movements'])[0]['description']);
        // The `33` record carries no valid balance, and the second account's movement is not read.
        self::assertNull($candidate->fields['closing_balance']);
    }

    public function testDeclinesAFileWithoutAHeaderRecord(): void
    {
        $this->expectException(EngineDeclinedException::class);

        (new Norma43Parser())->extract(Fixture::input('receipt.txt', 'text/plain'), new BankStatementType());
    }
}
