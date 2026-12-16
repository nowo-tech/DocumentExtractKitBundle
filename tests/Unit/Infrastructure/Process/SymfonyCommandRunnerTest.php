<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Process;

use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\SymfonyCommandRunner;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Real, harmless programs through the runner, and the result value object.
 */
#[CoversClass(SymfonyCommandRunner::class)]
#[CoversClass(CommandResult::class)]
final class SymfonyCommandRunnerTest extends TestCase
{
    public function testCapturesOutputOfASuccessfulProgram(): void
    {
        $result = (new SymfonyCommandRunner(sys_get_temp_dir()))->run(['/bin/echo', 'hello'], 5.0, 5.0);

        self::assertSame(0, $result->exitCode);
        self::assertSame("hello\n", $result->output);
        self::assertFalse($result->timedOut);
        self::assertTrue($result->succeeded());
    }

    public function testArgumentsAreNotInterpretedByAShell(): void
    {
        $result = (new SymfonyCommandRunner(sys_get_temp_dir()))->run(['/bin/echo', '$HOME; echo injected'], 5.0, 5.0);

        self::assertSame("\$HOME; echo injected\n", $result->output);
    }

    public function testNonZeroExitIsNotSuccess(): void
    {
        $result = (new SymfonyCommandRunner(sys_get_temp_dir()))->run(['/bin/false'], 5.0, 5.0);

        self::assertSame(1, $result->exitCode);
        self::assertFalse($result->succeeded());
        self::assertFalse($result->timedOut);
    }

    public function testRunsInTheWorkDirectoryWithTheOcrEnvironment(): void
    {
        $result = (new SymfonyCommandRunner(sys_get_temp_dir()))->run(['/usr/bin/env'], 5.0, 5.0);

        self::assertStringContainsString("OMP_THREAD_LIMIT=1\n", $result->output);
        self::assertStringContainsString("LC_ALL=C.UTF-8\n", $result->output);

        $pwd = (new SymfonyCommandRunner(sys_get_temp_dir()))->run(['/bin/pwd'], 5.0, 5.0);
        self::assertSame(realpath(sys_get_temp_dir()) . "\n", $pwd->output);
    }

    public function testATimeoutKillsTheProgramAndIsReported(): void
    {
        $result = (new SymfonyCommandRunner(sys_get_temp_dir()))->run(['/bin/sleep', '30'], 0.3, 5.0);

        self::assertTrue($result->timedOut);
        self::assertNull($result->exitCode);
        self::assertSame('', $result->output);
        self::assertFalse($result->succeeded());
    }

    public function testAnIdleProgramIsStoppedByTheIdleTimeout(): void
    {
        $result = (new SymfonyCommandRunner(sys_get_temp_dir()))->run(['/bin/sleep', '30'], 30.0, 0.3);

        self::assertTrue($result->timedOut);
    }

    public function testAProgramThatCannotStartIsAFailureWithoutTimeout(): void
    {
        $result = (new SymfonyCommandRunner('/nonexistent/work/dir'))->run(['/bin/echo', 'x'], 5.0, 5.0);

        self::assertNull($result->exitCode);
        self::assertFalse($result->timedOut);
        self::assertFalse($result->succeeded());
    }

    /**
     * ZLA-v4-I-3: a program killed by a signal it did not get from the runner (a resource limit, a crash) ran and
     * failed: 128 + the signal, not the "could not start" result.
     */
    public function testAProgramKilledByASignalReportsTheSignal(): void
    {
        $result = (new SymfonyCommandRunner(sys_get_temp_dir()))->run(['/bin/sh', '-c', 'kill -9 $$'], 5.0, 5.0);

        self::assertSame([137, false], [$result->exitCode, $result->timedOut]);
        self::assertFalse($result->succeeded());
    }

    public function testSucceededNeedsExitZeroAndNoTimeout(): void
    {
        self::assertTrue((new CommandResult(0, ''))->succeeded());
        self::assertFalse((new CommandResult(0, '', true))->succeeded());
        self::assertFalse((new CommandResult(null, ''))->succeeded());
    }

    public function testWrapsProgramsInPrlimitWithTheMemoryLimit(): void
    {
        $prlimit = sys_get_temp_dir() . '/dx-prlimit-' . bin2hex(random_bytes(6));
        file_put_contents($prlimit, "#!/bin/sh\necho \"$@\"\n");
        chmod($prlimit, 0700);
        try {
            $wrapped = (new SymfonyCommandRunner(sys_get_temp_dir(), $prlimit, 268435456))->run(['/bin/echo', 'a b'], 5.0, 5.0);
            $off     = (new SymfonyCommandRunner(sys_get_temp_dir(), $prlimit, 0))->run(['/bin/echo', 'plain'], 5.0, 5.0);
            $both    = (new SymfonyCommandRunner(sys_get_temp_dir(), $prlimit, 268435456))->run(['/bin/echo', 'x'], 5.0, 5.0, 4096);
            $fsize   = (new SymfonyCommandRunner(sys_get_temp_dir(), $prlimit, 0))->run(['/bin/echo', 'y'], 5.0, 5.0, 4096);
        } finally {
            unlink($prlimit);
        }

        self::assertSame("--as=268435456 -- /bin/echo a b\n", $wrapped->output);
        self::assertSame("plain\n", $off->output);
        self::assertSame("--as=268435456 --fsize=4096 -- /bin/echo x\n", $both->output);
        self::assertSame("--fsize=4096 -- /bin/echo y\n", $fsize->output);
    }

    public function testRunsWithoutTheLimitWhenPrlimitIsMissing(): void
    {
        $logger = new RecordingLogger();
        $result = (new SymfonyCommandRunner(sys_get_temp_dir(), '/nonexistent/prlimit', 268435456, $logger))->run(['/bin/echo', 'free'], 5.0, 5.0);
        (new SymfonyCommandRunner(sys_get_temp_dir(), '/nonexistent/prlimit', 0, $logger))->run(['/bin/echo', 'no limit asked'], 5.0, 5.0);
        $capped = (new SymfonyCommandRunner(sys_get_temp_dir(), '/nonexistent/prlimit', 0, $logger))->run(['/bin/echo', 'size cap asked'], 5.0, 5.0, 4096);

        self::assertSame("free\n", $result->output);
        self::assertSame("size cap asked\n", $capped->output);
        $warning = 'warning: Document extract: prlimit is not installed, an external program runs without engines.memory_limit or its file size cap; see nowo:document-extract:engines.';
        self::assertSame([$warning, $warning], $logger->lines());
    }

    public function testTheRealPrlimitCapsTheAddressSpace(): void
    {
        if (!is_executable('/usr/bin/prlimit')) {
            self::markTestSkipped('prlimit (util-linux) is not installed.');
        }

        $result = (new SymfonyCommandRunner(sys_get_temp_dir(), '/usr/bin/prlimit', 268435456))->run(['/bin/sh', '-c', 'ulimit -v'], 5.0, 5.0);

        self::assertSame("262144\n", $result->output);
    }

    public function testTheRealPrlimitStopsAProgramWritingMoreThanTheFileSizeCap(): void
    {
        if (!is_executable('/usr/bin/prlimit')) {
            self::markTestSkipped('prlimit (util-linux) is not installed.');
        }
        $file = sys_get_temp_dir() . '/dx-fsize-' . bin2hex(random_bytes(6));
        try {
            $result = (new SymfonyCommandRunner(sys_get_temp_dir(), '/usr/bin/prlimit'))->run(['/bin/dd', 'if=/dev/zero', 'of=' . $file, 'bs=1024', 'count=64'], 5.0, 5.0, 8192);
            clearstatcache();

            self::assertFalse($result->succeeded());
            self::assertLessThanOrEqual(8192, (int) @filesize($file));
        } finally {
            @unlink($file);
        }
    }
}
