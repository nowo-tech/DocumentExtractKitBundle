<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

/**
 * Read side for pages and hosts: tenant-scoped lists, one extraction, its source bytes and its document type.
 */
final readonly class ExtractionQueries
{
    /**
     * Collaborators.
     */
    public function __construct(
        private ExtractionStoreInterface $store,
        private SourceFileStoreInterface $sources,
        private DocumentTypeRegistry $types,
    ) {
    }

    /**
     * A page of the tenant's extractions and the total.
     *
     * @param list<ExtractionStatus> $statuses
     *
     * @return array{list<Extraction>, int}
     */
    public function page(TenantId $tenant, array $statuses, ?string $documentType, ?SubjectRef $subject, int $page, int $perPage): array
    {
        $page = \max(1, $page);

        return [
            $this->store->search($tenant, $statuses, $documentType, $subject, ($page - 1) * $perPage, $perPage),
            $this->store->count($tenant, $statuses, $documentType, $subject),
        ];
    }

    /**
     * One extraction of the tenant.
     *
     * @throws ExtractionNotFoundException
     */
    public function get(TenantId $tenant, DocumentId $id): Extraction
    {
        return $this->store->findForTenant($tenant, $id) ?? throw new ExtractionNotFoundException();
    }

    /**
     * The source bytes of an extraction of the tenant (not after retention purged them).
     *
     * @throws ExtractionNotFoundException
     */
    public function source(Extraction $extraction): string
    {
        if ($extraction->isSourcePurged()) {
            throw new ExtractionNotFoundException();
        }
        try {
            return $this->sources->read($extraction->source->reference);
        } catch (\RuntimeException $e) {
            throw new ExtractionNotFoundException();
        }
    }

    /**
     * The document type of an extraction, or null when it is no longer registered.
     */
    public function type(string $name): ?DocumentTypeInterface
    {
        return $this->types->get($name);
    }

    /**
     * Registered type names.
     *
     * @return list<string>
     */
    public function typeNames(): array
    {
        return $this->types->names();
    }
}
