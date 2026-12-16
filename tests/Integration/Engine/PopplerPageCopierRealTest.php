<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Engine;

use Nowo\DocumentExtractKitBundle\Application\MediaTypes;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfFacts;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfCopyFailure;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PdfInfoInspector;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PopplerPageCopier;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\SymfonyCommandRunner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_get_contents;
use function glob;
use function is_executable;
use function max;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;

/**
 * Real poppler (pdfinfo, pdfseparate, pdfunite) on the fixtures of tests/Fixtures/Generators/objstm_pdf.py (ZLA-v2-L-1):
 * a page tree claiming /Count 1 over 50 /Kids is counted as 1 page and cut to exactly that page, so a remote engine
 * never receives the other 49; an honest 50-page file is cut to the requested pages. The fixtures of
 * copy_bound_pdf.py (ZLA-v3) show the size bound and the page-object check. Skipped without poppler.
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
     * ZLA-v3-L-1: 20 honest pages sharing one 75 KiB image become about 1.5 MiB once pdfseparate copies the image
     * into every page; refused while the pages are written (source + slack), with a real `prlimit --fsize` when the
     * host has prlimit, and no file is left behind.
     */
    public function testSharedResourcesCopiedIntoEveryPageAreRefused(): void
    {
        $path   = self::fixture('shared-image-20-pages.pdf');
        $runner = new SymfonyCommandRunner(sys_get_temp_dir(), '/usr/bin/prlimit');
        $work   = sys_get_temp_dir() . '/dx-cut-real-' . bin2hex(random_bytes(6));

        self::assertSame(20, (new PdfInfoInspector($runner))->inspect($path)?->pages);
        self::assertSame(PdfCopyFailure::TooLarge, (new PopplerPageCopier($runner, new TempFiles($work)))->firstPages($path, 20, 20971520));
        self::assertSame([], glob($work . '/*') ?: [], 'nothing left in the work directory');
        @rmdir($work);

        $few = (new PopplerPageCopier($runner, new TempFiles()))->firstPages($path, 3, 20971520);
        self::assertIsString($few, 'three pages fit in source + slack');
        (new TempFiles())->remove($few);
    }

    /**
     * ZLA-v3-I-1: a single counted page whose /PieceInfo or link /Dest references three more pages: pdfinfo and the
     * intake count 1 page, pdfseparate copies the referenced pages along, so the copy is refused.
     */
    #[DataProvider('hiddenPages')]
    public function testPagesHiddenBehindOtherReferencesAreRefused(string $fixture): void
    {
        $path   = self::fixture($fixture);
        $runner = new SymfonyCommandRunner(sys_get_temp_dir());

        self::assertSame(1, (new PdfInfoInspector($runner))->inspect($path)?->pages);
        self::assertSame(1, max(1, MediaTypes::pageObjects((string) file_get_contents($path))), 'the intake counts 1 page as well');
        self::assertSame(PdfCopyFailure::PageCount, (new PopplerPageCopier($runner, new TempFiles()))->firstPages($path, 1, 20971520));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hiddenPages(): iterable
    {
        yield 'PieceInfo' => ['hidden-pages-pieceinfo.pdf'];
        yield 'link Dest' => ['hidden-pages-dest.pdf'];
    }

    private static function fixture(string $name): string
    {
        return dirname(__DIR__, 2) . '/Fixtures/Files/' . $name;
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
        $path    = self::fixture($fixture);
        $facts   = $inspect->inspect($path);
        $pages   = $facts instanceof PdfFacts ? $facts->pages : 0;

        $copy = (new PopplerPageCopier($runner, $temp))->firstPages($path, $keep ?? $pages, 20971520);
        self::assertIsString($copy);
        try {
            $cut = $inspect->inspect($copy);

            return [$pages, $cut instanceof PdfFacts ? $cut->pages : 0, MediaTypes::pageObjects((string) file_get_contents($copy))];
        } finally {
            $temp->remove($copy);
        }
    }
}
