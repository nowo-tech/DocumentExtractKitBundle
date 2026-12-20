<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;

use function is_array;

/**
 * One line of a delivery note: the item code and description, the quantity delivered and its unit as printed. A
 * delivery note carries no prices.
 */
final readonly class DeliveryLine
{
    /**
     * Line values.
     */
    public function __construct(
        public ?string $code = null,
        public ?string $description = null,
        public ?Decimal $quantity = null,
        public ?string $unit = null,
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
            Coerce::text($data['code'] ?? null, 64),
            Coerce::text($data['description'] ?? null),
            Coerce::decimal($data['quantity'] ?? null),
            Coerce::text($data['unit'] ?? null, 16),
        );
    }

    /**
     * Canonical form (decimals as strings).
     *
     * @return array{code: string|null, description: string|null, quantity: string|null, unit: string|null}
     */
    public function toArray(): array
    {
        return [
            'code'        => $this->code,
            'description' => $this->description,
            'quantity'    => $this->quantity?->toString(),
            'unit'        => $this->unit,
        ];
    }
}
