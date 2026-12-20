<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Support;

use function str_starts_with;
use function strlen;
use function substr;
use function unpack;

/**
 * The checks of a converted PNG image before any engine reads it (0.2.0 slice S7): the PNG signature and an `IHDR`
 * chunk first, a size within {@see self::outputCap()}, and a pixel size within the megapixel cap and
 * {@see self::MAX_SIDE} pixels a side. Shared by the bundle's libheif converter and the pipeline, which checks the
 * output of a host converter the same way (ZNT-I3). Headers only; nothing is decoded. Stateless.
 */
final class PngImage
{
    /** PNG signature. */
    public const MAGIC = "\x89PNG\r\n\x1a\n";

    /** Largest side, pixels (whatever the pixel cap allows). */
    public const MAX_SIDE = 32768;

    /**
     * Why the bytes are refused (`unreadable`: not a PNG, or an empty size; `too_large`: above a cap), or null.
     *
     * @param int $maxMegapixels largest image, millions of pixels
     */
    public static function refusal(string $png, int $maxMegapixels): ?string
    {
        if (!str_starts_with($png, self::MAGIC) || strlen($png) < 24 || substr($png, 12, 4) !== 'IHDR') {
            return 'unreadable';
        }
        if (strlen($png) > self::outputCap($maxMegapixels)) {
            return 'too_large';
        }
        /** @var array{1: int, 2: int} $ihdr */
        $ihdr = unpack('N2', substr($png, 16, 8));

        return self::pixels($ihdr[1], $ihdr[2], $maxMegapixels);
    }

    /**
     * Why an image size is refused (`unreadable` when a side is 0, `too_large` above a cap), or null.
     */
    public static function pixels(int $width, int $height, int $maxMegapixels): ?string
    {
        if ($width < 1 || $height < 1) {
            return 'unreadable';
        }

        return $width > self::MAX_SIDE || $height > self::MAX_SIDE || $width * $height > $maxMegapixels * 1_000_000 ? 'too_large' : null;
    }

    /**
     * Largest PNG accepted: 8 bytes a pixel at the pixel cap (16-bit RGBA uncompressed) plus 1 MiB.
     */
    public static function outputCap(int $maxMegapixels): int
    {
        return $maxMegapixels * 8_000_000 + 1_048_576;
    }
}
