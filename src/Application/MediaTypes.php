<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use function in_array;
use function preg_match_all;
use function str_starts_with;
use function substr;

/**
 * The media types intake accepts, sniffed from the content (never from the file name or the client's type), and a
 * cheap page count.
 */
final class MediaTypes
{
    /** Accepted sniffed types. */
    public const ACCEPTED = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'image/tiff',
        'image/heic',
        'image/heif',
        'text/plain',
        'text/csv',
        'application/csv',
        'application/xml',
        'text/xml',
    ];

    /**
     * Whether the sniffed type is accepted.
     */
    public static function accepts(string $mediaType): bool
    {
        return in_array($mediaType, self::ACCEPTED, true);
    }

    /**
     * Whether it needs the image converter (HEIC / HEIF).
     */
    public static function needsConversion(string $mediaType): bool
    {
        return $mediaType === 'image/heic' || $mediaType === 'image/heif';
    }

    /**
     * The canonical type of a sniffed one (`application/csv` → `text/csv`, `text/xml` → `application/xml`).
     */
    public static function canonical(string $mediaType): string
    {
        return match ($mediaType) {
            'application/csv' => 'text/csv',
            'text/xml'        => 'application/xml',
            default           => $mediaType,
        };
    }

    /**
     * Pages of a document: the page objects of a PDF (at least 1), 1 for anything else. An estimate used for limits.
     */
    public static function pages(string $mediaType, string $bytes): int
    {
        if ($mediaType !== 'application/pdf') {
            return 1;
        }
        $count = preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $bytes);

        return $count > 0 ? $count : 1;
    }

    /**
     * Whether the bytes start like a PDF (`%PDF-`).
     */
    public static function looksLikePdf(string $bytes): bool
    {
        return str_starts_with(substr($bytes, 0, 1024), '%PDF-');
    }

    /**
     * Pages of a stored file (reads PDFs only).
     */
    public static function pagesOfFile(string $mediaType, string $path): int
    {
        return $mediaType === 'application/pdf' ? self::pages($mediaType, (string) @file_get_contents($path)) : 1;
    }
}
