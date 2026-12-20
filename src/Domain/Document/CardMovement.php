<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;

use function is_array;

/**
 * One movement of a card statement: date, merchant, amount in the statement currency (charges positive, payments and
 * refunds negative) and, for a purchase in another currency, the original amount and its currency.
 */
final readonly class CardMovement
{
    /**
     * @param string|null $currency ISO 4217 code of the original amount
     */
    public function __construct(
        public ?string $date = null,
        public ?string $merchant = null,
        public ?Decimal $amount = null,
        public ?string $currency = null,
        public ?Decimal $originalAmount = null,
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
            Coerce::text($data['merchant'] ?? null, 200),
            Coerce::decimal($data['amount'] ?? null),
            Coerce::currency($data['currency'] ?? null),
            Coerce::decimal($data['original_amount'] ?? null),
        );
    }

    /**
     * Canonical form.
     *
     * @return array{date: string|null, merchant: string|null, amount: string|null, currency: string|null, original_amount: string|null}
     */
    public function toArray(): array
    {
        return [
            'date'            => $this->date,
            'merchant'        => $this->merchant,
            'amount'          => $this->amount?->format(2),
            'currency'        => $this->currency,
            'original_amount' => $this->originalAmount?->format(2),
        ];
    }
}
