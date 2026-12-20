<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfInspectorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfPageRendererInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandRunnerInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use RuntimeException;

use function ceil;
use function file_get_contents;
use function floor;
use function glob;
use function is_executable;
use function max;
use function min;
use function sort;
use function sqrt;

/**
 * PDF pages as PNG images through `pdftoppm`, with the same limits as the OCR engine (`engines.tesseract.pdftoppm`,
 * `dpi`, `max_megapixels`): the page sizes come from {@see PdfInspectorInterface}, the resolution is lowered from
 * `dpi` until the largest page fits in `max_megapixels` (below 72 dpi the document is refused), and `pdftoppm`
 * renders at most that many pixels per page whatever the file claims. The program runs with a total and an idle
 * timeout (and the bundle's memory cap) in a private directory removed before the call returns.
 */
final readonly class PopplerPageRenderer implements PdfPageRendererInterface
{
    /**
     * @param string $pdftoppm path of `pdftoppm` (env-only)
     * @param int $dpi highest render resolution
     * @param int $maxMegapixels largest rendered page, in millions of pixels
     */
    public function __construct(
        private CommandRunnerInterface $runner,
        private TempFiles $temp,
        private PdfInspectorInterface $pdfs,
        private string $pdftoppm = '/usr/bin/pdftoppm',
        private float $timeout = 60.0,
        private float $idleTimeout = 30.0,
        private int $dpi = 300,
        private int $maxMegapixels = 40,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function available(): bool
    {
        return is_executable($this->pdftoppm);
    }

    /**
     * {@inheritDoc}
     */
    public function renderPng(string $pdf, int $maxPages): array
    {
        $bytes = @file_get_contents($pdf);
        if ($bytes === false || $bytes === '') {
            throw new EngineFailedException('unreadable', false, null, false);
        }
        try {
            return $this->temp->with($bytes, 'pdf', fn (string $file, string $dir): array => $this->render($file, $dir, max(1, $maxPages)));
        } catch (EngineFailedException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new EngineFailedException('work_dir', true, $e, false);
        }
    }

    /**
     * Renders the pages (resolution lowered to the pixel limit) into `$dir` and reads them back.
     *
     * @return list<string>
     */
    private function render(string $file, string $dir, int $maxPages): array
    {
        $side = $this->pdfs->inspect($file, $maxPages)?->largestSide() ?? 0.0;
        if ($side <= 0.0) {
            throw new EngineFailedException('unreadable', false, null, false);
        }
        $inches = $side / 72;
        $dpi    = (int) min($this->dpi, floor(sqrt($this->maxMegapixels * 1_000_000) / $inches));
        if ($dpi < TesseractEngine::MIN_DPI) {
            throw new EngineFailedException('too_large', false, null, false);
        }
        $box    = (string) (int) ceil($inches * $dpi);
        $render = $this->runner->run([$this->pdftoppm, '-r', (string) $dpi, '-png', '-f', '1', '-l', (string) $maxPages, '-W', $box, '-H', $box, $file, $dir . '/page'], $this->timeout, $this->idleTimeout);
        if ($render->timedOut) {
            throw new EngineFailedException('timeout', false, null, false);
        }
        if (!$render->succeeded()) {
            throw new EngineFailedException('process', false, null, false);
        }
        $files = glob($dir . '/page*.png') ?: [];
        sort($files);
        $pages = [];
        foreach ($files as $page) {
            $png = @file_get_contents($page);
            if ($png === false || $png === '') {
                throw new EngineFailedException('process', false, null, false);
            }
            $pages[] = $png;
        }

        return $pages === [] ? throw new EngineFailedException('process', false, null, false) : $pages;
    }
}
