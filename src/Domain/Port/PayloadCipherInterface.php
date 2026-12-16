<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use RuntimeException;

/**
 * Optional encryption at rest of the extracted data (payload, issues, field confidence, party candidates). Off by
 * default; a host aliases `storage.payload_cipher` to its own (for example over its encryption bundle). With a
 * cipher the line and movement query tables are not written (they would hold the same data in clear).
 */
interface PayloadCipherInterface
{
    /**
     * Ciphertext of `$plaintext` (text-safe).
     *
     * @throws RuntimeException
     */
    public function encrypt(TenantId $tenant, string $plaintext): string;

    /**
     * Plaintext of `$ciphertext`.
     *
     * @throws RuntimeException
     */
    public function decrypt(TenantId $tenant, string $ciphertext): string;
}
