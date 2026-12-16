<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;

/**
 * A party of a document (issuer, recipient, merchant, account holder): name, tax id (NIF / CIF / NIE / VAT number,
 * normalised) and IBAN, each optional. Personal data when the party is a person.
 */
final readonly class Party
{
    /**
     * @param string|null $taxId upper case, no separators
     * @param string|null $iban upper case, no spaces
     */
    public function __construct(public ?string $name = null, public ?string $taxId = null, public ?string $iban = null)
    {
    }

    /**
     * Reads an untrusted array (`name`, `tax_id`, `iban`); unreadable values become null.
     */
    public static function fromArray(mixed $data): self
    {
        if (!\is_array($data)) {
            return new self();
        }

        return new self(
            Coerce::text($data['name'] ?? null, 200),
            Coerce::identifier($data['tax_id'] ?? null, 20),
            Coerce::identifier($data['iban'] ?? null, 34),
        );
    }

    /**
     * Whether nothing is known.
     */
    public function isEmpty(): bool
    {
        return $this->name === null && $this->taxId === null && $this->iban === null;
    }

    /**
     * Canonical form.
     *
     * @return array{name: string|null, tax_id: string|null, iban: string|null}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'tax_id' => $this->taxId, 'iban' => $this->iban];
    }
}
