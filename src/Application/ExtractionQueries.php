<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\ListCursor;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use RuntimeException;

use function array_filter;
use function array_values;

/**
 * Read side of the pages: tenant-scoped lists, one extraction, its source stream and its document type.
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
        $page = max(1, $page);

        return [
            $this->store->search($tenant, $statuses, $documentType, $subject, ($page - 1) * $perPage, $perPage),
            $this->store->count($tenant, $statuses, $documentType, $subject),
        ];
    }

    /**
     * Up to `$limit` extractions of the tenant after a keyset position, newest first (the REST API list).
     *
     * @param list<ExtractionStatus> $statuses
     *
     * @return list<Extraction>
     */
    public function after(TenantId $tenant, array $statuses, ?string $documentType, ?DateTimeImmutable $from, ?DateTimeImmutable $to, int $limit, ?ListCursor $after): array
    {
        return $this->store->searchAfter($tenant, $statuses, $documentType, $from, $to, $limit, $after);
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
     * An extraction of the tenant, or null.
     */
    public function find(TenantId $tenant, DocumentId $id): ?Extraction
    {
        return $this->store->findForTenant($tenant, $id);
    }

    /**
     * The other documents read from the same file as `$extraction` (a split file's siblings, in part order, metadata
     * only); empty when the file was read as one document.
     *
     * @return list<Extraction>
     */
    public function siblings(Extraction $extraction): array
    {
        if (!$extraction->splitGroup instanceof DocumentId) {
            return [];
        }

        return array_values(array_filter($this->store->splitGroup($extraction->tenant, $extraction->splitGroup), static fn (Extraction $e): bool => $e->id->value !== $extraction->id->value));
    }

    /**
     * A readable stream of the source file of an extraction (not after retention purged it); the caller closes it.
     *
     * @throws ExtractionNotFoundException
     *
     * @return resource
     */
    public function source(Extraction $extraction)
    {
        if ($extraction->isSourcePurged()) {
            throw new ExtractionNotFoundException();
        }
        try {
            return $this->sources->read($extraction->tenant, $extraction->source->reference);
        } catch (RuntimeException) {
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
