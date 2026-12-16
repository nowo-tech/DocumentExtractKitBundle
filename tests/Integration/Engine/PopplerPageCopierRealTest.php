<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Engine;

use Nowo\DocumentExtractKitBundle\Application\MediaTypes;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfFacts;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PdfInfoInspector;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PopplerPageCopier;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\SymfonyCommandRunner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function dirname;
use function file_get_contents;
use function is_executable;
use function sys_get_temp_dir;

/**
 * Real poppler (pdfinfo, pdfseparate, pdfunite) on the fixtures of tests/Fixtures/Generators/objstm_pdf.py (ZLA-v2-L-1):
 * a page tree claiming /Count 1 over 50 /Kids is counted as 1 page and cut to exactly that page, so a remote engine
 * never receives the other 49; an honest 50-page file is cut to the requested pages. Skipped without poppler.
 */
#[CoversClass(PopplerPageCopier::class)]
final class PopplerPageCopierRealTest extends TestCase
{
    protected function setUp(): void
    {
        foreach (['pdfinfo', 'pdfseparate', 'pdfunite'] as $tool) {
            if (!is_executable('/usr/bin/' . $tool)) {
                self::markTestSkipped($tool . ' (poppler-utils) is not installed.');
            }
        }
    }

    public function testALyingPageTreeIsCutToTheCountedPage(): void
    {
        [$pages, $cutPages, $cutObjects] = $this->cut('objstm-50-pages-count-1.pdf', null);

        self::assertSame(1, $pages, 'pdfinfo believes /Count');
        self::assertSame(1, $cutPages);
        self::assertSame(1, $cutObjects, 'the copy holds one page object, not 50');
    }

    public function testAnHonestFileIsCutToTheRequestedPages(): void
    {
        [$pages, $cutPages, $cutObjects] = $this->cut('objstm-50-pages.pdf', 3);

        self::assertSame(50, $pages);
        self::assertSame(3, $cutPages);
        self::assertSame(3, $cutObjects);
    }

    /**
     * Counts the fixture, cuts it to `$keep` pages (default: the count) and counts the copy.
     *
     * @return array{int, int, int} pages of the fixture, pages and visible page objects of the copy
     */
    private function cut(string $fixture, ?int $keep): array
    {
        $runner  = new SymfonyCommandRunner(sys_get_temp_dir());
        $inspect = new PdfInfoInspector($runner);
        $temp    = new TempFiles();
        $path    = dirname(__DIR__, 2) . '/Fixtures/Files/' . $fixture;
        $facts   = $inspect->inspect($path);
        $pages   = $facts instanceof PdfFacts ? $facts->pages : 0;

        $copy = (new PopplerPageCopier($runner, $temp))->firstPages($path, $keep ?? $pages);
        self::assertNotNull($copy);
        try {
            $cut = $inspect->inspect($copy);

            return [$pages, $cut instanceof PdfFacts ? $cut->pages : 0, MediaTypes::pageObjects((string) file_get_contents($copy))];
        } finally {
            $temp->remove($copy);
        }
    }
}
