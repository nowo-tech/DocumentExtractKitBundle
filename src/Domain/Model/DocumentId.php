<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use InvalidArgumentException;

use function preg_match;

/**
 * Id of an extraction: a lower-case RFC 4122 UUID (the bundle generates version 7).
 */
final readonly class DocumentId
{
    /**
     * @throws InvalidArgumentException when the value is not a lower-case UUID
     */
    public function __construct(public string $value)
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid document id.');
        }
    }

    /**
     * Whether `$value` is a valid id.
     */
    public static function isValid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D', $value) === 1;
    }
}
