<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Port\IdGeneratorInterface;
use Symfony\Component\Uid\Uuid;

use function sprintf;

/**
 * Predictable document ids (`00000000-0000-7000-8000-000000000001`, …) and real UUIDv7 event / usage ids.
 */
final class SequentialIdGenerator implements IdGeneratorInterface
{
    /** @var list<string> */
    public array $uuids = [];

    /**
     * @param int $next the ids handed out start after this one
     */
    public function __construct(private int $next = 0)
    {
    }

    /**
     * The n-th id this generator hands out (1-based).
     */
    public static function id(int $n): DocumentId
    {
        return new DocumentId(sprintf('00000000-0000-7000-8000-%012d', $n));
    }

    public function next(): DocumentId
    {
        return self::id(++$this->next);
    }

    public function uuid(): string
    {
        return $this->uuids[] = Uuid::v7()->toRfc4122();
    }
}
