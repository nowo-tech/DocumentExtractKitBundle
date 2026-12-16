<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use RuntimeException;

use function base64_decode;
use function file_put_contents;
use function is_file;
use function str_repeat;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Temporary sample files that `finfo` sniffs as the named type. Remove them with {@see self::cleanUp()}.
 */
final class Files
{
    /** A 1×1 PNG. */
    public const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /** @var list<string> */
    private array $paths = [];

    /**
     * A PDF with that many page objects (`application/pdf`).
     */
    public function pdf(int $pages = 1, string $marker = ''): string
    {
        return $this->write("%PDF-1.4\n" . str_repeat("<< /Type /Page >>\n", $pages) . $marker . "\n%%EOF\n");
    }

    /**
     * A 1×1 PNG (`image/png`).
     */
    public function png(): string
    {
        return $this->write(base64_decode(self::PNG_BASE64, true));
    }

    /**
     * Bytes `finfo` calls `image/heic`.
     */
    public function heic(): string
    {
        return $this->write("\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic" . str_repeat("\0", 40));
    }

    /**
     * Bytes `finfo` calls `application/octet-stream`.
     */
    public function binary(): string
    {
        return $this->write("PK\x03\x04" . str_repeat("\0", 40));
    }

    /**
     * Any bytes.
     */
    public function write(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'docx-file-');
        if ($path === false) {
            throw new RuntimeException('No temporary file.');
        }
        file_put_contents($path, $bytes);

        return $this->paths[] = $path;
    }

    public function cleanUp(): void
    {
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->paths = [];
    }
}
