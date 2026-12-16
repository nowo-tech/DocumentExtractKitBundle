<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Process;

use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\SymfonyCommandRunner;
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

    public function testSucceededNeedsExitZeroAndNoTimeout(): void
    {
        self::assertTrue((new CommandResult(0, ''))->succeeded());
        self::assertFalse((new CommandResult(0, '', true))->succeeded());
        self::assertFalse((new CommandResult(null, ''))->succeeded());
    }
}
