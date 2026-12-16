<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Model;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Subject reference: validation, equality, de-duplication and array round trips.
 */
#[CoversClass(SubjectRef::class)]
final class SubjectRefTest extends TestCase
{
    public function testConstructAndArray(): void
    {
        $s = new SubjectRef('crm.company', 'c-1');
        self::assertSame(['type' => 'crm.company', 'id' => 'c-1'], $s->toArray());
        self::assertTrue($s->equals(new SubjectRef('crm.company', 'c-1')));
        self::assertFalse($s->equals(new SubjectRef('crm.company', 'c-2')));
        self::assertFalse($s->equals(new SubjectRef('crm.person', 'c-1')));
    }

    public function testInvalidType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid subject type.');
        new SubjectRef('Company', 'x');
    }

    public function testInvalidId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SubjectRef('company', str_repeat('x', SubjectRef::MAX_ID + 1));
    }

    public function testFromNullable(): void
    {
        self::assertNull(SubjectRef::fromNullable(null, null));
        self::assertEquals(new SubjectRef('a', 'b'), SubjectRef::fromNullable('a', 'b'));
    }

    public function testFromNullableNeedsBoth(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SubjectRef::fromNullable('a', null);
    }

    public function testFromNullableNeedsBothTypeMissing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SubjectRef::fromNullable(null, 'b');
    }

    public function testUniqueKeepsLastOfEachAndReindexes(): void
    {
        $a1  = new SubjectRef('a', '1');
        $a2  = new SubjectRef('a', '1');
        $b   = new SubjectRef('a', '2');
        $out = SubjectRef::unique([$a1, $b, $a2]);
        self::assertSame([0, 1], array_keys($out));
        self::assertSame($a2, $out[0]);
        self::assertSame($b, $out[1]);
        self::assertSame([], SubjectRef::unique([]));
        self::assertCount(1, SubjectRef::unique((static function () use ($a1): iterable {
            yield $a1;
            yield $a1;
        })()));
    }

    public function testListFromArrayDropsInvalidItemsAndDuplicates(): void
    {
        $list = SubjectRef::listFromArray([
            ['type' => 'a', 'id' => '1'],
            ['type' => 'a', 'id' => '1'],
            ['type' => 'BAD', 'id' => '1'],
            ['type' => 'a', 'id' => ''],
            ['type' => 'a'],
            ['type' => 3, 'id' => '1'],
            'string',
            ['type' => 'b', 'id' => '2'],
        ]);
        self::assertSame([['type' => 'a', 'id' => '1'], ['type' => 'b', 'id' => '2']], SubjectRef::listToArray($list));
    }

    public function testListToArray(): void
    {
        self::assertSame([], SubjectRef::listToArray([]));
    }
}
