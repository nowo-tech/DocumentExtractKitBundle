<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ApprovedDocument;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionReaderInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

/**
 * The default {@see ExtractionReaderInterface}: approved, not purged extractions of the tenant, hydrated by their
 * registered document type.
 */
final readonly class ExtractionReader implements ExtractionReaderInterface
{
    /**
     * Collaborators.
     */
    public function __construct(private ExtractionStoreInterface $store, private DocumentTypeRegistry $types)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function approved(TenantId $tenant, DocumentId $id): ?ApprovedDocument
    {
        $extraction = $this->store->findForTenant($tenant, $id);
        $type       = $extraction instanceof Extraction ? $this->types->get($extraction->documentType) : null;
        if (!$extraction instanceof Extraction || !$type instanceof DocumentTypeInterface || $extraction->status !== ExtractionStatus::Approved || $extraction->isDataPurged()
            || !$extraction->reviewedBy instanceof ActorId || !$extraction->reviewedAt instanceof DateTimeImmutable) {
            return null;
        }

        return new ApprovedDocument(
            $extraction->id,
            $extraction->tenant,
            $extraction->documentType,
            $extraction->version,
            $type->hydrate($extraction->payload),
            $extraction->payload,
            $extraction->subjects,
            $extraction->reviewedBy,
            $extraction->reviewedAt,
        );
    }
}
