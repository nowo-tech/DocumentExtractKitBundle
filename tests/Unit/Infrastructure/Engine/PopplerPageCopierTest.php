<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Closure;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfCopyFailure;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PopplerPageCopier;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\SymfonyCommandRunner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_slice;
use function bin2hex;
use function chmod;
use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function hrtime;
use function implode;
use function is_dir;
use function is_file;
use function is_string;
use function random_bytes;
use function rmdir;
use function str_repeat;
use function sys_get_temp_dir;
use function unlink;

/**
 * pdfseparate page by page + pdfunite through a scripted runner: arguments and file size caps, the running total,
 * the page-object check, which failures are transient; the result is a private scratch copy and the work directory
 * of the call is removed.
 */
#[CoversClass(PopplerPageCopier::class)]
#[CoversClass(PdfCopyFailure::class)]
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

    public function testSeparatesEachCountedPageAndJoinsThemIntoAScratchCopy(): void
    {
        $runner = new FakeCommandRunner([self::page('p1'), self::page('p2'), self::join('/Type /Pages /Type /Page /Type /Page')]);
        $temp   = new TempFiles($this->work);

        $copy = (new PopplerPageCopier($runner, $temp, '/opt/pdfseparate', '/opt/pdfunite', 12.0, 4.0))->firstPages($this->source, 2, 1000000);

        self::assertIsString($copy);
        self::assertSame('/Type /Pages /Type /Page /Type /Page', file_get_contents($copy));
        [$first, $second, $unite] = $runner->calls;
        $dir                      = dirname($first['command'][5]);
        $limit                    = 1000000;
        self::assertSame(['/opt/pdfseparate', '-f', '1', '-l', '1', $dir . '/input.pdf', $dir . '/page-1.pdf'], $first['command']);
        self::assertSame(['/opt/pdfseparate', '-f', '2', '-l', '2', $dir . '/input.pdf', $dir . '/page-2.pdf'], $second['command']);
        self::assertSame(['/opt/pdfunite', $dir . '/page-1.pdf', $dir . '/page-2.pdf', $dir . '/first-pages.pdf'], $unite['command']);
        self::assertSame([$limit + 1, $limit - 1, $limit + 1], array_column($runner->calls, 'fsize'), 'each program capped at what is left, plus the byte that shows an overflow');
        self::assertLessThanOrEqual(12.0, $first['timeout']);
        self::assertLessThanOrEqual(4.0, $first['idle']);
        self::assertSame([12.0, 4.0], [$unite['timeout'], $unite['idle']]);
        self::assertFalse(is_dir($dir), 'the call directory is removed');
        $temp->remove($copy);
        self::assertFalse(is_file($copy));
    }

    public function testAtLeastOnePageWithTheDefaultsAndTheByteCapWins(): void
    {
        $runner = new FakeCommandRunner([new CommandResult(1, '')]);

        self::assertSame(PdfCopyFailure::Broken, (new PopplerPageCopier($runner, new TempFiles($this->work)))->firstPages($this->source, 0, 100));
        self::assertSame(['/usr/bin/pdfseparate', '-f', '1', '-l', '1'], array_slice($runner->calls[0]['command'], 0, 5));
        self::assertSame(101, $runner->calls[0]['fsize']);
        self::assertLessThanOrEqual(30.0, $runner->calls[0]['timeout']);
    }

    /**
     * ZLA-v4-I-1: `engines.pdf_pages.max_bytes` and `intake.max_bytes`, the smaller applies; no bound on the source size.
     */
    public function testTheSmallerOfBothByteCapsApplies(): void
    {
        $own    = new FakeCommandRunner([new CommandResult(1, '')]);
        $intake = new FakeCommandRunner([new CommandResult(1, '')]);

        (new PopplerPageCopier($own, new TempFiles($this->work), maxBytes: 50))->firstPages($this->source, 1, 1000);
        (new PopplerPageCopier($intake, new TempFiles($this->work), maxBytes: 5000))->firstPages($this->source, 1, 1000);

        self::assertSame([51, 1001], [$own->calls[0]['fsize'], $intake->calls[0]['fsize']]);
    }

    /**
     * ZLA-v3-L-1: a shared resource copied into every page makes the pages add up past the allowance: refused as
     * soon as the running total is over it, before the next page or the join runs.
     */
    public function testTheRunningTotalOfThePagesIsBounded(): void
    {
        $runner = new FakeCommandRunner([self::page(str_repeat('x', 60)), self::page(str_repeat('x', 60))]);

        self::assertSame(PdfCopyFailure::TooLarge, (new PopplerPageCopier($runner, new TempFiles($this->work)))->firstPages($this->source, 3, 100));
        self::assertCount(2, $runner->calls);
        self::assertSame([101, 41], array_column($runner->calls, 'fsize'));
    }

    public function testAPageStoppedAtTheFileSizeCapIsTooLarge(): void
    {
        // What the system leaves when prlimit --fsize stops the program: the capped bytes and a failure.
        $runner = new FakeCommandRunner([static function (array $command): CommandResult {
            file_put_contents(self::arg($command, 6), str_repeat('x', 101));

            return new CommandResult(153, '');
        }]);

        self::assertSame(PdfCopyFailure::TooLarge, (new PopplerPageCopier($runner, new TempFiles($this->work)))->firstPages($this->source, 1, 100));
    }

    public function testTheJoinedCopyIsBounded(): void
    {
        $runner = new FakeCommandRunner([self::page('p'), self::join(str_repeat('x', 101))]);

        self::assertSame(PdfCopyFailure::TooLarge, (new PopplerPageCopier($runner, new TempFiles($this->work)))->firstPages($this->source, 1, 100));
    }

    /**
     * ZLA-v3-I-1: pages reachable from another reference are copied along; the copy must hold the counted ones only.
     */
    public function testTheCopyMustHoldExactlyTheCountedPageObjects(): void
    {
        $runner = new FakeCommandRunner([self::page('p'), self::join('/Type /Pages /Type /Page /Type /Page')]);

        self::assertSame(PdfCopyFailure::PageCount, (new PopplerPageCopier($runner, new TempFiles($this->work)))->firstPages($this->source, 1, 1000));
    }

    /**
     * ZLA-v4-I-4: a second page tree (reachable from another reference) refuses the copy, and so does none.
     */
    public function testTheCopyMustHoldExactlyOnePageTree(): void
    {
        foreach (['/Type /Pages /Type /Page /Type /Pages', '/Type /Page'] as $joined) {
            $runner = new FakeCommandRunner([self::page('p'), self::join($joined)]);

            self::assertSame(PdfCopyFailure::PageCount, (new PopplerPageCopier($runner, new TempFiles($this->work)))->firstPages($this->source, 1, 1000), $joined);
        }
    }

    public function testBrokenFilesAndMissingPagesAreRefused(): void
    {
        $missing = new FakeCommandRunner([new CommandResult(0, '')]);
        self::assertSame(PdfCopyFailure::Broken, (new PopplerPageCopier($missing, new TempFiles($this->work)))->firstPages($this->source, 1, 1000));
        self::assertCount(1, $missing->calls, 'nothing to join');

        $join = new FakeCommandRunner([self::page('p'), new CommandResult(1, '')]);
        self::assertSame(PdfCopyFailure::Broken, (new PopplerPageCopier($join, new TempFiles($this->work)))->firstPages($this->source, 1, 1000));

        $noFile = new FakeCommandRunner([self::page('p'), new CommandResult(0, '')]);
        self::assertSame(PdfCopyFailure::Broken, (new PopplerPageCopier($noFile, new TempFiles($this->work)))->firstPages($this->source, 1, 1000), 'exit 0 without the file');

        // ZLA-v4-I-3: killed by a signal (the runner reports 128 + signal): it ran and failed, final.
        $killed = new FakeCommandRunner([new CommandResult(137, '')]);
        self::assertSame(PdfCopyFailure::Broken, (new PopplerPageCopier($killed, new TempFiles($this->work)))->firstPages($this->source, 1, 1000));
    }

    /**
     * ZLA-v3-I-2: what a later attempt may fix is transient.
     */
    public function testTimeoutsToolsThatDoNotStartAndTheWorkDirectoryAreTransient(): void
    {
        $timeout = new FakeCommandRunner([new CommandResult(null, '', true)]);
        self::assertSame(PdfCopyFailure::Unavailable, (new PopplerPageCopier($timeout, new TempFiles($this->work)))->firstPages($this->source, 1, 1000));

        $start = new FakeCommandRunner([self::page('p'), new CommandResult(null, '')]);
        self::assertSame(PdfCopyFailure::Unavailable, (new PopplerPageCopier($start, new TempFiles($this->work)))->firstPages($this->source, 1, 1000));

        self::assertTrue(PdfCopyFailure::Unavailable->isTransient());
        self::assertFalse(PdfCopyFailure::TooLarge->isTransient());

        $runner = new FakeCommandRunner();
        self::assertSame(PdfCopyFailure::Unavailable, (new PopplerPageCopier($runner, new TempFiles($this->work)))->firstPages($this->source . '.missing', 1, 1000));
        $blocker = sys_get_temp_dir() . '/dx-cutfile-' . bin2hex(random_bytes(6));
        file_put_contents($blocker, 'x');
        try {
            self::assertSame(PdfCopyFailure::Unavailable, (new PopplerPageCopier($runner, new TempFiles($blocker . '/sub')))->firstPages($this->source, 1, 1000));
        } finally {
            unlink($blocker);
        }
        self::assertSame([], $runner->calls);
    }

    public function testThePagesShareOneDeadline(): void
    {
        $slow = static function (array $command): CommandResult {
            $until = hrtime(true) + 20000000;
            while (hrtime(true) < $until) {
                // Busy wait: the first page uses up the shared deadline.
            }
            file_put_contents(self::arg($command, 6), 'p');

            return new CommandResult(0, '');
        };
        $runner = new FakeCommandRunner([$slow, $slow]);

        self::assertSame(PdfCopyFailure::Unavailable, (new PopplerPageCopier($runner, new TempFiles($this->work), timeout: 0.01))->firstPages($this->source, 2, 1000));
        self::assertCount(1, $runner->calls, 'no time left for the second page');
    }

    /**
     * ZLA-v4-I-2: without prlimit the file size cap cannot be applied; every run of the copier logs it.
     */
    public function testAMissingPrlimitIsLoggedOnEveryRun(): void
    {
        $tool = sys_get_temp_dir() . '/dx-cut-tool-' . bin2hex(random_bytes(6));
        file_put_contents($tool, implode("\n", ['#!/bin/sh', 'eval last=\\${$#}', 'printf \'%s\' \'/Type /Pages /Type /Page\' > "$last"', '']));
        chmod($tool, 0700);
        $logger = new RecordingLogger();
        try {
            $copy = (new PopplerPageCopier(new SymfonyCommandRunner(sys_get_temp_dir(), '/nonexistent/prlimit', 0, $logger), new TempFiles($this->work), $tool, $tool))->firstPages($this->source, 1, 1000);
        } finally {
            unlink($tool);
        }

        self::assertIsString($copy);
        (new TempFiles($this->work))->remove($copy);
        self::assertCount(2, $logger->lines(), 'pdfseparate and pdfunite');
        self::assertStringContainsString('prlimit is not installed', $logger->lines()[0]);
    }

    /**
     * A runner step that writes `$bytes` as the page file named by the pdfseparate command.
     */
    private static function page(string $bytes): Closure
    {
        return static function (array $command) use ($bytes): CommandResult {
            file_put_contents(self::arg($command, 6), $bytes);

            return new CommandResult(0, '');
        };
    }

    /**
     * A runner step that writes `$bytes` as the joined file (the last pdfunite argument).
     */
    private static function join(string $bytes): Closure
    {
        return static function (array $command) use ($bytes): CommandResult {
            file_put_contents(self::arg($command, count($command) - 1), $bytes);

            return new CommandResult(0, '');
        };
    }

    /**
     * @param array<mixed> $command
     */
    private static function arg(array $command, int $index): string
    {
        $value = $command[$index] ?? null;

        return is_string($value) ? $value : '';
    }
}
