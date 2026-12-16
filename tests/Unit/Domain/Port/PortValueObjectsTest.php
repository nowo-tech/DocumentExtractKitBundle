<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Port;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetDecision;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetRequest;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentAction;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportOptions;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfFacts;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScanVerdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Value objects and enums of the port layer.
 */
#[CoversClass(BudgetDecision::class)]
#[CoversClass(BudgetRequest::class)]
#[CoversClass(DocumentAction::class)]
#[CoversClass(EngineKind::class)]
#[CoversClass(ExportOptions::class)]
#[CoversClass(PdfFacts::class)]
#[CoversClass(ScanVerdict::class)]
final class PortValueObjectsTest extends TestCase
{
    public function testGrant(): void
    {
        $g = BudgetDecision::grant('res-1');
        self::assertTrue($g->granted);
        self::assertNull($g->reason);
        self::assertSame('res-1', $g->reservationId);
        self::assertNull(BudgetDecision::grant()->reservationId);
    }

    public function testDeny(): void
    {
        $at = new DateTimeImmutable('2026-01-01');
        $d  = BudgetDecision::deny('daily_cap', $at);
        self::assertFalse($d->granted);
        self::assertSame('daily_cap', $d->reason);
        self::assertSame($at, $d->retryAfter);
        self::assertNull(BudgetDecision::deny('x')->retryAfter);
    }

    public function testDecisionRejectsBadReason(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid budget reason.');
        BudgetDecision::deny('Daily Cap');
    }

    #[DataProvider('badReservations')]
    public function testDecisionRejectsBadReservation(string $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid reservation id.');
        BudgetDecision::grant($id);
    }

    /** @return iterable<string, array{string}> */
    public static function badReservations(): iterable
    {
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('a', 256)];
    }

    public function testBudgetRequest(): void
    {
        $r = new BudgetRequest(new TenantId('t'), new DocumentId('123e4567-e89b-42d3-a456-426614174000'), new ActorId('u'), [], 'anthropic', EngineKind::Remote, null, 3);
        self::assertSame(0, $r->estimatedInputTokens);
        self::assertSame(0, $r->maxOutputTokens);
        self::assertSame(EngineKind::Remote, $r->kind);
        self::assertSame(3, $r->pages);
    }

    public function testEnums(): void
    {
        self::assertSame(['view', 'upload', 'review', 'approve', 'link', 'erase', 'export'], array_map(static fn (DocumentAction $a): string => $a->value, DocumentAction::cases()));
        self::assertSame(['parser', 'local', 'remote'], array_map(static fn (EngineKind $a): string => $a->value, EngineKind::cases()));
        self::assertSame(ScanVerdict::Infected, ScanVerdict::from('infected'));
        self::assertCount(3, ScanVerdict::cases());
    }

    public function testExportOptionsDefaultsAndDialects(): void
    {
        $default = new ExportOptions();
        self::assertSame(',', $default->delimiter);
        self::assertSame('.', $default->decimal);
        self::assertFalse($default->bom);
        $eu = new ExportOptions(';', ',', true);
        self::assertTrue($eu->bom);
        self::assertSame("\t", (new ExportOptions("\t"))->delimiter);
        self::assertSame('|', (new ExportOptions('|', ','))->delimiter);
    }

    #[DataProvider('badDialects')]
    public function testExportOptionsRejects(string $delimiter, string $decimal): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ExportOptions($delimiter, $decimal);
    }

    /** @return iterable<string, array{string, string}> */
    public static function badDialects(): iterable
    {
        yield 'unknown delimiter' => ['#', '.'];
        yield 'unknown decimal' => [';', '-'];
        yield 'same char' => [',', ','];
    }

    public function testPdfFactsKeepThePagesAndTheLargestSide(): void
    {
        $facts = new PdfFacts(3, [[595.0, 842.0], [2000.0, 100.0]]);

        self::assertSame(3, $facts->pages);
        self::assertSame(2000.0, $facts->largestSide());
        self::assertSame(0.0, (new PdfFacts(1))->largestSide());
    }

    public function testPdfFactsNeedAPage(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PdfFacts(0);
    }
}
