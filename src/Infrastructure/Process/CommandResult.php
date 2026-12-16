<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Process;

/**
 * Outcome of an external program: exit code (null when it did not start), standard output and whether a timeout
 * stopped it. The error output is not kept (it may quote document text).
 */
final readonly class CommandResult
{
    /**
     * Result data.
     */
    public function __construct(public ?int $exitCode, public string $output, public bool $timedOut = false)
    {
    }

    /**
     * Whether it exited with 0.
     */
    public function succeeded(): bool
    {
        return $this->exitCode === 0 && !$this->timedOut;
    }
}
