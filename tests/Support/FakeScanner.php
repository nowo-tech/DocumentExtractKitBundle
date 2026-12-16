<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Port\MalwareScannerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScanVerdict;

/**
 * {@see MalwareScannerInterface} answering a fixed verdict; records the scanned paths.
 */
final class FakeScanner implements MalwareScannerInterface
{
    /** @var list<string> */
    public array $scanned = [];

    public function __construct(public ScanVerdict $verdict = ScanVerdict::Clean)
    {
    }

    public function scan(string $path): ScanVerdict
    {
        $this->scanned[] = $path;

        return $this->verdict;
    }
}
