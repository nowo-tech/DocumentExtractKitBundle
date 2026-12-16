<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use InvalidArgumentException;

/**
 * The tenant (organisation, workspace…) an extraction belongs to: 1–128 printable ASCII bytes, compared exactly.
 * Single-tenant hosts use {@see self::DEFAULT}.
 */
final readonly class TenantId
{
    /** The tenant of single-tenant hosts. */
    public const DEFAULT = 'default';

    /** Longest id. */
    public const MAX = 128;

    public string $value;

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(string $value)
    {
        $this->value = ExactText::check($value, self::MAX, 'tenant id');
    }

    /**
     * Byte-exact equality.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
