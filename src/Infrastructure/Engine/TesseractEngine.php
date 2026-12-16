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
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfInspectorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandRunnerInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use RuntimeException;

use function array_map;
use function array_sum;
use function ceil;
use function count;
use function explode;
use function floor;
use function getimagesize;
use function glob;
use function implode;
use function is_executable;
use function is_numeric;
use function min;
use function preg_match_all;
use function round;
use function rtrim;
use function sort;
use function sqrt;
use function trim;

/**
 * Local OCR: `tesseract` on images, and on PDF pages rendered by `pdftoppm` (at most `max_pages`). The text is rebuilt
 * from tesseract's TSV words (lines by block, paragraph and line) and read with the type's heuristic finder
 * (confidence 0.5, raised by the deterministic checks); the mean word confidence is the text confidence.
 *
 * Pixel limits: an image larger than `max_megapixels` (read from its header, nothing decoded) is refused; a PDF's
 * page sizes come from {@see PdfInspectorInterface} and the render resolution is lowered from `dpi` until the largest
 * page fits in `max_megapixels` (below 72 dpi the document is refused), and `pdftoppm` renders at most that many
 * pixels per page whatever the file claims. Every program runs with a total and an idle timeout; the files live in a
 * private temporary directory removed after the call.
 */
final readonly class TesseractEngine implements DocumentExtractorInterface
{
    /** Engine name. */
    public const NAME = 'tesseract';

    /** Lowest render resolution worth reading. */
    public const MIN_DPI = 72;

    /** Raster types tesseract reads directly. */
    public const IMAGES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/tiff' => 'tif', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    /**
     * @param string $tesseract path of `tesseract` (env-only)
     * @param string $pdftoppm path of `pdftoppm` (env-only)
     * @param string $languages tesseract languages (`spa+eng`)
     * @param int $dpi highest render resolution of PDF pages
     * @param int $maxMegapixels largest image or rendered page, in millions of pixels
     */
    public function __construct(
        private CommandRunnerInterface $runner,
        private TempFiles $temp,
        private PdfInspectorInterface $pdfs,
        private string $tesseract = '/usr/bin/tesseract',
        private string $pdftoppm = '/usr/bin/pdftoppm',
        private string $languages = 'spa+eng',
        private float $timeout = 60.0,
        private float $idleTimeout = 30.0,
        private int $maxPages = 10,
        private int $dpi = 300,
        private int $maxMegapixels = 40,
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
            [$text, $confidences] = $this->temp->with($input->bytes(), $extension, fn (string $file, string $dir): array => $extension === 'pdf' ? $this->pdf($file, $dir) : $this->image($file));
        } catch (EngineFailedException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new EngineFailedException('work_dir', true, $e);
        }
        if (preg_match_all('/[\p{L}\p{N}]/u', $text) < 10) {
            throw new EngineDeclinedException();
        }
        $confidence = $confidences === [] ? null : round(min(1.0, array_sum($confidences) / count($confidences) / 100), 3);

        return new EngineCandidate($type->findFields($text), [], 0.5, null, new EngineUsage($input->pages), $text, $confidence);
    }

    /**
     * Renders the pages (resolution lowered to the pixel limit) and reads each one.
     *
     * @return array{string, list<float>}
     */
    private function pdf(string $file, string $dir): array
    {
        $side = $this->pdfs->inspect($file, $this->maxPages)?->largestSide() ?? 0.0;
        if ($side <= 0.0) {
            throw new EngineFailedException('unreadable', false);
        }
        $inches = $side / 72;
        $dpi    = (int) min($this->dpi, floor(sqrt($this->maxMegapixels * 1_000_000) / $inches));
        if ($dpi < self::MIN_DPI) {
            throw new EngineFailedException('too_large', false);
        }
        $box    = (string) (int) ceil($inches * $dpi);
        $render = $this->runner->run([$this->pdftoppm, '-r', (string) $dpi, '-gray', '-png', '-f', '1', '-l', (string) $this->maxPages, '-W', $box, '-H', $box, $file, $dir . '/page'], $this->timeout, $this->idleTimeout);
        $this->check($render->timedOut, $render->succeeded());
        $pages = glob($dir . '/page*.png') ?: [];
        sort($pages);
        $texts       = [];
        $confidences = [];
        foreach ($pages as $page) {
            [$text, $read] = $this->ocr($page);
            $texts[]       = $text;
            $confidences   = [...$confidences, ...$read];
        }

        return [implode("\n\f\n", $texts), $confidences];
    }

    /**
     * Checks an uploaded image's size from its header (nothing decoded), then reads it.
     *
     * @return array{string, list<float>}
     */
    private function image(string $file): array
    {
        $size = @getimagesize($file);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new EngineFailedException('unreadable', false);
        }
        if ($this->maxMegapixels * 1_000_000 < $size[0] * $size[1]) {
            throw new EngineFailedException('too_large', false);
        }

        return $this->ocr($file);
    }

    /**
     * OCR of one image: its text and the confidence (0..100) of each word.
     *
     * @return array{string, list<float>}
     */
    private function ocr(string $image): array
    {
        $result = $this->runner->run([$this->tesseract, $image, 'stdout', '-l', $this->languages, '--psm', '6', 'tsv'], $this->timeout, $this->idleTimeout);
        $this->check($result->timedOut, $result->succeeded());

        return self::words($result->output);
    }

    /**
     * Rebuilds the text from tesseract's TSV (`level page block par line word left top width height conf text`):
     * words joined by spaces, one line per block, paragraph and line; returns it with the confidences (>= 0) of the
     * words read.
     *
     * @return array{string, list<float>}
     */
    public static function words(string $tsv): array
    {
        $lines       = [];
        $confidences = [];
        foreach (explode("\n", $tsv) as $row) {
            $columns = explode("\t", rtrim($row, "\r"));
            if (count($columns) < 12 || $columns[0] !== '5' || trim($columns[11]) === '') {
                continue;
            }
            $lines[$columns[1] . '.' . $columns[2] . '.' . $columns[3] . '.' . $columns[4]][] = trim($columns[11]);
            if (is_numeric($columns[10]) && (float) $columns[10] >= 0) {
                $confidences[] = (float) $columns[10];
            }
        }

        return [implode("\n", array_map(static fn (array $words): string => implode(' ', $words), $lines)), $confidences];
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
