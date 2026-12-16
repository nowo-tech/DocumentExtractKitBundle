<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Support;

use Nowo\DocumentExtractKitBundle\Domain\Port\ScratchFilesInterface;
use RuntimeException;

use function bin2hex;
use function chmod;
use function fclose;
use function file_put_contents;
use function fopen;
use function glob;
use function is_dir;
use function is_file;
use function mkdir;
use function random_bytes;
use function rmdir;
use function str_starts_with;
use function stream_copy_to_stream;
use function unlink;

/**
 * Private temporary files for one engine call (mode 0600 directory per call, removed afterwards). Never shared
 * between requests.
 */
final readonly class TempFiles implements ScratchFilesInterface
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
     * @throws RuntimeException when the directory or the file cannot be written
     *
     * @return T
     */
    public function with(string $bytes, string $extension, callable $work): mixed
    {
        $this->ensureBase();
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

    /**
     * {@inheritDoc}
     */
    public function fromStream($stream): string
    {
        $this->ensureBase();
        $path = $this->baseDir . '/src-' . bin2hex(random_bytes(8));
        $out  = @fopen($path, 'x');
        if ($out === false) {
            throw new RuntimeException('The temporary copy cannot be created.');
        }
        @chmod($path, 0600);
        $copied = stream_copy_to_stream($stream, $out);
        fclose($out);
        if ($copied === false) {
            @unlink($path);

            throw new RuntimeException('The temporary copy cannot be written.');
        }

        return $path;
    }

    /**
     * {@inheritDoc}
     */
    public function remove(string $path): void
    {
        if (str_starts_with($path, $this->baseDir . '/src-') && is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Creates the work directory when missing.
     *
     * @throws RuntimeException
     */
    private function ensureBase(): void
    {
        if (!is_dir($this->baseDir) && !@mkdir($this->baseDir, 0700, true) && !is_dir($this->baseDir)) {
            throw new RuntimeException('The work directory cannot be created.');
        }
    }
}
