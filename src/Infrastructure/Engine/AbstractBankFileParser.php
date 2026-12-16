<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

use function in_array;

/**
 * Base of the deterministic bank-file parsers: always available, local, read `bank_statement` documents of a text or
 * XML media type whose content the parser recognises.
 */
abstract class AbstractBankFileParser implements DocumentExtractorInterface
{
    /**
     * {@inheritDoc}
     */
    public function kind(): EngineKind
    {
        return EngineKind::Parser;
    }

    /**
     * {@inheritDoc}
     */
    public function isAvailable(): bool
    {
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function region(): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function retention(): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function supports(ExtractionInput $input, DocumentTypeInterface $type): bool
    {
        return $type->name() === BankStatementType::NAME
            && in_array($input->mediaType, ['text/plain', 'text/csv', 'application/xml'], true)
            && $this->recognises($input->bytes);
    }

    /**
     * Whether the content looks like this format (cheap sniffing of the first bytes).
     */
    abstract protected function recognises(string $bytes): bool;
}
