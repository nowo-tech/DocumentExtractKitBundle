<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandRunnerInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use RuntimeException;

use function glob;
use function implode;
use function is_executable;
use function preg_match_all;
use function sort;
use function trim;

/**
 * Local OCR: `tesseract` on images, and on PDF pages rendered by `pdftoppm` (300 dpi, at most `max_pages`). The text
 * is read with the type's heuristic finder (confidence 0.5, raised by the deterministic checks). Every program runs
 * with a total and an idle timeout; the files live in a private temporary directory removed after the call.
 */
final readonly class TesseractEngine implements DocumentExtractorInterface
{
    /** Engine name. */
    public const NAME = 'tesseract';

    /** Raster types tesseract reads directly. */
    public const IMAGES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/tiff' => 'tif', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    /**
     * @param string $tesseract path of `tesseract` (env-only)
     * @param string $pdftoppm path of `pdftoppm` (env-only)
     * @param string $languages tesseract languages (`spa+eng`)
     */
    public function __construct(
        private CommandRunnerInterface $runner,
        private TempFiles $temp,
        private string $tesseract = '/usr/bin/tesseract',
        private string $pdftoppm = '/usr/bin/pdftoppm',
        private string $languages = 'spa+eng',
        private float $timeout = 60.0,
        private float $idleTimeout = 30.0,
        private int $maxPages = 10,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * {@inheritDoc}
     */
    public function kind(): EngineKind
    {
        return EngineKind::Local;
    }

    /**
     * {@inheritDoc}
     */
    public function isAvailable(TenantId $tenant): bool
    {
        return is_executable($this->tesseract);
    }

    /**
     * {@inheritDoc}
     */
    public function region(TenantId $tenant): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function retention(TenantId $tenant): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function meteredByHost(): bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function model(TenantId $tenant): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function estimate(ExtractionInput $input, DocumentTypeInterface $type): EngineUsage
    {
        return new EngineUsage(0);
    }

    /**
     * {@inheritDoc}
     */
    public function supports(ExtractionInput $input, DocumentTypeInterface $type): bool
    {
        return isset(self::IMAGES[$input->mediaType]) || ($input->isPdf() && is_executable($this->pdftoppm));
    }

    /**
     * {@inheritDoc}
     */
    public function extract(ExtractionInput $input, DocumentTypeInterface $type): EngineCandidate
    {
        $extension = self::IMAGES[$input->mediaType] ?? 'pdf';
        try {
            $text = $this->temp->with($input->bytes(), $extension, fn (string $file, string $dir): string => $extension === 'pdf' ? $this->pdf($file, $dir) : $this->ocr($file));
        } catch (EngineFailedException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new EngineFailedException('work_dir', true, $e);
        }
        if (preg_match_all('/[\p{L}\p{N}]/u', $text) < 10) {
            throw new EngineDeclinedException();
        }

        return new EngineCandidate($type->findFields($text), [], 0.5, null, new EngineUsage($input->pages), $text);
    }

    /**
     * Renders the pages and reads each one.
     */
    private function pdf(string $file, string $dir): string
    {
        $render = $this->runner->run([$this->pdftoppm, '-r', '300', '-gray', '-png', '-f', '1', '-l', (string) $this->maxPages, $file, $dir . '/page'], $this->timeout, $this->idleTimeout);
        $this->check($render->timedOut, $render->succeeded());
        $pages = glob($dir . '/page*.png') ?: [];
        sort($pages);
        $texts = [];
        foreach ($pages as $page) {
            $texts[] = $this->ocr($page);
        }

        return implode("\n\f\n", $texts);
    }

    /**
     * OCR of one image.
     */
    private function ocr(string $image): string
    {
        $result = $this->runner->run([$this->tesseract, $image, 'stdout', '-l', $this->languages, '--psm', '6'], $this->timeout, $this->idleTimeout);
        $this->check($result->timedOut, $result->succeeded());

        return trim($result->output);
    }

    /**
     * Fails on a timeout or a non-zero exit.
     */
    private function check(bool $timedOut, bool $succeeded): void
    {
        if ($timedOut) {
            throw new EngineFailedException('timeout', false);
        }
        if (!$succeeded) {
            throw new EngineFailedException('process', false);
        }
    }
}
