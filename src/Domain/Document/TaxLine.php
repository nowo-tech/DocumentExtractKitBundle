<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;

use function is_array;

/**
 * One tax of a document: rate (percent), taxable base and tax amount.
 */
final readonly class TaxLine
{
    /**
     * Tax values.
     */
    public function __construct(public ?Decimal $rate = null, public ?Decimal $base = null, public ?Decimal $amount = null)
    {
    }

    /**
     * Reads an untrusted array.
     */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data)) {
            return new self();
        }

        return new self(Coerce::decimal($data['rate'] ?? null), Coerce::decimal($data['base'] ?? null), Coerce::decimal($data['amount'] ?? null));
    }

    /**
     * Canonical form.
     *
     * @return array{rate: string|null, base: string|null, amount: string|null}
     */
    public function toArray(): array
    {
        return ['rate' => $this->rate?->toString(), 'base' => $this->base?->format(2), 'amount' => $this->amount?->format(2)];
    }
}
