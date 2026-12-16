<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

/**
 * Verdict of a malware scan. `Error` means no verdict (scanner down, timeout): intake fails closed.
 */
enum ScanVerdict: string
{
    case Clean    = 'clean';
    case Infected = 'infected';
    case Error    = 'error';
}
