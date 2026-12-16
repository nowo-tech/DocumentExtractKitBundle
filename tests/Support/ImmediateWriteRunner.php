<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;

/**
 * {@see WriteRunnerInterface} that just runs the closure (no transaction); counts the calls.
 */
final class ImmediateWriteRunner implements WriteRunnerInterface
{
    public int $calls = 0;

    public function write(callable $work): mixed
    {
        ++$this->calls;

        return $work();
    }
}
