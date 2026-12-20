<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ThreeWayMatch;
use Nowo\DocumentExtractKitBundle\Domain\Port\ThreeWayMatchStoreInterface;

use function array_slice;

/**
 * In-memory {@see ThreeWayMatchStoreInterface}, tenant-scoped like the DBAL store.
 */
final class InMemoryThreeWayMatchStore implements ThreeWayMatchStoreInterface
{
    /** @var array<string, array{tenant: string, type: string, key: string}> document id => order key row */
    public array $keys = [];

    /** @var array<string, ThreeWayMatch> pair key => proposal */
    public array $matches = [];

    public function orderKeyOf(TenantId $tenant, DocumentId $id): ?string
    {
        $row = $this->keys[$id->value] ?? null;

        return $row !== null && $row['tenant'] === $tenant->value ? $row['key'] : null;
    }

    public function writeOrderKey(TenantId $tenant, DocumentId $id, string $documentType, ?string $key): void
    {
        unset($this->keys[$id->value]);
        if ($key !== null) {
            $this->keys[$id->value] = ['tenant' => $tenant->value, 'type' => $documentType, 'key' => $key];
        }
    }

    public function withOrderKey(TenantId $tenant, string $key, int $limit): array
    {
        $out = [];
        foreach ($this->keys as $id => $row) {
            if ($row['tenant'] === $tenant->value && $row['key'] === $key) {
                $out[] = new DocumentId($id);
            }
        }

        return array_slice($out, 0, $limit);
    }

    public function matchesOf(TenantId $tenant, DocumentId $id): array
    {
        $out = [];
        foreach ($this->matches as $match) {
            if ($match->tenant->equals($tenant) && ($match->extractionId->value === $id->value || $match->relatedId->value === $id->value)) {
                $out[] = $match;
            }
        }

        return $out;
    }

    public function find(TenantId $tenant, DocumentId $a, DocumentId $b): ?ThreeWayMatch
    {
        $match = $this->matches[ThreeWayMatch::keyOf($a, $b)] ?? null;

        return $match !== null && $match->tenant->equals($tenant) ? $match : null;
    }

    public function save(ThreeWayMatch $match): void
    {
        $this->matches[$match->key()] = $match;
    }

    public function delete(TenantId $tenant, DocumentId $a, DocumentId $b): void
    {
        if ($this->find($tenant, $a, $b) instanceof ThreeWayMatch) {
            unset($this->matches[ThreeWayMatch::keyOf($a, $b)]);
        }
    }
}
