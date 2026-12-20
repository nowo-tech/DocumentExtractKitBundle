<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ThreeWayMatch;

/**
 * Persistence of the three-way match (0.2.1): the order key of each invoice, purchase order and delivery note (a hash
 * of the purchase order number it carries, to find the documents of one order) and the proposals between them. Every
 * read is scoped to the tenant. Writes run inside the caller's write unit. The default implementation is the DBAL
 * store; the extraction store removes the rows of an extraction it deletes or whose data it purges.
 */
interface ThreeWayMatchStoreInterface
{
    /**
     * The order key stored for an extraction, or null.
     */
    public function orderKeyOf(TenantId $tenant, DocumentId $id): ?string;

    /**
     * Stores the order key of an extraction (null removes it).
     */
    public function writeOrderKey(TenantId $tenant, DocumentId $id, string $documentType, ?string $key): void;

    /**
     * The extractions of the tenant with that order key, oldest id first, at most `$limit`.
     *
     * @return list<DocumentId>
     */
    public function withOrderKey(TenantId $tenant, string $key, int $limit): array;

    /**
     * Every proposal of the tenant that involves the extraction.
     *
     * @return list<ThreeWayMatch>
     */
    public function matchesOf(TenantId $tenant, DocumentId $id): array;

    /**
     * The proposal of two extractions of the tenant (either order), or null.
     */
    public function find(TenantId $tenant, DocumentId $a, DocumentId $b): ?ThreeWayMatch;

    /**
     * Inserts or replaces a proposal. Two write units saving the same pair at once must both succeed (an upsert: the
     * later one wins), never fail on the key.
     */
    public function save(ThreeWayMatch $match): void;

    /**
     * Removes the proposal of two extractions of the tenant (either order).
     */
    public function delete(TenantId $tenant, DocumentId $a, DocumentId $b): void;
}
