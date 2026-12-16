<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use RuntimeException;

/**
 * The run no longer holds its claim (erased, decided, or re-queued after the lease and claimed by another worker):
 * it stops before any further paid call.
 *
 * @internal
 */
final class ClaimLostException extends RuntimeException
{
}
