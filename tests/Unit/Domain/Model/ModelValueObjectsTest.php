<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Model;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExactText;
use Nowo\DocumentExtractKitBundle\Domain\Model\SourceFile;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Identifier and source-file value objects.
 */
#[CoversClass(ExactText::class)]
#[CoversClass(ActorId::class)]
#[CoversClass(TenantId::class)]
#[CoversClass(DocumentId::class)]
#[CoversClass(SourceFile::class)]
final class ModelValueObjectsTest extends TestCase
{
    public function testExactTextAccepts(): void
    {
        self::assertSame('a b', ExactText::check('a b', 10, 'x'));
        self::assertSame('a', ExactText::check('a', 1, 'x'));
    }

    #[DataProvider('badTexts')]
    public function testExactTextRejects(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid thing.');
        ExactText::check($value, 5, 'thing');
    }

    /** @return iterable<string, array{string}> */
    public static function badTexts(): iterable
    {
        yield 'empty' => [''];
        yield 'too long' => ['abcdef'];
        yield 'leading space' => [' a'];
        yield 'trailing space' => ['a '];
        yield 'control char' => ["a\x01b"];
        yield 'trailing newline' => ["ab\n"];
        yield 'non ascii' => ['é'];
    }

    public function testActorId(): void
    {
        self::assertSame('user-1', (new ActorId('user-1'))->value);
        self::assertSame('system', (new ActorId(ActorId::SYSTEM))->value);
        $this->expectException(InvalidArgumentException::class);
        new ActorId(str_repeat('a', ActorId::MAX + 1));
    }

    public function testTenantId(): void
    {
        $a = new TenantId(TenantId::DEFAULT);
        self::assertTrue($a->equals(new TenantId('default')));
        self::assertFalse($a->equals(new TenantId('other')));
        $this->expectException(InvalidArgumentException::class);
        new TenantId('');
    }

    public function testDocumentId(): void
    {
        $uuid = '123e4567-e89b-42d3-a456-426614174000';
        self::assertSame($uuid, (new DocumentId($uuid))->value);
        self::assertTrue(DocumentId::isValid($uuid));
        self::assertFalse(DocumentId::isValid(strtoupper($uuid)));
        self::assertFalse(DocumentId::isValid($uuid . "\n"));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid document id.');
        new DocumentId('nope');
    }

    public function testSourceFileValid(): void
    {
        $file = new SourceFile('tenant/a:b.pdf_1-2', 'application/pdf', 0, str_repeat('a', 64), 1);
        self::assertSame('application/pdf', $file->mediaType);
        self::assertSame(1, $file->pages);
    }

    #[DataProvider('badSources')]
    public function testSourceFileRejects(string $reference, string $media, int $size, string $sha, int $pages): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SourceFile($reference, $media, $size, $sha, $pages);
    }

    /** @return iterable<string, array{string, string, int, string, int}> */
    public static function badSources(): iterable
    {
        $sha = str_repeat('a', 64);
        yield 'empty reference' => ['', 'application/pdf', 1, $sha, 1];
        yield 'bad reference chars' => ['a b', 'application/pdf', 1, $sha, 1];
        yield 'reference too long' => [str_repeat('a', 256), 'application/pdf', 1, $sha, 1];
        yield 'bad media type' => ['ref', 'PDF', 1, $sha, 1];
        yield 'negative size' => ['ref', 'application/pdf', -1, $sha, 1];
        yield 'zero pages' => ['ref', 'application/pdf', 1, $sha, 0];
        yield 'bad hash' => ['ref', 'application/pdf', 1, 'xyz', 1];
        yield 'uppercase hash' => ['ref', 'application/pdf', 1, str_repeat('A', 64), 1];
    }
}
