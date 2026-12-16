<?php

declare(strict_types=1);

namespace App\Scanner;

use Nowo\DocumentExtractKitBundle\Domain\Port\MalwareScannerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScanVerdict;

use function file_get_contents;
use function is_string;
use function str_contains;

/**
 * Demo malware scanner (`scanner.service`): a file holding the EICAR anti-virus test signature is infected, every other
 * readable file is clean, an unreadable one has no verdict (the bundle then refuses it, fail closed). A real host runs
 * clamd (the bundle default) or its own scanner; this one keeps the demo free of a ClamAV container.
 */
final class EicarScanner implements MalwareScannerInterface
{
    /** The marker inside the EICAR test string (the full string is not written here, so no scanner flags this file). */
    private const MARKER = 'EICAR-STANDARD-' . 'ANTIVIRUS-TEST-FILE';

    public function scan(string $path): ScanVerdict
    {
        $content = @file_get_contents($path);
        if (!is_string($content)) {
            return ScanVerdict::Error;
        }

        return str_contains($content, self::MARKER) ? ScanVerdict::Infected : ScanVerdict::Clean;
    }
}
