<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use RuntimeException;

/**
 * Optional encryption at rest of the extracted data (payload, issues, field confidence, party candidates). Off by
 * default; a host aliases `storage.payload_cipher` to its own (for example over its encryption bundle). With a
 * cipher the line and movement query tables are not written (they would hold the same data in clear).
 *
 * Implementations must bind the ciphertext to the tenant and the extraction id (authenticated associated data, for
 * example `tenant ‖ 0x00 ‖ id` as the AEAD additional data), so a value copied to another row or tenant fails to
 * decrypt. A failure must throw: the bundle then refuses the row instead of reading it as empty. Source files are not
 * encrypted by the bundle (store them on an encrypted volume or behind an encrypting `SourceFileStoreInterface`).
 */
interface PayloadCipherInterface
{
    /**
     * Ciphertext of `$plaintext` (text-safe).
     *
     * @throws RuntimeException
     */
    public function encrypt(TenantId $tenant, DocumentId $id, string $plaintext): string;

    /**
     * Plaintext of `$ciphertext`.
     *
     * @throws RuntimeException
     */
    public function decrypt(TenantId $tenant, DocumentId $id, string $ciphertext): string;
}
