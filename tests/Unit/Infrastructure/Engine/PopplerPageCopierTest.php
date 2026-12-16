<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PopplerPageCopier;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_slice;
use function bin2hex;
use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_string;
use function is_file;
use function mkdir;
use function random_bytes;
use function rmdir;
use function str_replace;
use function sys_get_temp_dir;
use function unlink;

/**
 * pdfseparate + pdfunite through a scripted runner: arguments, every failure answers null, the result is a private
 * scratch copy; the work directory of the call is removed.
 */
#[CoversClass(PopplerPageCopier::class)]
final class PopplerPageCopierTest extends TestCase
{
    private string $work;

    private string $source;

    protected function setUp(): void
    {
        $this->work   = sys_get_temp_dir() . '/dx-cut-' . bin2hex(random_bytes(6));
        $this->source = sys_get_temp_dir() . '/dx-cut-src-' . bin2hex(random_bytes(6)) . '.pdf';
        file_put_contents($this->source, '%PDF original');
    }

    protected function tearDown(): void
    {
        @unlink($this->source);
        @rmdir($this->work);
    }

    public function testSeparatesTheCountedPagesAndJoinsThemIntoAScratchCopy(): void
    {
        $runner = new FakeCommandRunner([
            static function (array $command): CommandResult {
                $pattern = $command[6];
                for ($page = 1; $page <= 2; ++$page) {
                    file_put_contents(str_replace('%d', (string) $page, $pattern), 'page ' . $page);
                }

                return new CommandResult(0, '');
            },
            static function (array $command): CommandResult {
                file_put_contents($command[count($command) - 1], 'joined');

                return new CommandResult(0, '');
            },
        ]);
        $temp = new TempFiles($this->work);

        $copy = (new PopplerPageCopier($runner, $temp, '/opt/pdfseparate', '/opt/pdfunite', 12.0, 4.0))->firstPages($this->source, 2);

        self::assertNotNull($copy);
        self::assertSame('joined', file_get_contents($copy));
        [$separate, $unite] = $runner->calls;
        $dir                = dirname($separate['command'][5]);
        self::assertSame(['/opt/pdfseparate', '-f', '1', '-l', '2', $dir . '/input.pdf', $dir . '/page-%d.pdf'], $separate['command']);
        self::assertSame(['/opt/pdfunite', $dir . '/page-1.pdf', $dir . '/page-2.pdf', $dir . '/first-pages.pdf'], $unite['command']);
        self::assertSame([12.0, 4.0], [$separate['timeout'], $separate['idle']]);
        self::assertFalse(is_dir($dir), 'the call directory is removed');
        $temp->remove($copy);
        self::assertFalse(is_file($copy));
    }

    public function testAtLeastOnePageWithTheDefaults(): void
    {
        $runner = new FakeCommandRunner([new CommandResult(1, '')]);

        self::assertNull((new PopplerPageCopier($runner, new TempFiles($this->work)))->firstPages($this->source, 0));
        self::assertSame(['/usr/bin/pdfseparate', '-f', '1', '-l', '1'], array_slice($runner->calls[0]['command'], 0, 5));
        self::assertSame(30.0, $runner->calls[0]['timeout']);
    }

    public function testAMissingPageIsNull(): void
    {
        $runner = new FakeCommandRunner([new CommandResult(0, '')]);

        self::assertNull((new PopplerPageCopier($runner, new TempFiles($this->work)))->firstPages($this->source, 1));
        self::assertCount(1, $runner->calls, 'nothing to join');
    }

    public function testAFailedJoinIsNull(): void
    {
        $split = static function (array $command): CommandResult {
            file_put_contents(str_replace('%d', '1', is_string($command[6]) ? $command[6] : ''), 'page');

            return new CommandResult(0, '');
        };

        self::assertNull((new PopplerPageCopier(new FakeCommandRunner([$split, new CommandResult(1, '')]), new TempFiles($this->work)))->firstPages($this->source, 1));
        self::assertNull((new PopplerPageCopier(new FakeCommandRunner([$split, new CommandResult(0, '')]), new TempFiles($this->work)))->firstPages($this->source, 1), 'exit 0 without the file');
    }

    public function testTheJoinedFileMustBeReadable(): void
    {
        $runner = new FakeCommandRunner([
            static function (array $command): CommandResult {
                file_put_contents(str_replace('%d', '1', $command[6]), 'page');

                return new CommandResult(0, '');
            },
            static function (array $command): CommandResult {
                // A directory where the joined file should be: is_file() is false.
                mkdir($command[count($command) - 1]);

                return new CommandResult(0, '');
            },
        ]);

        self::assertNull((new PopplerPageCopier($runner, new TempFiles($this->work)))->firstPages($this->source, 1));
        $out = $runner->calls[1]['command'][2];
        @rmdir($out);
        @rmdir(dirname($out));
    }

    public function testAnUnreadableSourceOrWorkDirectoryIsNull(): void
    {
        $runner = new FakeCommandRunner();
        self::assertNull((new PopplerPageCopier($runner, new TempFiles($this->work)))->firstPages($this->source . '.missing', 1));

        $blocker = sys_get_temp_dir() . '/dx-cutfile-' . bin2hex(random_bytes(6));
        file_put_contents($blocker, 'x');
        try {
            self::assertNull((new PopplerPageCopier($runner, new TempFiles($blocker . '/sub')))->firstPages($this->source, 1));
        } finally {
            unlink($blocker);
        }
        self::assertSame([], $runner->calls);
    }
}
