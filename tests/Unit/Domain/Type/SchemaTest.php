<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Type\Schema;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Fixtures\Dig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * JSON-schema building blocks used by the document types.
 */
#[CoversClass(Schema::class)]
final class SchemaTest extends TestCase
{
    public function testObjectRequiresEveryPropertyAndForbidsExtras(): void
    {
        $s = Schema::object(['a' => Schema::text('A'), 'b' => Schema::text('B')]);
        self::assertSame('object', $s['type']);
        self::assertSame(['a', 'b'], $s['required']);
        self::assertFalse($s['additionalProperties']);
        self::assertArrayNotHasKey('description', $s);
        self::assertSame('desc', Schema::object([], 'desc')['description']);
    }

    public function testScalars(): void
    {
        self::assertSame([['type' => 'string'], ['type' => 'null']], Schema::text('t')['anyOf']);
        self::assertStringContainsString('Decimal string with a dot', Dig::str(Schema::amount('Total.'), 'description'));
        self::assertStringStartsWith('Total.', Dig::str(Schema::amount('Total.'), 'description'));
        self::assertSame('date', Dig::at(Schema::date('d'), 'anyOf', 0, 'format'));
        self::assertSame(['x', 'y'], Dig::at(Schema::choice(['x', 'y'], 'c'), 'anyOf', 0, 'enum'));
        self::assertSame(['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'l'], Schema::list(['type' => 'string'], 'l'));
    }

    public function testComposites(): void
    {
        $party = Schema::party('P');
        self::assertSame(['name', 'tax_id', 'iban', 'email', 'country'], $party['required']);
        self::assertSame('P', $party['description']);
        self::assertSame(['rate', 'base', 'amount'], Schema::tax()['required']);
        self::assertSame(['description', 'quantity', 'unit_price', 'tax_rate', 'amount'], Schema::line()['required']);
    }
}
