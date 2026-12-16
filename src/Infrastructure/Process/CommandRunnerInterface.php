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
     */
    public function run(array $command, float $timeout, float $idleTimeout): CommandResult;
}
