<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Extraction;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

/**
 * Defaults for engines: available, no region or retention (local), not metered by the host, an estimate of the pages
 * only. Host engines may extend it and override what differs.
 */
abstract class AbstractDocumentExtractor implements DocumentExtractorInterface
{
    /**
     * {@inheritDoc}
     */
    public function isAvailable(TenantId $tenant): bool
    {
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function region(TenantId $tenant): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function retention(TenantId $tenant): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function meteredByHost(): bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function model(TenantId $tenant): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function estimate(ExtractionInput $input, DocumentTypeInterface $type): EngineUsage
    {
        return new EngineUsage($this->kind() === EngineKind::Remote ? $input->pages : 0);
    }
}
