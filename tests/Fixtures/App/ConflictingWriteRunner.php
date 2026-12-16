<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Fixtures\App;

use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\TransactionContract\TransientFailureKind;
use RuntimeException;

/**
 * Wraps the bundle's write runner; with `$conflict` set, every write gives up on a lock conflict (`committed` as set).
 */
final class ConflictingWriteRunner implements WriteRunnerInterface
{
    public ?bool $conflict = null;

    public function __construct(private readonly WriteRunnerInterface $inner)
    {
    }

    public function write(callable $work): mixed
    {
        if ($this->conflict !== null) {
            throw new ConcurrencyConflict(3, TransientFailureKind::Deadlock, null, new RuntimeException('Deadlock.'), $this->conflict);
        }

        return $this->inner->write($work);
    }
}
