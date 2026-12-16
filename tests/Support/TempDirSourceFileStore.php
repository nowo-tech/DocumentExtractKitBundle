<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use RuntimeException;
use Throwable;

use function copy;
use function dirname;
use function file_put_contents;
use function fopen;
use function is_dir;
use function is_file;
use function mkdir;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * {@see SourceFileStoreInterface} on a private temporary directory (reference `tenant/id`). Test hooks make `put`,
 * `read` or `delete` throw; every call is recorded. Call {@see self::cleanUp()} in tearDown.
 */
final class TempDirSourceFileStore implements SourceFileStoreInterface
{
    public readonly string $directory;

    public ?Throwable $putFailure = null;

    public ?Throwable $readFailure = null;

    public ?Throwable $deleteFailure = null;

    /** @var list<string> */
    public array $calls = [];

    public function __construct()
    {
        $this->directory = sys_get_temp_dir() . '/docx-src-' . uniqid('', true);
        mkdir($this->directory, 0o700, true);
    }

    public function put(TenantId $tenant, DocumentId $id, string $path, string $mediaType): string
    {
        $this->calls[] = 'put';
        if ($this->putFailure instanceof Throwable) {
            throw $this->putFailure;
        }
        $dir = $this->directory . '/' . $tenant->value;
        if (!is_dir($dir)) {
            mkdir($dir, 0o700, true);
        }
        copy($path, $dir . '/' . $id->value);

        return $tenant->value . '/' . $id->value;
    }

    /**
     * Writes bytes at a reference directly (seeding).
     */
    public function seed(string $reference, string $bytes): void
    {
        $file = $this->directory . '/' . $reference;
        $dir  = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0o700, true);
        }
        file_put_contents($file, $bytes);
    }

    /**
     * Whether a file exists at the reference.
     */
    public function has(string $reference): bool
    {
        return is_file($this->directory . '/' . $reference);
    }

    public function read(TenantId $tenant, string $reference)
    {
        $this->calls[] = 'read';
        if ($this->readFailure instanceof Throwable) {
            throw $this->readFailure;
        }
        $file   = $this->directory . '/' . $reference;
        $stream = is_file($file) ? fopen($file, 'r') : false;
        if ($stream === false) {
            throw new RuntimeException('No such source file.');
        }

        return $stream;
    }

    public function delete(TenantId $tenant, string $reference): void
    {
        $this->calls[] = 'delete:' . $reference;
        if ($this->deleteFailure instanceof Throwable) {
            throw $this->deleteFailure;
        }
        $file = $this->directory . '/' . $reference;
        if (is_file($file)) {
            unlink($file);
        }
    }

    /**
     * Removes the directory tree.
     */
    public function cleanUp(): void
    {
        self::removeTree($this->directory);
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? self::removeTree($path) : unlink($path);
        }
        rmdir($dir);
    }
}
