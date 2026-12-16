<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Types are registered by unique, well-formed names.
 */
#[CoversClass(DocumentTypeRegistry::class)]
final class DocumentTypeRegistryTest extends TestCase
{
    public function testLooksUpByName(): void
    {
        $a        = new FakeDocumentType('fake');
        $b        = new FakeDocumentType('other_type');
        $registry = new DocumentTypeRegistry([$a, $b]);

        self::assertSame($a, $registry->get('fake'));
        self::assertSame($b, $registry->get('other_type'));
        self::assertNull($registry->get('missing'));
        self::assertSame(['fake', 'other_type'], $registry->names());
    }

    public function testRefusesADuplicateName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DocumentTypeRegistry([new FakeDocumentType('fake'), new FakeDocumentType('fake')]);
    }

    public function testRefusesAMalformedName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DocumentTypeRegistry([new FakeDocumentType('Bad-Name')]);
    }
}
