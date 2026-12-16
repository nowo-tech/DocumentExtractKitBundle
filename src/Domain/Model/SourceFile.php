<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use InvalidArgumentException;

use function preg_match;

/**
 * The stored source file of an extraction: the store's reference (opaque), the sniffed media type, the size, the
 * SHA-256 and the page count (1 for images and bank files). The original file name is never kept.
 */
final readonly class SourceFile
{
    /**
     * @throws InvalidArgumentException
     */
    public function __construct(
        public string $reference,
        public string $mediaType,
        public int $size,
        public string $sha256,
        public int $pages,
    ) {
        if ($reference === '' || preg_match('/\A[A-Za-z0-9:._\/-]{1,255}\z/D', $reference) !== 1) {
            throw new InvalidArgumentException('Invalid source reference.');
        }
        if (preg_match('/\A[a-z0-9.+-]+\/[a-z0-9.+-]+\z/D', $mediaType) !== 1) {
            throw new InvalidArgumentException('Invalid media type.');
        }
        if ($size < 0 || $pages < 1 || preg_match('/\A[0-9a-f]{64}\z/D', $sha256) !== 1) {
            throw new InvalidArgumentException('Invalid source file metadata.');
        }
    }
}
