<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Storage;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Infrastructure\Storage\FilesystemSourceStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function chmod;
use function dirname;
use function fclose;
use function file_put_contents;
use function glob;
use function is_dir;
use function is_file;
use function mkdir;
use function rmdir;
use function scandir;
use function sprintf;
use function stream_get_contents;
use function unlink;

/**
 * Private local source storage with per-tenant isolation.
 */
#[CoversClass(FilesystemSourceStore::class)]
final class FilesystemSourceStoreTest extends TestCase
{
    private const ID = '0190a1b2-c3d4-7e5f-8a6b-0123456789ab';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/dx-store-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        file_put_contents($this->root . '/upload.tmp', 'PDF-BYTES');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    private function remove(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $entry = $dir . '/' . $name;
            if (is_dir($entry)) {
                @chmod($entry, 0700);
                $this->remove($entry);
            } else {
                @unlink($entry);
            }
        }
        @rmdir($dir);
    }

    private function store(): FilesystemSourceStore
    {
        return new FilesystemSourceStore($this->root . '/store');
    }

    public function testPutThenReadRoundTripsAndKeepsTheReferenceOpaque(): void
    {
        $store     = $this->store();
        $reference = $store->put(new TenantId('acme'), new DocumentId(self::ID), $this->root . '/upload.tmp', 'application/pdf');

        self::assertMatchesRegularExpression('#\A[0-9a-f]{16}/01/' . self::ID . '\z#', $reference);
        self::assertStringNotContainsString('acme', $reference);
        $stream = $store->read(new TenantId('acme'), $reference);
        self::assertSame('PDF-BYTES', stream_get_contents($stream));
        fclose($stream);
        self::assertSame('0600', substr(sprintf('%o', fileperms($this->root . '/store/' . $reference)), -4));
        self::assertSame([], glob($this->root . '/store/*/*/*.part') ?: [], 'no partial file is left');
    }

    public function testAnotherTenantCannotReadOrDeleteTheReference(): void
    {
        $store     = $this->store();
        $reference = $store->put(new TenantId('acme'), new DocumentId(self::ID), $this->root . '/upload.tmp', 'application/pdf');

        try {
            $store->read(new TenantId('globex'), $reference);
            self::fail('expected the read to be refused');
        } catch (RuntimeException $e) {
            self::assertSame('Invalid source reference.', $e->getMessage());
        }
        try {
            $store->delete(new TenantId('globex'), $reference);
            self::fail('expected the delete to be refused');
        } catch (RuntimeException $e) {
            self::assertSame('Invalid source reference.', $e->getMessage());
        }
        self::assertTrue(is_file($this->root . '/store/' . $reference), 'the file survives');
    }

    #[DataProvider('hostileReferences')]
    public function testMalformedOrTraversingReferencesAreRefused(string $reference): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid source reference.');

        $this->store()->read(new TenantId('acme'), $reference);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileReferences(): iterable
    {
        yield 'traversal' => ['../../etc/passwd'];
        yield 'absolute' => ['/etc/passwd'];
        yield 'short hash' => ['abcd/01/' . self::ID];
        yield 'extra segment' => ['0123456789abcdef/01/' . self::ID . '/x'];
        yield 'dots in id' => ['0123456789abcdef/01/..' . str_repeat('a', 34)];
        yield 'empty' => [''];
    }

    public function testReadingAMissingFileFails(): void
    {
        $store     = $this->store();
        $reference = $store->put(new TenantId('acme'), new DocumentId(self::ID), $this->root . '/upload.tmp', 'application/pdf');
        $store->delete(new TenantId('acme'), $reference);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The source file cannot be read.');

        $store->read(new TenantId('acme'), $reference);
    }

    public function testDeleteRemovesTheFileAndIsIdempotent(): void
    {
        $store     = $this->store();
        $reference = $store->put(new TenantId('acme'), new DocumentId(self::ID), $this->root . '/upload.tmp', 'application/pdf');

        $store->delete(new TenantId('acme'), $reference);
        self::assertFalse(is_file($this->root . '/store/' . $reference));

        $store->delete(new TenantId('acme'), $reference);
        $this->addToAssertionCount(1);
    }

    public function testTwoTenantsGetDifferentDirectories(): void
    {
        $store = $this->store();
        $a     = $store->put(new TenantId('acme'), new DocumentId(self::ID), $this->root . '/upload.tmp', 'application/pdf');
        $b     = $store->put(new TenantId('globex'), new DocumentId(self::ID), $this->root . '/upload.tmp', 'application/pdf');

        self::assertNotSame($a, $b);
        self::assertNotSame(strstr($a, '/', true), strstr($b, '/', true));
    }

    public function testPutFailsWhenTheDirectoryCannotBeCreated(): void
    {
        file_put_contents($this->root . '/blocker', 'x');
        $store = new FilesystemSourceStore($this->root . '/blocker/sub');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The source directory cannot be created.');

        $store->put(new TenantId('acme'), new DocumentId(self::ID), $this->root . '/upload.tmp', 'application/pdf');
    }

    public function testPutFailsWhenTheSourceCannotBeCopied(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The source file cannot be written.');

        $this->store()->put(new TenantId('acme'), new DocumentId(self::ID), $this->root . '/missing.tmp', 'application/pdf');
    }

    public function testPutFailsWhenTheTargetCannotBeRenamed(): void
    {
        $store  = $this->store();
        $tenant = new TenantId('acme');
        $ref    = $store->put($tenant, new DocumentId(self::ID), $this->root . '/upload.tmp', 'application/pdf');
        // Replace the stored file with a non-empty directory: rename(file, dir) fails.
        unlink($this->root . '/store/' . $ref);
        mkdir($this->root . '/store/' . $ref);
        file_put_contents($this->root . '/store/' . $ref . '/keep', 'x');

        try {
            $store->put($tenant, new DocumentId(self::ID), $this->root . '/upload.tmp', 'application/pdf');
            self::fail('expected failure');
        } catch (RuntimeException $e) {
            self::assertSame('The source file cannot be written.', $e->getMessage());
        }
        self::assertFalse(is_file($this->root . '/store/' . $ref . '.part'), 'the partial file is cleaned');
    }

    public function testDeleteFailsWhenTheFileCannotBeUnlinked(): void
    {
        $store  = $this->store();
        $tenant = new TenantId('acme');
        $ref    = $store->put($tenant, new DocumentId(self::ID), $this->root . '/upload.tmp', 'application/pdf');
        chmod(dirname($this->root . '/store/' . $ref), 0500);

        try {
            if (is_writable(dirname($this->root . '/store/' . $ref))) {
                self::markTestSkipped('Running with privileges that ignore directory permissions.');
            }
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('The source file cannot be deleted.');
            $store->delete($tenant, $ref);
        } finally {
            chmod(dirname($this->root . '/store/' . $ref), 0700);
        }
    }
}
