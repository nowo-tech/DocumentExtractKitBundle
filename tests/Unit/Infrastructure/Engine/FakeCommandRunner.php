<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Closure;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandRunnerInterface;

use function array_shift;

/**
 * A scripted command runner: returns queued results (or runs a callback that may create files) and records calls.
 */
final class FakeCommandRunner implements CommandRunnerInterface
{
    /** @var list<array{command: list<string>, timeout: float, idle: float, fsize: int}> */
    public array $calls = [];

    /**
     * @param list<Closure(list<string>): CommandResult|CommandResult> $queue
     */
    public function __construct(private array $queue = [])
    {
    }

    /**
     * {@inheritDoc}
     */
    public function run(array $command, float $timeout, float $idleTimeout, int $maxFileBytes = 0): CommandResult
    {
        $this->calls[] = ['command' => $command, 'timeout' => $timeout, 'idle' => $idleTimeout, 'fsize' => $maxFileBytes];
        $next          = array_shift($this->queue) ?? new CommandResult(0, '');

        return $next instanceof Closure ? $next($command) : $next;
    }
}
