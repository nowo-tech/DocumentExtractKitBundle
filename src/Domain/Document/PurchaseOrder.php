<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;

use function array_map;
use function array_slice;
use function array_values;
use function is_array;

/**
 * A purchase order: its number, the buyer who orders and the supplier who delivers, the ordered lines with
 * quantities and prices, and the totals. Canonical document of the `purchase_order` type (0.2.1).
 */
final readonly class PurchaseOrder
{
    /** Most lines kept. */
    public const MAX_LINES = 500;

    /** @var list<OrderLine> */
    public array $lines;

    /**
     * @param list<OrderLine> $lines
     */
    public function __construct(
        public ?string $number = null,
        public ?string $issueDate = null,
        public ?string $deliveryDate = null,
        public ?string $currency = null,
        public Party $buyer = new Party(),
        public Party $supplier = new Party(),
        array $lines = [],
        public ?Decimal $subtotal = null,
        public ?Decimal $taxTotal = null,
        public ?Decimal $total = null,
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
            Coerce::date($data['issue_date'] ?? null),
            Coerce::date($data['delivery_date'] ?? null),
            Coerce::currency($data['currency'] ?? null),
            Party::fromArray($data['buyer'] ?? null),
            Party::fromArray($data['supplier'] ?? null),
            array_map(OrderLine::fromArray(...), $lines),
            Coerce::decimal($data['subtotal'] ?? null),
            Coerce::decimal($data['tax_total'] ?? null),
            Coerce::decimal($data['total'] ?? null),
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
            'issue_date'    => $this->issueDate,
            'delivery_date' => $this->deliveryDate,
            'currency'      => $this->currency,
            'buyer'         => $this->buyer->toArray(),
            'supplier'      => $this->supplier->toArray(),
            'lines'         => array_map(static fn (OrderLine $l): array => $l->toArray(), $this->lines),
            'subtotal'      => $this->subtotal?->format(2),
            'tax_total'     => $this->taxTotal?->format(2),
            'total'         => $this->total?->format(2),
        ];
    }
}
