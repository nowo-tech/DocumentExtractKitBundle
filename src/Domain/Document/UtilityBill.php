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
 * A utility bill (electricity, gas, water, telecom): supplier, customer (account holder; its IBAN is the direct-debit
 * account), number, dates, supply address and supply point, billing period, consumption, taxes and totals. Canonical
 * document of the `utility_bill` type.
 */
final readonly class UtilityBill
{
    /** @var list<TaxLine> */
    public array $taxes;

    /**
     * @param string|null $supplyPointId upper case, no spaces (CUPS or a meter / contract id)
     * @param list<TaxLine> $taxes
     */
    public function __construct(
        public Party $supplier = new Party(),
        public Party $customer = new Party(),
        public ?string $number = null,
        public ?string $issueDate = null,
        public ?string $dueDate = null,
        public ?string $currency = null,
        public ?string $supplyAddress = null,
        public ?string $supplyPointId = null,
        public ?string $periodStart = null,
        public ?string $periodEnd = null,
        public ?Decimal $consumptionValue = null,
        public ?string $consumptionUnit = null,
        public ?Decimal $subtotal = null,
        array $taxes = [],
        public ?Decimal $taxTotal = null,
        public ?Decimal $total = null,
    ) {
        $this->taxes = array_values($taxes);
    }

    /**
     * Reads an untrusted array.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $taxes       = is_array($data['taxes'] ?? null) ? array_slice(array_values($data['taxes']), 0, Invoice::MAX_TAXES) : [];
        $consumption = is_array($data['consumption'] ?? null) ? $data['consumption'] : [];

        return new self(
            Party::fromArray($data['supplier'] ?? null),
            Party::fromArray($data['customer'] ?? null),
            Coerce::text($data['number'] ?? null, 64),
            Coerce::date($data['issue_date'] ?? null),
            Coerce::date($data['due_date'] ?? null),
            Coerce::currency($data['currency'] ?? null),
            Coerce::text($data['supply_address'] ?? null, 300),
            Coerce::identifier($data['supply_point_id'] ?? null, 26),
            Coerce::date($data['period_start'] ?? null),
            Coerce::date($data['period_end'] ?? null),
            Coerce::decimal($consumption['value'] ?? null),
            Coerce::text($consumption['unit'] ?? null, 16),
            Coerce::decimal($data['subtotal'] ?? null),
            array_map(TaxLine::fromArray(...), $taxes),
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
            'supplier'        => $this->supplier->toArray(),
            'customer'        => $this->customer->toArray(),
            'number'          => $this->number,
            'issue_date'      => $this->issueDate,
            'due_date'        => $this->dueDate,
            'currency'        => $this->currency,
            'supply_address'  => $this->supplyAddress,
            'supply_point_id' => $this->supplyPointId,
            'period_start'    => $this->periodStart,
            'period_end'      => $this->periodEnd,
            'consumption'     => ['value' => $this->consumptionValue?->toString(), 'unit' => $this->consumptionUnit],
            'subtotal'        => $this->subtotal?->format(2),
            'taxes'           => array_map(static fn (TaxLine $t): array => $t->toArray(), $this->taxes),
            'tax_total'       => $this->taxTotal?->format(2),
            'total'           => $this->total?->format(2),
        ];
    }
}
