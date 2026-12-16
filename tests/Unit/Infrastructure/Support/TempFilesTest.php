<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Support;

use LogicException;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function fclose;
use function fopen;
use function fwrite;
use function glob;
use function rewind;

/**
 * Private scratch files: per-call directory, stream copies, safe removal.
 */
#[CoversClass(TempFiles::class)]
final class TempFilesTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/dx-temp-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->base . '/*') ?: [] as $file) {
            is_dir($file) ? @rmdir($file) : @unlink($file);
        }
        @rmdir($this->base);
    }

    public function testWithGivesAPrivateFileAndRemovesItAfterwards(): void
    {
        $temp = new TempFiles($this->base);
        $file = '';
        $dir  = '';
        $mode = 0;
        $body = '';

        $result = $temp->with('BYTES', 'pdf', static function (string $f, string $d) use (&$file, &$dir, &$mode, &$body): string {
            $file = $f;
            $dir  = $d;
            $mode = (int) fileperms($d) & 0777;
            $body = (string) file_get_contents($f);
            file_put_contents($d . '/page-1.png', 'x');

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame('BYTES', $body);
        self::assertStringEndsWith('/input.pdf', $file);
        self::assertSame(0700, $mode);
        self::assertDirectoryDoesNotExist($dir, 'leftovers are removed with the directory');
    }

    public function testWithRemovesTheDirectoryWhenTheWorkThrows(): void
    {
        $temp = new TempFiles($this->base);
        $dir  = '';

        $this->expectException(LogicException::class);

        try {
            $temp->with('x', 'png', static function (string $file, string $d) use (&$dir): int {
                $dir = $d;

                throw new LogicException('boom');
            });
        } finally {
            self::assertNotSame('', $dir);
            self::assertDirectoryDoesNotExist($dir);
        }
    }

    public function testWithFailsWhenTheWorkDirectoryCannotBeCreated(): void
    {
        mkdir($this->base);
        file_put_contents($this->base . '/blocker', 'x');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The work directory cannot be created.');

        (new TempFiles($this->base . '/blocker/sub'))->with('x', 'pdf', static fn (): int => 1);
    }

    public function testWithFailsWhenTheDirectoryCannotBeCreated(): void
    {
        mkdir($this->base, 0500);

        try {
            if (is_writable($this->base)) {
                self::markTestSkipped('Running with privileges that ignore directory permissions.');
            }
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('The temporary directory cannot be created.');
            (new TempFiles($this->base))->with('x', 'pdf', static fn (): int => 1);
        } finally {
            chmod($this->base, 0700);
        }
    }

    public function testWithFailsWhenTheFileCannotBeWritten(): void
    {
        // An extension with a slash points into a missing sub-directory.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The temporary file cannot be written.');

        (new TempFiles($this->base))->with('x', 'a/b', static fn (): int => 1);
    }

    public function testFromStreamCopiesToAPrivateFileAndRemoveDeletesIt(): void
    {
        $temp   = new TempFiles($this->base);
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        fwrite($stream, 'source bytes');
        rewind($stream);

        $path = $temp->fromStream($stream);

        self::assertStringStartsWith($this->base . '/src-', $path);
        self::assertSame('source bytes', file_get_contents($path));
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertIsResource($stream, 'the stream is not closed');
        fclose($stream);

        $temp->remove($path);
        self::assertFileDoesNotExist($path);
        $temp->remove($path);
    }

    public function testRemoveIgnoresFilesOutsideItsOwnCopies(): void
    {
        $temp = new TempFiles($this->base);
        mkdir($this->base);
        $foreign = $this->base . '/other-file';
        file_put_contents($foreign, 'keep');

        $temp->remove($foreign);
        $temp->remove('/etc/hostname');

        self::assertFileExists($foreign);
    }

    public function testFromStreamFailsAndCleansUpWhenTheStreamCannotBeRead(): void
    {
        $writeOnly = fopen($this->base . '-w', 'w');
        self::assertIsResource($writeOnly);
        $temp = new TempFiles($this->base);

        try {
            $temp->fromStream($writeOnly);
            self::fail('expected failure');
        } catch (RuntimeException $e) {
            self::assertSame('The temporary copy cannot be written.', $e->getMessage());
        } finally {
            fclose($writeOnly);
            unlink($this->base . '-w');
        }
        self::assertSame([], glob($this->base . '/src-*') ?: [], 'the half-written copy is removed');
    }

    public function testFromStreamFailsWhenTheWorkDirectoryIsUnusable(): void
    {
        mkdir($this->base);
        file_put_contents($this->base . '/blocker', 'x');
        $stream = fopen('php://memory', 'r');
        self::assertIsResource($stream);

        $this->expectException(RuntimeException::class);

        (new TempFiles($this->base . '/blocker/sub'))->fromStream($stream);
    }

    public function testFromStreamFailsWhenTheCopyCannotBeCreated(): void
    {
        mkdir($this->base, 0500);
        $stream = fopen('php://memory', 'r');
        self::assertIsResource($stream);

        try {
            if (is_writable($this->base)) {
                self::markTestSkipped('Running with privileges that ignore directory permissions.');
            }
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('The temporary copy cannot be created.');
            (new TempFiles($this->base))->fromStream($stream);
        } finally {
            chmod($this->base, 0700);
        }
    }
}
