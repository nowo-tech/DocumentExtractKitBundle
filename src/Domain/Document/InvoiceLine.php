<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;

use function is_array;

/**
 * One line of an invoice or receipt: description, quantity, unit price, tax rate (percent) and the line amount before
 * tax. Any of them may be missing.
 */
final readonly class InvoiceLine
{
    /**
     * Line values.
     */
    public function __construct(
        public ?string $description = null,
        public ?Decimal $quantity = null,
        public ?Decimal $unitPrice = null,
        public ?Decimal $taxRate = null,
        public ?Decimal $amount = null,
    ) {
    }

    /**
     * Reads an untrusted array.
     */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data)) {
            return new self();
        }

        return new self(
            Coerce::text($data['description'] ?? null),
            Coerce::decimal($data['quantity'] ?? null),
            Coerce::decimal($data['unit_price'] ?? null),
            Coerce::decimal($data['tax_rate'] ?? null),
            Coerce::decimal($data['amount'] ?? null),
        );
    }

    /**
     * Canonical form (decimals as strings).
     *
     * @return array{description: string|null, quantity: string|null, unit_price: string|null, tax_rate: string|null, amount: string|null}
     */
    public function toArray(): array
    {
        return [
            'description' => $this->description,
            'quantity'    => $this->quantity?->toString(),
            'unit_price'  => $this->unitPrice?->toString(),
            'tax_rate'    => $this->taxRate?->toString(),
            'amount'      => $this->amount?->format(2),
        ];
    }
}
