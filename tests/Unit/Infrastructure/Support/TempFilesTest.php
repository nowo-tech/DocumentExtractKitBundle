<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Support;

use LogicException;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\ScratchJanitor;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

use function basename;
use function chmod;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function fopen;
use function fwrite;
use function glob;
use function is_dir;
use function is_writable;
use function mkdir;
use function preg_quote;
use function rewind;
use function rmdir;
use function rtrim;
use function symlink;
use function sys_get_temp_dir;
use function time;
use function touch;
use function unlink;

/**
 * Private scratch files: a fresh 0700 directory per call and per copy, files created 0600 before writing, private
 * work directory checks, safe removal.
 */
#[CoversClass(TempFiles::class)]
#[CoversClass(ScratchJanitor::class)]
final class TempFilesTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/dx-temp-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->base)) {
            chmod($this->base, 0700);
        }
        foreach (glob($this->base . '/*/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($this->base . '/*') ?: [] as $file) {
            is_dir($file) ? @rmdir($file) : @unlink($file);
        }
        @rmdir($this->base);
    }

    public function testWithGivesAPrivateFileAndRemovesItAfterwards(): void
    {
        $temp     = new TempFiles($this->base);
        $file     = '';
        $dir      = '';
        $mode     = 0;
        $fileMode = 0;
        $body     = '';

        $result = $temp->with('BYTES', 'pdf', static function (string $f, string $d) use (&$file, &$dir, &$mode, &$fileMode, &$body): string {
            $file     = $f;
            $dir      = $d;
            $mode     = (int) fileperms($d) & 0777;
            $fileMode = (int) fileperms($f) & 0777;
            $body     = (string) file_get_contents($f);
            file_put_contents($d . '/page-1.png', 'x');

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame('BYTES', $body);
        self::assertSame($this->base . '/input.pdf', dirname($dir) . '/' . basename($file));
        self::assertMatchesRegularExpression('#/nowo-dx-[0-9a-f]{16}\z#', $dir);
        self::assertSame(0700, $mode);
        self::assertSame(0600, $fileMode);
        self::assertSame(0700, (int) fileperms($this->base) & 0777, 'a missing work directory is created private');
        self::assertDirectoryDoesNotExist($dir, 'leftovers are removed with the directory');
    }

    public function testWithoutAWorkDirectoryEachCallGetsAPrivateDirectoryInTheSystemTemp(): void
    {
        $dir = (new TempFiles())->with('x', 'png', static fn (string $file, string $d): string => $d);

        self::assertMatchesRegularExpression('#\A' . preg_quote(rtrim(sys_get_temp_dir(), '/'), '#') . '/nowo-dx-[0-9a-f]{16}\z#', $dir);
        self::assertDirectoryDoesNotExist($dir);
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

        if (is_writable($this->base)) {
            self::markTestSkipped('Running with privileges that ignore directory permissions.');
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The temporary directory cannot be created.');
        (new TempFiles($this->base))->with('x', 'pdf', static fn (): int => 1);
    }

    public function testRefusesAWorkDirectoryOpenToGroupOrOthers(): void
    {
        mkdir($this->base);
        chmod($this->base, 0750);

        try {
            (new TempFiles($this->base . '/'))->with('x', 'pdf', static fn (): int => 1);
            self::fail('expected failure');
        } catch (RuntimeException $e) {
            self::assertSame('The work directory is not private.', $e->getMessage());
        }
        self::assertSame([], glob($this->base . '/*') ?: [], 'the probe directory is removed');
    }

    public function testRefusesTheSharedSystemTempDirectoryAsAWorkDirectory(): void
    {
        // Configured explicitly, the system temporary directory (another owner, open to everyone) is refused.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The work directory is not private.');

        (new TempFiles(sys_get_temp_dir()))->with('x', 'pdf', static fn (): int => 1);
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

        self::assertMatchesRegularExpression('#\A' . preg_quote($this->base, '#') . '/nowo-dxs-[0-9a-f]{16}/source\z#', $path);
        self::assertSame('source bytes', file_get_contents($path));
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame(0700, fileperms(dirname($path)) & 0777);
        self::assertIsResource($stream, 'the stream is not closed');
        fclose($stream);

        $temp->remove($path);
        self::assertFileDoesNotExist($path);
        self::assertDirectoryDoesNotExist(dirname($path));
        $temp->remove($path);
    }

    public function testFromStreamWithoutAWorkDirectory(): void
    {
        $temp   = new TempFiles();
        $stream = fopen('php://memory', 'r');
        self::assertIsResource($stream);

        $path = $temp->fromStream($stream);
        fclose($stream);

        self::assertStringStartsWith(rtrim(sys_get_temp_dir(), '/') . '/nowo-dxs-', $path);
        $temp->remove($path);
        self::assertDirectoryDoesNotExist(dirname($path));
    }

    /**
     * ZLA-v3-L-1: a run that died (fatal error) before its cleanup leaves its directories; the next run sweeps the
     * stale ones, and only those that are ours.
     */
    public function testSweepRemovesStaleDirectoriesOnly(): void
    {
        $temp = new TempFiles($this->base, 600);
        mkdir($this->base, 0700);
        $stale = [$this->base . '/nowo-dx-0123456789abcdef', $this->base . '/nowo-dxs-fedcba9876543210'];
        $fresh = $this->base . '/nowo-dxs-00000000000000ff';
        $other = $this->base . '/nowo-dx-not-ours';
        $open  = $this->base . '/nowo-dx-00000000000000aa';
        foreach ([...$stale, $fresh, $other, $open] as $dir) {
            mkdir($dir, 0700);
            file_put_contents($dir . '/source', 'secret');
        }
        chmod($open, 0755);
        symlink($this->base . '/nowo-dx-0123456789abcdef/source', $this->base . '/nowo-dx-0123456789abcdef/link');
        foreach ([...$stale, $other, $open] as $dir) {
            touch($dir, time() - 601);
        }

        $temp->sweep();

        foreach ($stale as $dir) {
            self::assertDirectoryDoesNotExist($dir);
        }
        self::assertFileExists($fresh . '/source', 'younger than the stale age');
        self::assertFileExists($other . '/source', 'not a name of ours');
        self::assertFileExists($open . '/source', 'not 0700: not one of our private directories');
        (new TempFiles($this->base . '-missing'))->sweep();
    }

    public function testTheJanitorTracksLiveDirectoriesUntilTheyAreRemoved(): void
    {
        // Registered once per process: start as a fresh process would (a second registration is harmless).
        (new ReflectionProperty(ScratchJanitor::class, 'registered'))->setValue(null, false);
        $temp   = new TempFiles($this->base);
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, 'x');
        rewind($stream);
        $path = $temp->fromStream($stream);
        fclose($stream);
        $dir = dirname($path);

        self::assertTrue(ScratchJanitor::tracks($dir));
        $temp->remove($path);
        self::assertFalse(ScratchJanitor::tracks($dir));

        $inside = null;
        $temp->with('x', 'pdf', static function (string $file, string $d) use (&$inside): void {
            $inside = ScratchJanitor::tracks($d);
        });
        self::assertTrue($inside);
    }

    public function testTheShutdownCleanupRemovesWhatAFatalErrorLeft(): void
    {
        $temp   = new TempFiles($this->base);
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        $path = $temp->fromStream($stream);
        fclose($stream);

        ScratchJanitor::cleanup();

        self::assertDirectoryDoesNotExist(dirname($path));
        self::assertFalse(ScratchJanitor::tracks(dirname($path)));
        ScratchJanitor::purge($this->base . '/missing');
    }

    public function testRemoveIgnoresFilesOutsideItsOwnCopies(): void
    {
        $temp = new TempFiles($this->base);
        mkdir($this->base);
        mkdir($this->base . '/nowo-dxs-zz');
        $foreign   = $this->base . '/other-file';
        $lookAlike = $this->base . '/nowo-dxs-zz/source';
        file_put_contents($foreign, 'keep');
        file_put_contents($lookAlike, 'keep');

        $temp->remove($foreign);
        $temp->remove($lookAlike);
        $temp->remove('/etc/hostname');

        self::assertFileExists($foreign);
        self::assertFileExists($lookAlike);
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
        self::assertSame([], glob($this->base . '/*') ?: [], 'the half-written copy and its directory are removed');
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
}
