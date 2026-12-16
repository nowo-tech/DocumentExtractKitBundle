<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Dbal;

use UnexpectedValueException;

/**
 * The extracted data of a row could not be decrypted or decoded (wrong or rotated key, tampered ciphertext, corrupt
 * JSON). The row is never loaded with an empty payload, so no later write can overwrite the stored data with nothing:
 * the read fails (a server error) until the key or the row is fixed.
 */
final class UnreadablePayloadException extends UnexpectedValueException
{
}
