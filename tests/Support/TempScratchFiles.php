<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Port\ScratchFilesInterface;
use RuntimeException;
use Throwable;

use function file_put_contents;
use function is_file;
use function stream_get_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * {@see ScratchFilesInterface} on the system temporary directory; records the paths it created and removed.
 */
final class TempScratchFiles implements ScratchFilesInterface
{
    /** @var list<string> */
    public array $created = [];

    /** @var list<string> */
    public array $removed = [];

    public ?Throwable $failure = null;

    public function fromStream($stream): string
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }
        $path = tempnam(sys_get_temp_dir(), 'docx-scratch-');
        if ($path === false) {
            throw new RuntimeException('No temporary file.');
        }
        file_put_contents($path, (string) stream_get_contents($stream));
        $this->created[] = $path;

        return $path;
    }

    public int $sweeps = 0;

    public function sweep(): void
    {
        ++$this->sweeps;
    }

    public function remove(string $path): void
    {
        $this->removed[] = $path;
        if (is_file($path)) {
            unlink($path);
        }
    }
}
