<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Port\ImageConverterInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandRunnerInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use RuntimeException;

use function file_get_contents;
use function filesize;
use function in_array;
use function is_executable;
use function is_file;
use function is_link;
use function is_string;
use function preg_match;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function unpack;
use function version_compare;

/**
 * HEIC / HEIF to PNG with the external libheif programs (0.2.0 slice S7, Q-DX2-10); nothing is decoded in the PHP
 * process (a decoder crash would take a long-running worker down; libheif and its HEVC decoder have had memory-safety
 * flaws):
 *
 * 1. the file must be at most `max_bytes`, start with an ISO-BMFF `ftyp` box of a HEIF brand and declare image sizes
 *    (`ispe` properties) that are all within `max_megapixels` and {@see self::MAX_SIDE} pixels a side (read in PHP,
 *    container headers only: a size cropped down for display by a `clap` box does not hide the coded size);
 * 2. `heif-info` reads the primary image's displayed size from the container (nothing is decoded); above the same
 *    caps the file is refused before any decoding;
 * 3. `heif-convert in.heic out.png` decodes the primary image only (no auxiliary, depth or thumbnail images);
 * 4. the output must be a PNG (magic bytes and `IHDR`), within the pixel cap and at most the output cap.
 *
 * Both programs always run under `prlimit` (address space `memory_limit`, CPU seconds `cpu_seconds`, largest written
 * file = the output cap) with a wall-clock `timeout`, from an argument list (never a shell), in a fresh private
 * directory (0700, random name) that is removed before the call returns whatever happens. Without `prlimit` or either
 * program the converter is unavailable: there is no fallback. With `min_libheif` set, a libheif older than it is
 * unavailable too. Stateless.
 */
final readonly class HeifConverter implements ImageConverterInterface
{
    /** PNG signature. */
    public const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    /** Largest side, pixels (whatever the pixel cap allows). */
    public const MAX_SIDE = 32768;

    /** ISO-BMFF brands of HEIF files (image and sequence, HEVC and generic). */
    public const BRANDS = ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'hevm', 'hevs', 'mif1', 'mif2', 'msf1'];

    /**
     * @param string $heifInfo path of `heif-info` (env-only)
     * @param string $heifConvert path of `heif-convert` (env-only)
     * @param string $prlimit path of `prlimit` (env-only); required
     * @param float $timeout wall-clock seconds of each program
     * @param int $maxMegapixels largest image, millions of pixels (`engines.tesseract.max_megapixels`)
     * @param int $maxBytes largest HEIC / HEIF file, bytes
     * @param int $memoryLimit address-space cap of each program, bytes
     * @param int $cpuSeconds CPU-time cap of each program, seconds
     * @param string|null $minLibheif lowest libheif version allowed (`engines.heic.min_libheif`), or null
     */
    public function __construct(
        private CommandRunnerInterface $runner,
        private TempFiles $temp,
        private string $heifInfo = '/usr/bin/heif-info',
        private string $heifConvert = '/usr/bin/heif-convert',
        private string $prlimit = '/usr/bin/prlimit',
        private float $timeout = 30.0,
        private int $maxMegapixels = 40,
        private int $maxBytes = 52428800,
        private int $memoryLimit = 1073741824,
        private int $cpuSeconds = 30,
        private ?string $minLibheif = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function available(): bool
    {
        return is_executable($this->heifInfo) && is_executable($this->heifConvert) && is_executable($this->prlimit);
    }

    /**
     * The libheif version `heif-convert` reports (`1.19.8`), or null when it cannot run or says nothing readable.
     */
    public function version(): ?string
    {
        if (!$this->available()) {
            return null;
        }
        $run = $this->runner->run($this->confined([$this->heifConvert, '--version']), $this->timeout, $this->timeout);

        return $run->succeeded() && preg_match('/(\d{1,3}\.\d{1,3}\.\d{1,4})/', $run->output, $m) === 1 ? $m[1] : null;
    }

    /**
     * Whether the installed libheif is at least `min_libheif` (true when no minimum is set; false when unknown).
     */
    public function meetsMinimum(?string $version): bool
    {
        return $this->minLibheif === null || ($version !== null && version_compare($version, $this->minLibheif, '>='));
    }

    /**
     * {@inheritDoc}
     */
    public function toPng(string $path): string
    {
        if (!$this->available() || ($this->minLibheif !== null && !$this->meetsMinimum($this->version()))) {
            throw new EngineFailedException('unavailable', false, null, false);
        }
        $size = is_file($path) ? (int) @filesize($path) : 0;
        if ($size > $this->maxBytes) {
            throw new EngineFailedException('too_large', false, null, false);
        }
        $bytes = $size > 0 ? @file_get_contents($path) : false;
        if (!is_string($bytes) || !self::isHeif($bytes) || ($sizes = self::declaredSizes($bytes)) === []) {
            throw new EngineFailedException('unreadable', false, null, false);
        }
        foreach ($sizes as [$width, $height]) {
            $this->checkPixels($width, $height);
        }
        try {
            return $this->temp->with($bytes, 'heic', fn (string $file, string $dir): string => $this->convert($file, $dir));
        } catch (EngineFailedException $e) {
            throw $e;
        } catch (RuntimeException) {
            throw new EngineFailedException('work_dir', true, null, false);
        }
    }

    /**
     * Whether the bytes start with an ISO-BMFF `ftyp` box naming a HEIF brand (major or compatible).
     */
    public static function isHeif(string $bytes): bool
    {
        if (strlen($bytes) < 16 || substr($bytes, 4, 4) !== 'ftyp') {
            return false;
        }
        /** @var array{1: int} $box */
        $box = unpack('N', substr($bytes, 0, 4));
        $end = $box[1];
        if ($end < 16 || $end > 256 || $end > strlen($bytes)) {
            return false;
        }
        for ($at = 8; $at + 4 <= $end; $at += 4) {
            // The major brand, the minor version (never a brand) and the compatible brands.
            if ($at !== 12 && in_array(substr($bytes, $at, 4), self::BRANDS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every image size the container declares: the width and height of each `ispe` property box (20 bytes: size,
     * type, version and flags, width, height). Header bytes only; nothing is decoded.
     *
     * @return list<array{int, int}>
     */
    public static function declaredSizes(string $bytes): array
    {
        $sizes = [];
        for ($at = strpos($bytes, 'ispe', 4); $at !== false; $at = strpos($bytes, 'ispe', $at + 4)) {
            if (strlen($bytes) >= $at + 16 && substr($bytes, $at - 4, 4) === "\0\0\0\x14") {
                /** @var array{1: int, 2: int} $size */
                $size    = unpack('N2', substr($bytes, $at + 8, 8));
                $sizes[] = [$size[1], $size[2]];
            }
        }

        return $sizes;
    }

    /**
     * The size check, the conversion and the output check in the private directory.
     */
    private function convert(string $file, string $dir): string
    {
        $info = $this->runner->run($this->confined([$this->heifInfo, $file]), $this->timeout, $this->timeout);
        if ($info->timedOut) {
            throw new EngineFailedException('timeout', true, null, false);
        }
        if (!$info->succeeded() || preg_match('/^image: (\d{1,9})x(\d{1,9}) \(id=\d+\),[^\n]*\bprimary\b/m', $info->output, $m) !== 1) {
            throw new EngineFailedException('unreadable', false, null, false);
        }
        $this->checkPixels((int) $m[1], (int) $m[2]);

        $out = $dir . '/out.png';
        $run = $this->runner->run($this->confined([$this->heifConvert, $file, $out]), $this->timeout, $this->timeout);
        if ($run->timedOut) {
            throw new EngineFailedException('timeout', true, null, false);
        }
        if (!$run->succeeded() || is_link($out) || !is_file($out)) {
            throw new EngineFailedException('process', false, null, false);
        }
        if ((int) @filesize($out) > $this->outputCap()) {
            throw new EngineFailedException('too_large', false, null, false);
        }
        $png = (string) @file_get_contents($out);
        if (!str_starts_with($png, self::PNG_MAGIC) || strlen($png) < 24 || substr($png, 12, 4) !== 'IHDR') {
            throw new EngineFailedException('unreadable', false, null, false);
        }
        /** @var array{1: int, 2: int} $ihdr */
        $ihdr = unpack('N2', substr($png, 16, 8));
        $this->checkPixels($ihdr[1], $ihdr[2]);

        return $png;
    }

    /**
     * Refuses an image above the pixel cap or the side cap.
     *
     * @throws EngineFailedException
     */
    private function checkPixels(int $width, int $height): void
    {
        if ($width < 1 || $height < 1) {
            throw new EngineFailedException('unreadable', false, null, false);
        }
        if ($width > self::MAX_SIDE || $height > self::MAX_SIDE || $width * $height > $this->maxMegapixels * 1_000_000) {
            throw new EngineFailedException('too_large', false, null, false);
        }
    }

    /**
     * Largest PNG accepted (and largest file a program may write): 8 bytes a pixel at the pixel cap (16-bit RGBA
     * uncompressed) plus 1 MiB.
     */
    private function outputCap(): int
    {
        return $this->maxMegapixels * 8_000_000 + 1_048_576;
    }

    /**
     * The command under `prlimit`: address space, CPU time and largest written file.
     *
     * @param list<string> $command
     *
     * @return list<string>
     */
    private function confined(array $command): array
    {
        return [$this->prlimit, '--as=' . $this->memoryLimit, '--cpu=' . $this->cpuSeconds, '--fsize=' . $this->outputCap(), '--', ...$command];
    }
}
