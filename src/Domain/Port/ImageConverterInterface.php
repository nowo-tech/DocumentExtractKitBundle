<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;

/**
 * Converts an image format no engine reads (HEIC / HEIF) to PNG before OCR and the other engines (0.2.0 slice S7,
 * Q-DX2-10). The bundle's adapter runs the external `heif-convert` under `prlimit` in a private directory; a host may
 * alias its own (`engines.heic.converter`). An adapter must never decode the image inside the PHP process (a decoder
 * crash would take a long-running worker down), must cap the image size before decoding and must return PNG bytes
 * only. Stateless: nothing is kept between calls.
 */
interface ImageConverterInterface
{
    /**
     * Whether the converter can run (its programs are installed).
     */
    public function available(): bool;

    /**
     * The primary image of the file at `$path` as PNG bytes.
     *
     * @throws EngineFailedException with a static reason: `unavailable` (the converter cannot run), `too_large` (file,
     *                               dimensions or output above the caps), `unreadable` (not a readable image, or the
     *                               output is not a PNG), `process` (the conversion failed), `timeout` or `work_dir`
     *                               (both transient)
     */
    public function toPng(string $path): string;
}
