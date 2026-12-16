<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Extraction;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Engine usage figures: non-negative and ISO 4217 cost currency.
 */
#[CoversClass(EngineUsage::class)]
final class EngineUsageTest extends TestCase
{
    public function testDefaults(): void
    {
        $u = new EngineUsage();
        self::assertSame(0, $u->pages);
        self::assertNull($u->inputTokens);
        self::assertNull($u->estimatedCostMicros);
        self::assertTrue($u->costEstimated);
    }

    public function testFullUsage(): void
    {
        $u = new EngineUsage(2, 100, 50, 1234, 'USD', false);
        self::assertSame(1234, $u->estimatedCostMicros);
        self::assertSame('USD', $u->costCurrency);
        self::assertFalse($u->costEstimated);
    }

    public function testZeroIsAllowed(): void
    {
        self::assertSame(0, (new EngineUsage(0, 0, 0, 0, 'EUR'))->estimatedCostMicros);
    }

    #[DataProvider('invalid')]
    public function testRejects(int $pages, ?int $in, ?int $out, ?int $cost, ?string $currency, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new EngineUsage($pages, $in, $out, $cost, $currency);
    }

    /** @return iterable<string, array{int, ?int, ?int, ?int, ?string, string}> */
    public static function invalid(): iterable
    {
        yield 'negative pages' => [-1, null, null, null, null, 'negative'];
        yield 'negative input' => [0, -1, null, null, null, 'negative'];
        yield 'negative output' => [0, null, -1, null, null, 'negative'];
        yield 'negative cost' => [0, null, null, -1, 'EUR', 'negative'];
        yield 'lower-case currency' => [0, null, null, null, 'eur', 'ISO 4217'];
        yield 'four letter currency' => [0, null, null, null, 'EURO', 'ISO 4217'];
        yield 'cost without currency' => [0, null, null, 5, null, 'needs its currency'];
    }
}
