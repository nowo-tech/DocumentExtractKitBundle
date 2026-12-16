<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Fixtures\App;

use Nowo\DocumentExtractKitBundle\Domain\Port\MalwareScannerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScanVerdict;

/**
 * Test malware scanner: answers the configured verdict (clean by default) and counts the scans.
 */
final class CleanScanner implements MalwareScannerInterface
{
    public ScanVerdict $verdict = ScanVerdict::Clean;

    public int $scans = 0;

    public function scan(string $path): ScanVerdict
    {
        ++$this->scans;

        return $this->verdict;
    }
}
