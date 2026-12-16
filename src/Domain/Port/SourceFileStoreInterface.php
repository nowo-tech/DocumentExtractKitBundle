<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use RuntimeException;

/**
 * Where source files live (a private local directory by default; a host aliases `storage.service` to its own, for
 * example its object storage). References are opaque to the rest of the bundle and bound to their tenant: a store
 * refuses a reference of another tenant. Files are scanned before `put()`.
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
     * A readable stream of a stored file (the caller closes it).
     *
     * @throws RuntimeException when it cannot be read or belongs to another tenant
     *
     * @return resource
     */
    public function read(TenantId $tenant, string $reference);

    /**
     * Deletes a stored file; a missing file is not an error.
     *
     * @throws RuntimeException when the reference belongs to another tenant
     */
    public function delete(TenantId $tenant, string $reference): void;
}
