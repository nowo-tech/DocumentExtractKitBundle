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
 * An invoice or a credit note (`kind` = `invoice` | `credit_note`; a credit note may carry negative amounts or
 * positive amounts with the kind saying they subtract). Canonical document of the `invoice` type. `orderNumber` is the
 * purchase order the invoice refers to, when printed (0.2.1, three-way match).
 */
final readonly class Invoice
{
    /** Most lines kept. */
    public const MAX_LINES = 500;

    /** Most tax rows kept. */
    public const MAX_TAXES = 20;

    /** @var list<InvoiceLine> */
    public array $lines;

    /** @var list<TaxLine> */
    public array $taxes;

    /**
     * @param list<InvoiceLine> $lines
     * @param list<TaxLine> $taxes
     */
    public function __construct(
        public string $kind = 'invoice',
        public ?string $number = null,
        public ?string $issueDate = null,
        public ?string $dueDate = null,
        public ?string $currency = null,
        public Party $issuer = new Party(),
        public Party $recipient = new Party(),
        array $lines = [],
        array $taxes = [],
        public ?Decimal $subtotal = null,
        public ?Decimal $taxTotal = null,
        public ?Decimal $withholding = null,
        public ?Decimal $total = null,
        public ?string $correctedNumber = null,
        public ?string $orderNumber = null,
    ) {
        $this->lines = array_values($lines);
        $this->taxes = array_values($taxes);
    }

    /**
     * Whether it is a credit note.
     */
    public function isCreditNote(): bool
    {
        return $this->kind === 'credit_note';
    }

    /**
     * Reads an untrusted array.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $lines = is_array($data['lines'] ?? null) ? array_slice(array_values($data['lines']), 0, self::MAX_LINES) : [];
        $taxes = is_array($data['taxes'] ?? null) ? array_slice(array_values($data['taxes']), 0, self::MAX_TAXES) : [];

        return new self(
            ($data['kind'] ?? null) === 'credit_note' ? 'credit_note' : 'invoice',
            Coerce::text($data['number'] ?? null, 64),
            Coerce::date($data['issue_date'] ?? null),
            Coerce::date($data['due_date'] ?? null),
            Coerce::currency($data['currency'] ?? null),
            Party::fromArray($data['issuer'] ?? null),
            Party::fromArray($data['recipient'] ?? null),
            array_map(InvoiceLine::fromArray(...), $lines),
            array_map(TaxLine::fromArray(...), $taxes),
            Coerce::decimal($data['subtotal'] ?? null),
            Coerce::decimal($data['tax_total'] ?? null),
            Coerce::decimal($data['withholding'] ?? null),
            Coerce::decimal($data['total'] ?? null),
            Coerce::text($data['corrected_number'] ?? null, 64),
            Coerce::text($data['order_number'] ?? null, 64),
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
            'kind'             => $this->kind,
            'number'           => $this->number,
            'issue_date'       => $this->issueDate,
            'due_date'         => $this->dueDate,
            'currency'         => $this->currency,
            'issuer'           => $this->issuer->toArray(),
            'recipient'        => $this->recipient->toArray(),
            'lines'            => array_map(static fn (InvoiceLine $l): array => $l->toArray(), $this->lines),
            'taxes'            => array_map(static fn (TaxLine $t): array => $t->toArray(), $this->taxes),
            'subtotal'         => $this->subtotal?->format(2),
            'tax_total'        => $this->taxTotal?->format(2),
            'withholding'      => $this->withholding?->format(2),
            'total'            => $this->total?->format(2),
            'corrected_number' => $this->correctedNumber,
            'order_number'     => $this->orderNumber,
        ];
    }
}
