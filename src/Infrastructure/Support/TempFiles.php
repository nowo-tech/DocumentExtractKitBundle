<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Support;

use RuntimeException;

use function bin2hex;
use function file_put_contents;
use function glob;
use function is_dir;
use function is_file;
use function mkdir;
use function random_bytes;
use function rmdir;
use function unlink;

/**
 * Private temporary files for one engine call (mode 0600 directory per call, removed afterwards). Never shared
 * between requests.
 */
final readonly class TempFiles
{
    /**
     * @param string $baseDir the bundle's work directory (`engines.work_dir`)
     */
    public function __construct(private string $baseDir)
    {
    }

    /**
     * Runs `$work` with a fresh private directory holding `$bytes` as `input.<extension>`; removes it afterwards.
     *
     * @template T
     *
     * @param callable(string $file, string $dir): T $work
     *
     * @return T
     *
     * @throws RuntimeException when the directory or the file cannot be written
     */
    public function with(string $bytes, string $extension, callable $work): mixed
    {
        if (!is_dir($this->baseDir) && !@mkdir($this->baseDir, 0700, true) && !is_dir($this->baseDir)) {
            throw new RuntimeException('The work directory cannot be created.');
        }
        $dir = $this->baseDir . '/dx-' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700)) {
            throw new RuntimeException('The temporary directory cannot be created.');
        }
        try {
            $file = $dir . '/input.' . $extension;
            if (@file_put_contents($file, $bytes) === false) {
                throw new RuntimeException('The temporary file cannot be written.');
            }

            return $work($file, $dir);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $leftover) {
                if (is_file($leftover)) {
                    @unlink($leftover);
                }
            }
            @rmdir($dir);
        }
    }
}
