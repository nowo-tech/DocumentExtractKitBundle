<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Port\IdGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * UUID version 7 ids (time-ordered).
 */
final readonly class UuidV7IdGenerator implements IdGeneratorInterface
{
    /**
     * {@inheritDoc}
     */
    public function next(): DocumentId
    {
        return new DocumentId(Uuid::v7()->toRfc4122());
    }

    /**
     * {@inheritDoc}
     */
    public function uuid(): string
    {
        return Uuid::v7()->toRfc4122();
    }
}
