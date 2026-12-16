<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Port\PdfPageCopierInterface;
use RuntimeException;

use function fclose;
use function file_get_contents;
use function fopen;
use function fwrite;
use function rewind;

/**
 * {@see PdfPageCopierInterface} for tests: writes `first <N> pages of <original bytes>` to a scratch file of the given
 * {@see TempScratchFiles} (so the pipeline's cleanup is visible), or fails on request. Records every call.
 */
final class FakePdfPageCopier implements PdfPageCopierInterface
{
    /** @var list<array{string, int}> path and page count of every call */
    public array $calls = [];

    public function __construct(private readonly TempScratchFiles $scratch, public bool $fails = false)
    {
    }

    public function firstPages(string $path, int $pages): ?string
    {
        $this->calls[] = [$path, $pages];
        if ($this->fails) {
            return null;
        }
        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            return null;
        }
        try {
            fwrite($stream, 'first ' . $pages . ' pages of ' . file_get_contents($path));
            rewind($stream);

            return $this->scratch->fromStream($stream);
        } catch (RuntimeException) {
            return null;
        } finally {
            fclose($stream);
        }
    }
}
