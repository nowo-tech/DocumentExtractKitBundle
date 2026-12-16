<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

/**
 * Runs a unit of database writes in one transaction, replayed on deadlocks and lock timeouts; a lasting conflict
 * throws the transaction contract's conflict (409 CONFLICT_001 / CONFLICT_002 at the HTTP edge).
 */
interface WriteRunnerInterface
{
    /**
     * Runs `$work` in a transaction and returns its result.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function write(callable $work): mixed;
}
