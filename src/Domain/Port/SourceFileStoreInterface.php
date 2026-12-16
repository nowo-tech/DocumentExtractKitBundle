<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use RuntimeException;

/**
 * Where source files live (a private local directory by default, StorageKit through the bridge). References are
 * opaque to the rest of the bundle.
 */
interface SourceFileStoreInterface
{
    /**
     * Stores the file at `$path` (already scanned) and returns its reference.
     *
     * @throws RuntimeException when storing fails
     */
    public function put(TenantId $tenant, DocumentId $id, string $path, string $mediaType): string;

    /**
     * The bytes of a stored file.
     *
     * @throws RuntimeException when it cannot be read
     */
    public function read(string $reference): string;

    /**
     * Deletes a stored file; a missing file is not an error.
     */
    public function delete(string $reference): void;
}
