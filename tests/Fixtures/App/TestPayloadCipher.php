<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Fixtures\App;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\PayloadCipherInterface;
use RuntimeException;

use function base64_decode;
use function base64_encode;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Reversible test cipher bound to the tenant and the extraction id: `enc:<tenant>:<id>:<base64>`. Decrypting with
 * another tenant or id, or a value without the prefix, fails.
 */
final class TestPayloadCipher implements PayloadCipherInterface
{
    public function encrypt(TenantId $tenant, DocumentId $id, string $plaintext): string
    {
        return 'enc:' . $tenant->value . ':' . $id->value . ':' . base64_encode($plaintext);
    }

    public function decrypt(TenantId $tenant, DocumentId $id, string $ciphertext): string
    {
        $prefix = 'enc:' . $tenant->value . ':' . $id->value . ':';
        if (!str_starts_with($ciphertext, $prefix)) {
            throw new RuntimeException('Not encrypted for this tenant.');
        }
        $plain = base64_decode(substr($ciphertext, strlen($prefix)), true);

        return $plain === false ? throw new RuntimeException('Corrupt ciphertext.') : $plain;
    }
}
