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
 * A bank account statement: account (IBAN), holder, currency, period, opening and closing balances and the movements.
 * Canonical document of the `bank_statement` type.
 */
final readonly class BankStatement
{
    /** Most movements kept. */
    public const MAX_MOVEMENTS = 5000;

    /** @var list<Movement> */
    public array $movements;

    /**
     * @param list<Movement> $movements
     */
    public function __construct(
        public Party $account = new Party(),
        public ?string $bank = null,
        public ?string $currency = null,
        public ?string $periodStart = null,
        public ?string $periodEnd = null,
        public ?Decimal $openingBalance = null,
        public ?Decimal $closingBalance = null,
        array $movements = [],
    ) {
        $this->movements = array_values($movements);
    }

    /**
     * Reads an untrusted array.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $movements = is_array($data['movements'] ?? null) ? array_slice(array_values($data['movements']), 0, self::MAX_MOVEMENTS) : [];

        return new self(
            Party::fromArray($data['account'] ?? null),
            Coerce::text($data['bank'] ?? null, 120),
            Coerce::currency($data['currency'] ?? null),
            Coerce::date($data['period_start'] ?? null),
            Coerce::date($data['period_end'] ?? null),
            Coerce::decimal($data['opening_balance'] ?? null),
            Coerce::decimal($data['closing_balance'] ?? null),
            array_map(Movement::fromArray(...), $movements),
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
            'account'         => $this->account->toArray(),
            'bank'            => $this->bank,
            'currency'        => $this->currency,
            'period_start'    => $this->periodStart,
            'period_end'      => $this->periodEnd,
            'opening_balance' => $this->openingBalance?->format(2),
            'closing_balance' => $this->closingBalance?->format(2),
            'movements'       => array_map(static fn (Movement $m): array => $m->toArray(), $this->movements),
        ];
    }
}
