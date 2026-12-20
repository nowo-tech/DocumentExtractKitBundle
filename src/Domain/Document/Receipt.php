<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;

use function array_map;
use function array_slice;
use function array_values;
use function in_array;
use function is_array;

/**
 * A till receipt or simplified invoice: merchant, date and time, lines, taxes, total and payment method. Canonical
 * document of the `receipt` type.
 */
final readonly class Receipt
{
    /** @var list<InvoiceLine> */
    public array $lines;

    /** @var list<TaxLine> */
    public array $taxes;

    /**
     * @param list<InvoiceLine> $lines
     * @param list<TaxLine> $taxes
     */
    public function __construct(
        public Party $merchant = new Party(),
        public ?string $number = null,
        public ?string $date = null,
        public ?string $currency = null,
        array $lines = [],
        array $taxes = [],
        public ?Decimal $taxTotal = null,
        public ?Decimal $total = null,
        public ?string $paymentMethod = null,
    ) {
        $this->lines = array_values($lines);
        $this->taxes = array_values($taxes);
    }

    /**
     * Reads an untrusted array.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $lines   = is_array($data['lines'] ?? null) ? array_slice(array_values($data['lines']), 0, Invoice::MAX_LINES) : [];
        $taxes   = is_array($data['taxes'] ?? null) ? array_slice(array_values($data['taxes']), 0, Invoice::MAX_TAXES) : [];
        $payment = $data['payment_method'] ?? null;

        return new self(
            Party::fromArray($data['merchant'] ?? null),
            Coerce::text($data['number'] ?? null, 64),
            Coerce::date($data['date'] ?? null),
            Coerce::currency($data['currency'] ?? null),
            array_map(InvoiceLine::fromArray(...), $lines),
            array_map(TaxLine::fromArray(...), $taxes),
            Coerce::decimal($data['tax_total'] ?? null),
            Coerce::decimal($data['total'] ?? null),
            in_array($payment, ['cash', 'card', 'transfer', 'other'], true) ? $payment : null,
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
            'merchant'       => $this->merchant->toArray(),
            'number'         => $this->number,
            'date'           => $this->date,
            'currency'       => $this->currency,
            'lines'          => array_map(static fn (InvoiceLine $l): array => $l->toArray(), $this->lines),
            'taxes'          => array_map(static fn (TaxLine $t): array => $t->toArray(), $this->taxes),
            'tax_total'      => $this->taxTotal?->format(2),
            'total'          => $this->total?->format(2),
            'payment_method' => $this->paymentMethod,
        ];
    }
}
