<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Port\PdfPageCopierInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandRunnerInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use RuntimeException;

use function fclose;
use function file_get_contents;
use function fopen;
use function is_file;
use function max;

/**
 * {@see PdfPageCopierInterface} on poppler-utils: `pdfseparate -f 1 -l N` writes the first N pages the parser sees as
 * single-page files and `pdfunite` joins them, in a fresh private (0700) directory, with an argument list, total and
 * idle timeouts and the memory cap of {@see CommandRunnerInterface}. Only the pages pdfinfo counted reach the copy.
 */
final readonly class PopplerPageCopier implements PdfPageCopierInterface
{
    /**
     * @param string $pdfseparate path of `pdfseparate` (env-only)
     * @param string $pdfunite path of `pdfunite` (env-only)
     */
    public function __construct(
        private CommandRunnerInterface $runner,
        private TempFiles $temp,
        private string $pdfseparate = '/usr/bin/pdfseparate',
        private string $pdfunite = '/usr/bin/pdfunite',
        private float $timeout = 30.0,
        private float $idleTimeout = 30.0,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function firstPages(string $path, int $pages): ?string
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            return null;
        }
        $pages = max(1, $pages);
        try {
            return $this->temp->with($bytes, 'pdf', fn (string $file, string $dir): ?string => $this->cut($file, $dir, $pages));
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Splits and joins inside the private directory, then copies the result to a scratch file.
     *
     * @throws RuntimeException when the scratch copy cannot be written
     */
    private function cut(string $file, string $dir, int $pages): ?string
    {
        if (!$this->runner->run([$this->pdfseparate, '-f', '1', '-l', (string) $pages, $file, $dir . '/page-%d.pdf'], $this->timeout, $this->idleTimeout)->succeeded()) {
            return null;
        }
        $parts = [];
        for ($page = 1; $page <= $pages; ++$page) {
            $part = $dir . '/page-' . $page . '.pdf';
            if (!is_file($part)) {
                return null;
            }
            $parts[] = $part;
        }
        $out = $dir . '/first-pages.pdf';
        if (!$this->runner->run([$this->pdfunite, ...$parts, $out], $this->timeout, $this->idleTimeout)->succeeded() || !is_file($out)) {
            return null;
        }
        $stream = @fopen($out, 'r') ?: throw new RuntimeException('The cut PDF cannot be read.');
        try {
            return $this->temp->fromStream($stream);
        } finally {
            fclose($stream);
        }
    }
}
