<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Process;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

use function is_executable;

/**
 * {@see CommandRunnerInterface} on symfony/process: argument list (no shell), the PHP process environment plus
 * `OMP_THREAD_LIMIT=1` (one OCR thread per call) and `LC_ALL=C.UTF-8`, total and idle timeouts (REQ-RUNTIME-001).
 * With a memory limit and an executable `prlimit` (util-linux), every program runs under `prlimit --as=<bytes>`: an
 * address-space cap, so a decompression bomb ends the program instead of the host's memory; a run with a file size
 * cap adds `--fsize=<bytes>`. Without `prlimit` the program still runs (uncapped) and every capped run logs a warning.
 */
final readonly class SymfonyCommandRunner implements CommandRunnerInterface
{
    /**
     * @param string $workDir working directory of the programs (the bundle's temporary directory)
     * @param string $prlimit path of `prlimit` (env-only); the limit is skipped when it is not executable
     * @param int $memoryLimit address-space limit of each program in bytes (0: none)
     * @param LoggerInterface $logger warns on every run whose memory limit cannot be applied (prlimit missing)
     */
    public function __construct(private string $workDir, private string $prlimit = '/usr/bin/prlimit', private int $memoryLimit = 0, private LoggerInterface $logger = new NullLogger())
    {
    }

    /**
     * {@inheritDoc}
     */
    public function run(array $command, float $timeout, float $idleTimeout, int $maxFileBytes = 0): CommandResult
    {
        $limits = [];
        if ($this->memoryLimit > 0) {
            $limits[] = '--as=' . $this->memoryLimit;
        }
        if ($maxFileBytes > 0) {
            $limits[] = '--fsize=' . $maxFileBytes;
        }
        if ($limits !== []) {
            if (is_executable($this->prlimit)) {
                $command = [$this->prlimit, ...$limits, '--', ...$command];
            } else {
                $this->logger->warning('Document extract: prlimit is not installed, an external program runs without engines.memory_limit or its file size cap; see nowo:document-extract:engines.');
            }
        }
        $process = new Process($command, $this->workDir, ['OMP_THREAD_LIMIT' => '1', 'LC_ALL' => 'C.UTF-8'], null, $timeout);
        $process->setIdleTimeout($idleTimeout);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return new CommandResult(null, '', true);
        } catch (ProcessSignaledException $e) {
            // Killed by a signal it did not get from us (a resource limit such as --fsize, a crash): it ran and failed.
            return new CommandResult(128 + $e->getSignal(), '');
        } catch (RuntimeException) {
            return new CommandResult(null, '');
        }

        return new CommandResult($process->getExitCode(), $process->getOutput());
    }
}
