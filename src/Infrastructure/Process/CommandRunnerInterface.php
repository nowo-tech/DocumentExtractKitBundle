<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Process;

/**
 * Runs an external program (OCR, PDF text) with a total and an idle timeout; never through a shell.
 */
interface CommandRunnerInterface
{
    /**
     * Runs `$command` (program and arguments) and returns its result.
     *
     * @param list<string> $command
     * @param int $maxFileBytes largest file the program may write, in bytes (0: no cap); a program that writes
     *                          more is stopped by the system (`prlimit --fsize`) and fails
     */
    public function run(array $command, float $timeout, float $idleTimeout, int $maxFileBytes = 0): CommandResult;
}
