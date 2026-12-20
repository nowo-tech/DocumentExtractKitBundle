<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Type\Schema;
use Nowo\DocumentExtractKitBundle\Domain\Type\SchemaConformance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function is_array;

/**
 * Strict shape check of engine answers: closed objects, required keys, types, enums, anyOf, list caps.
 */
#[CoversClass(SchemaConformance::class)]
final class SchemaConformanceTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, array<string, mixed>, bool}>
     */
    public static function cases(): iterable
    {
        $object = Schema::object(['total' => Schema::amount('Total.'), 'kind' => Schema::choice(['a', 'b'], 'Kind.')]);

        yield 'closed object' => [['total' => '1.00', 'kind' => 'a'], $object, true];
        yield 'nullable values' => [['total' => null, 'kind' => null], $object, true];
        yield 'unknown key' => [['total' => '1.00', 'kind' => 'a', 'action' => 'approve'], $object, false];
        yield 'missing required key' => [['total' => '1.00'], $object, false];
        yield 'wrong type' => [['total' => 12, 'kind' => 'a'], $object, false];
        yield 'enum outside list' => [['total' => '1.00', 'kind' => 'c'], $object, false];
        yield 'list instead of object' => [['1.00', 'a'], $object, false];
        yield 'scalar instead of object' => ['x', $object, false];
        yield 'empty object' => [[], ['type' => 'object'], true];
        yield 'open object keeps extra keys' => [['a' => 1, 'b' => 2], ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]], true];
        yield 'open object checks known keys' => [['a' => 'x'], ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]], false];
        yield 'property schema not an array is ignored' => [['a' => 'x'], ['type' => 'object', 'properties' => ['a' => true]], true];
        yield 'bad required entry' => [['a' => 1], ['type' => 'object', 'required' => [1.5]], false];
        yield 'list' => [[['amount' => '1']], Schema::list(Schema::object(['amount' => Schema::amount('A.')]), 'L.'), true];
        yield 'list item wrong' => [[['amount' => 1]], Schema::list(Schema::object(['amount' => Schema::amount('A.')]), 'L.'), false];
        yield 'object instead of list' => [['a' => 1], ['type' => 'array'], false];
        yield 'list without items' => [[1, 'x'], ['type' => 'array'], true];
        yield 'list above maxItems' => [[1, 2, 3], ['type' => 'array', 'maxItems' => 2], false];
        yield 'list at maxItems' => [[1, 2], ['type' => 'array', 'maxItems' => 2], true];
        yield 'string above maxLength' => ['abcd', ['type' => 'string', 'maxLength' => 3], false];
        yield 'string at maxLength' => ['abç', ['type' => 'string', 'maxLength' => 3], true];
        yield 'number int' => [3, ['type' => 'number'], true];
        yield 'number float' => [3.5, ['type' => 'number'], true];
        yield 'number string' => ['3', ['type' => 'number'], false];
        yield 'integer float' => [3.5, ['type' => 'integer'], false];
        yield 'boolean' => [true, ['type' => 'boolean'], true];
        yield 'boolean int' => [1, ['type' => 'boolean'], false];
        yield 'null' => [null, ['type' => 'null'], true];
        yield 'unknown type' => ['x', ['type' => 'decimal'], false];
        yield 'type not a string' => ['x', ['type' => [1]], false];
        yield 'no type' => [['anything'], [], true];
        yield 'anyOf none matches' => [3, ['anyOf' => [['type' => 'string'], 'broken']], false];
        yield 'anyOf without type' => ['x', ['anyOf' => [['type' => 'string']]], true];
        yield 'enum strict' => [1, ['enum' => ['1']], false];
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('cases')]
    public function testMatches(mixed $value, array $schema, bool $expected): void
    {
        self::assertSame($expected, SchemaConformance::matches($value, $schema));
    }

    public function testTheBundleTypesAcceptTheirOwnEmptyShapes(): void
    {
        foreach ([new InvoiceType(), new ReceiptType(), new BankStatementType()] as $type) {
            $empty = self::empty($type->jsonSchema());
            self::assertIsArray($empty);
            self::assertTrue(SchemaConformance::matches($empty, $type->jsonSchema()), $type->name());
            self::assertFalse(SchemaConformance::matches($empty + ['status' => 'approved'], $type->jsonSchema()), $type->name() . ' refuses an extra key');
        }
    }

    /**
     * The emptiest value of a schema: objects with every property empty, empty lists, nulls.
     *
     * @param array<array-key, mixed> $schema
     */
    private static function empty(array $schema): mixed
    {
        $properties = $schema['properties'] ?? null;

        return match (true) {
            ($schema['type'] ?? null) === 'object' && is_array($properties) => array_map(static fn (mixed $p): mixed => is_array($p) ? self::empty($p) : null, $properties),
            ($schema['type'] ?? null) === 'array'                           => [],
            default                                                         => null,
        };
    }
}
