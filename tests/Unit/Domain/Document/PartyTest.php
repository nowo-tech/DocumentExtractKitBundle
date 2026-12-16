<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function strlen;

/**
 * Party hydration, emptiness and matching keys.
 */
#[CoversClass(Party::class)]
final class PartyTest extends TestCase
{
    public function testFromArrayNormalises(): void
    {
        $p = Party::fromArray(['name' => "  Acme\n S.L. ", 'tax_id' => 'b-12.345.678', 'iban' => 'es91 2100 0418 4502 0005 1332', 'email' => ' Info@ACME.test ', 'country' => ' es ']);
        self::assertSame('Acme S.L.', $p->name);
        self::assertSame('B12345678', $p->taxId);
        self::assertSame('ES9121000418450200051332', $p->iban);
        self::assertSame('info@acme.test', $p->email);
        self::assertSame('ES', $p->country);
        self::assertSame(['name' => 'Acme S.L.', 'tax_id' => 'B12345678', 'iban' => 'ES9121000418450200051332', 'email' => 'info@acme.test', 'country' => 'ES'], $p->toArray());
    }

    public function testFromArrayRejectsBadValues(): void
    {
        $p = Party::fromArray(['name' => 5, 'tax_id' => 'bad#id', 'iban' => str_repeat('A', 40), 'email' => 'not-an-email', 'country' => 'ESP']);
        self::assertTrue($p->isEmpty());
        self::assertNull($p->country);
        self::assertNull(Party::fromArray(['email' => 7, 'country' => 7])->email);
        self::assertNull(Party::fromArray(['email' => '', 'country' => ''])->email);
        self::assertNull(Party::fromArray(['email' => str_repeat('a', 250) . '@b.test'])->email);
    }

    public function testFromNonArrayIsEmpty(): void
    {
        self::assertTrue(Party::fromArray('x')->isEmpty());
        self::assertTrue(Party::fromArray(null)->isEmpty());
        self::assertTrue((new Party())->isEmpty());
    }

    public function testIsEmptyIgnoresCountry(): void
    {
        self::assertTrue((new Party(country: 'ES'))->isEmpty());
        self::assertFalse((new Party(name: 'x'))->isEmpty());
        self::assertFalse((new Party(taxId: 'x'))->isEmpty());
        self::assertFalse((new Party(iban: 'x'))->isEmpty());
        self::assertFalse((new Party(email: 'x@y.test'))->isEmpty());
    }

    public function testKeysHashNormalisedIdentifiers(): void
    {
        $p = new Party(taxId: 'B12345678', iban: 'ES9121000418450200051332', email: 'info@acme.test');
        self::assertSame([
            hash('sha256', 'B12345678'),
            hash('sha256', 'ES9121000418450200051332'),
            hash('sha256', 'info@acme.test'),
        ], $p->keys());
        self::assertSame([], (new Party(name: 'only name'))->keys());
        self::assertCount(1, (new Party(iban: 'ES9121000418450200051332'))->keys());
    }

    public function testKeyNormalisesCaseAndPunctuation(): void
    {
        self::assertSame(Party::key('b-12.345.678'), Party::key(' B12345678 '));
        self::assertSame(Party::key('es91 2100'), Party::key('ES912100'));
        self::assertSame(Party::key('Info@Acme.TEST'), Party::key('info@acme.test'));
        self::assertNotSame(Party::key('a@b.test'), Party::key('ab.test'));
        self::assertSame(64, strlen(Party::key('x')));
    }
}
