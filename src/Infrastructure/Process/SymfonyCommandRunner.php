<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Process;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

/**
 * {@see CommandRunnerInterface} on symfony/process: argument list (no shell), the PHP process environment plus
 * `OMP_THREAD_LIMIT=1` (one OCR thread per call) and `LC_ALL=C.UTF-8`, total and idle timeouts (REQ-RUNTIME-001).
 */
final readonly class SymfonyCommandRunner implements CommandRunnerInterface
{
    /**
     * @param string $workDir working directory of the programs (the bundle's temporary directory)
     */
    public function __construct(private string $workDir)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function run(array $command, float $timeout, float $idleTimeout): CommandResult
    {
        $process = new Process($command, $this->workDir, ['OMP_THREAD_LIMIT' => '1', 'LC_ALL' => 'C.UTF-8'], null, $timeout);
        $process->setIdleTimeout($idleTimeout);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return new CommandResult(null, '', true);
        } catch (RuntimeException) {
            return new CommandResult(null, '');
        }

        return new CommandResult($process->getExitCode(), $process->getOutput());
    }
}
