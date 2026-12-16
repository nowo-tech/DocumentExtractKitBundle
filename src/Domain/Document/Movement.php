<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;

use function is_array;

/**
 * One movement of a bank statement: booking date, value date, signed amount (negative = debit), description, the
 * bank's reference and the running balance when the statement gives it.
 */
final readonly class Movement
{
    /**
     * Movement values.
     */
    public function __construct(
        public ?string $date = null,
        public ?string $valueDate = null,
        public ?Decimal $amount = null,
        public ?string $description = null,
        public ?string $reference = null,
        public ?Decimal $balance = null,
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
            Coerce::date($data['date'] ?? null),
            Coerce::date($data['value_date'] ?? null),
            Coerce::decimal($data['amount'] ?? null),
            Coerce::text($data['description'] ?? null),
            Coerce::text($data['reference'] ?? null, 64),
            Coerce::decimal($data['balance'] ?? null),
        );
    }

    /**
     * Canonical form.
     *
     * @return array{date: string|null, value_date: string|null, amount: string|null, description: string|null, reference: string|null, balance: string|null}
     */
    public function toArray(): array
    {
        return [
            'date'        => $this->date,
            'value_date'  => $this->valueDate,
            'amount'      => $this->amount?->format(2),
            'description' => $this->description,
            'reference'   => $this->reference,
            'balance'     => $this->balance?->format(2),
        ];
    }
}
