<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use function in_array;
use function preg_match_all;
use function str_starts_with;
use function substr;

/**
 * The media types intake accepts, sniffed from the content (never from the file name or the client's type), and a
 * lower bound of a PDF's pages.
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
     * Page objects (`/Type /Page`) visible in the raw bytes of a PDF: a lower bound only, since pages inside compressed
     * object streams are invisible to it. The page count itself comes from a real parser.
     */
    public static function pageObjects(string $bytes): int
    {
        return (int) preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $bytes);
    }

    /**
     * Number of `/Type /Pages` page-tree nodes visible in the raw bytes (a rebuilt copy has exactly one).
     */
    public static function pageTrees(string $bytes): int
    {
        return (int) preg_match_all('#/Type\s*/Pages(?![a-zA-Z])#', $bytes);
    }

    /**
     * Whether the bytes start like a PDF (`%PDF-`).
     */
    public static function looksLikePdf(string $bytes): bool
    {
        return str_starts_with(substr($bytes, 0, 1024), '%PDF-');
    }
}
