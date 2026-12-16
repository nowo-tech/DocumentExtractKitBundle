<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Validation;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Severity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Validation issue value object and its (de)serialisation.
 */
#[CoversClass(Issue::class)]
#[CoversClass(Severity::class)]
final class IssueTest extends TestCase
{
    public function testFactories(): void
    {
        $error = Issue::error('TOTAL_MISMATCH', 'total');
        self::assertSame(Severity::Error, $error->severity);
        self::assertSame('total', $error->field);

        $warning = Issue::warning('CURRENCY_MISSING');
        self::assertSame(Severity::Warning, $warning->severity);
        self::assertSame('', $warning->field);
    }

    public function testToArrayAndBack(): void
    {
        $issue = Issue::warning('NO_MOVEMENTS', 'movements.0.date');
        $data  = $issue->toArray();
        self::assertSame(['code' => 'NO_MOVEMENTS', 'field' => 'movements.0.date', 'severity' => 'warning'], $data);
        self::assertEquals($issue, Issue::fromArray($data));
    }

    #[DataProvider('invalid')]
    public function testConstructorRejects(string $code, string $field): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Issue($code, $field);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalid(): iterable
    {
        yield 'lower-case code' => ['bad', ''];
        yield 'one-letter code' => ['A', ''];
        yield 'code too long' => [str_repeat('A', 49), ''];
        yield 'upper-case field' => ['OK', 'Total'];
        yield 'field too long' => ['OK', str_repeat('a', 129)];
    }

    public function testFromArrayReturnsNullOnBadInput(): void
    {
        self::assertNull(Issue::fromArray([]));
        self::assertNull(Issue::fromArray(['code' => 'OK', 'field' => '', 'severity' => 'fatal']));
        self::assertNull(Issue::fromArray(['code' => 'OK', 'field' => '', 'severity' => 3]));
        self::assertNull(Issue::fromArray(['code' => 1, 'field' => '', 'severity' => 'error']));
        self::assertNull(Issue::fromArray(['code' => 'OK', 'field' => null, 'severity' => 'error']));
        self::assertNull(Issue::fromArray(['code' => 'bad', 'field' => '', 'severity' => 'error']));
    }
}
