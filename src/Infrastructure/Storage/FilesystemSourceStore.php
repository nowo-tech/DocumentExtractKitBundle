<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Storage;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use RuntimeException;

use function copy;
use function dirname;
use function fopen;
use function hash;
use function is_dir;
use function is_file;
use function mkdir;
use function preg_match;
use function rename;
use function str_starts_with;
use function substr;
use function unlink;

/**
 * Keeps source files in a private local directory (`storage.directory`, env-only; outside the web root), one file per
 * extraction under `<tenant hash>/<id[0..1]>/<id>`. The reference is that relative path: it never contains a client
 * file name or the tenant id itself. Files are written 0600 through a temporary name and renamed into place.
 */
final readonly class FilesystemSourceStore implements SourceFileStoreInterface
{
    /**
     * @param string $directory absolute directory
     */
    public function __construct(private string $directory)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function put(TenantId $tenant, DocumentId $id, string $path, string $mediaType): string
    {
        $reference = self::tenantDir($tenant) . '/' . substr($id->value, 0, 2) . '/' . $id->value;
        $target    = $this->path($tenant, $reference);
        $dir       = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('The source directory cannot be created.');
        }
        $partial = $target . '.part';
        if (!@copy($path, $partial)) {
            throw new RuntimeException('The source file cannot be written.');
        }
        @chmod($partial, 0600);
        if (!@rename($partial, $target)) {
            @unlink($partial);

            throw new RuntimeException('The source file cannot be written.');
        }

        return $reference;
    }

    /**
     * {@inheritDoc}
     */
    public function read(TenantId $tenant, string $reference)
    {
        $path   = $this->path($tenant, $reference);
        $stream = is_file($path) ? @fopen($path, 'r') : false;

        return $stream !== false ? $stream : throw new RuntimeException('The source file cannot be read.');
    }

    /**
     * {@inheritDoc}
     */
    public function delete(TenantId $tenant, string $reference): void
    {
        $path = $this->path($tenant, $reference);
        if (is_file($path) && !@unlink($path)) {
            throw new RuntimeException('The source file cannot be deleted.');
        }
    }

    /**
     * The absolute path of a reference of the tenant; references of another tenant, or that could leave the
     * directory, are refused.
     */
    private function path(TenantId $tenant, string $reference): string
    {
        if (preg_match('#\A[0-9a-f]{16}/[0-9a-f]{2}/[0-9a-f-]{36}\z#D', $reference) !== 1 || !str_starts_with($reference, self::tenantDir($tenant) . '/')) {
            throw new RuntimeException('Invalid source reference.');
        }

        return $this->directory . '/' . $reference;
    }

    /**
     * The tenant's directory name (a hash prefix: tenant ids never reach the file system).
     */
    private static function tenantDir(TenantId $tenant): string
    {
        return substr(hash('sha256', $tenant->value), 0, 16);
    }
}
