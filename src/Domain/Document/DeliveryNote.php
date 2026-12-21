<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;

use function array_map;
use function array_slice;
use function array_values;
use function is_array;

/**
 * A delivery note: its number, the number of the purchase order it delivers, the delivery date, the supplier who
 * delivers and the customer who receives, and the delivered lines with quantities (no prices). Canonical document of
 * the `delivery_note` type (0.2.1).
 */
final readonly class DeliveryNote
{
    /** Most lines kept. */
    public const MAX_LINES = 500;

    /** @var list<DeliveryLine> */
    public array $lines;

    /**
     * @param list<DeliveryLine> $lines
     */
    public function __construct(
        public ?string $number = null,
        public ?string $orderNumber = null,
        public ?string $deliveryDate = null,
        public Party $supplier = new Party(),
        public Party $customer = new Party(),
        array $lines = [],
    ) {
        $this->lines = array_values($lines);
    }

    /**
     * Reads an untrusted array.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $lines = is_array($data['lines'] ?? null) ? array_slice(array_values($data['lines']), 0, self::MAX_LINES) : [];

        return new self(
            Coerce::text($data['number'] ?? null, 64),
            Coerce::text($data['order_number'] ?? null, 64),
            Coerce::date($data['delivery_date'] ?? null),
            Party::fromArray($data['supplier'] ?? null),
            Party::fromArray($data['customer'] ?? null),
            array_map(DeliveryLine::fromArray(...), $lines),
        );
    }

    /**
     * Canonical form.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'number'        => $this->number,
            'order_number'  => $this->orderNumber,
            'delivery_date' => $this->deliveryDate,
            'supplier'      => $this->supplier->toArray(),
            'customer'      => $this->customer->toArray(),
            'lines'         => array_map(static fn (DeliveryLine $l): array => $l->toArray(), $this->lines),
        ];
    }
}
