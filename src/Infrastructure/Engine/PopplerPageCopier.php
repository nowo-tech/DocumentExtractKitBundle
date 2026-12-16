<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Application\MediaTypes;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfCopyFailure;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfPageCopierInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandRunnerInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use RuntimeException;

use function clearstatcache;
use function fclose;
use function file_get_contents;
use function filesize;
use function fopen;
use function hrtime;
use function is_file;
use function max;
use function min;

/**
 * {@see PdfPageCopierInterface} on poppler-utils, in a fresh private (0700) directory with an argument list and the
 * memory cap of {@see CommandRunnerInterface}: `pdfseparate -f i -l i` writes page i as its own file, one page at a
 * time, and `pdfunite` joins them. Every program runs under a file size cap (`prlimit --fsize`) of what is left of the
 * allowance (the smaller of `engines.pdf_pages.max_bytes` and `intake.max_bytes`) and the running total is checked
 * after each page, so shared resources copied into every page cannot fill the disk or the memory of the remote call.
 * The joined copy must hold exactly the counted page objects under one page tree: pages or page trees reachable from
 * another reference (`/PieceInfo`, a link `/Dest`) are copied along by pdfseparate and refuse the file. The pages
 * share one deadline (`timeout`); pdfunite has its own. A program killed by a signal (the file size cap) refuses the
 * file; only timeouts and programs that do not start are transient. Without `prlimit` the runner logs a warning on
 * every run and the running total still bounds the copy.
 */
final readonly class PopplerPageCopier implements PdfPageCopierInterface
{
    /**
     * @param string $pdfseparate path of `pdfseparate` (env-only)
     * @param string $pdfunite path of `pdfunite` (env-only)
     * @param float $timeout seconds for all the pages together, and again for the join
     * @param int|null $maxBytes largest copy in bytes (`engines.pdf_pages.max_bytes`; null: `intake.max_bytes` only)
     */
    public function __construct(
        private CommandRunnerInterface $runner,
        private TempFiles $temp,
        private string $pdfseparate = '/usr/bin/pdfseparate',
        private string $pdfunite = '/usr/bin/pdfunite',
        private float $timeout = 30.0,
        private float $idleTimeout = 30.0,
        private ?int $maxBytes = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function firstPages(string $path, int $pages, int $maxBytes): string|PdfCopyFailure
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            return PdfCopyFailure::Unavailable;
        }
        $pages = max(1, $pages);
        $limit = $this->maxBytes === null ? $maxBytes : min($maxBytes, $this->maxBytes);
        try {
            return $this->temp->with($bytes, 'pdf', fn (string $file, string $dir): string|PdfCopyFailure => $this->cut($file, $dir, $pages, $limit));
        } catch (RuntimeException) {
            return PdfCopyFailure::Unavailable;
        }
    }

    /**
     * Splits page by page and joins inside the private directory, then copies the checked result to a scratch file.
     *
     * @throws RuntimeException when the scratch copy cannot be written
     */
    private function cut(string $file, string $dir, int $pages, int $limit): string|PdfCopyFailure
    {
        $deadline = hrtime(true) / 1e9 + $this->timeout;
        $parts    = [];
        $used     = 0;
        for ($page = 1; $page <= $pages; ++$page) {
            $left = $deadline - hrtime(true) / 1e9;
            if ($left <= 0.0) {
                return PdfCopyFailure::Unavailable;
            }
            $part = $dir . '/page-' . $page . '.pdf';
            // One byte over what is left: a page that does not fit is cut there by the system and seen as too large.
            $result = $this->runner->run([$this->pdfseparate, '-f', (string) $page, '-l', (string) $page, $file, $part], $left, min($this->idleTimeout, $left), $limit - $used + 1);
            $used += self::size($part);
            if ($used > $limit) {
                return PdfCopyFailure::TooLarge;
            }
            $failure = self::failure($result, $part);
            if ($failure instanceof PdfCopyFailure) {
                return $failure;
            }
            $parts[] = $part;
        }
        $out    = $dir . '/first-pages.pdf';
        $result = $this->runner->run([$this->pdfunite, ...$parts, $out], $this->timeout, $this->idleTimeout, $limit + 1);
        if (self::size($out) > $limit) {
            return PdfCopyFailure::TooLarge;
        }
        $failure = self::failure($result, $out);
        if ($failure instanceof PdfCopyFailure) {
            return $failure;
        }
        $copy = (string) @file_get_contents($out);
        if (MediaTypes::pageObjects($copy) !== $pages || MediaTypes::pageTrees($copy) !== 1) {
            return PdfCopyFailure::PageCount;
        }
        $stream = @fopen($out, 'r') ?: throw new RuntimeException('The cut PDF cannot be read.');
        try {
            return $this->temp->fromStream($stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Why a run made no usable file, or null when it did.
     */
    private static function failure(CommandResult $result, string $file): ?PdfCopyFailure
    {
        if ($result->timedOut || $result->exitCode === null) {
            return PdfCopyFailure::Unavailable;
        }

        return $result->succeeded() && is_file($file) ? null : PdfCopyFailure::Broken;
    }

    /**
     * Size of a file the tools may have written (0 when there is none).
     */
    private static function size(string $file): int
    {
        clearstatcache(true, $file);

        return is_file($file) ? (int) @filesize($file) : 0;
    }
}
