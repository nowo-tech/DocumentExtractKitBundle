<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;

use function array_map;
use function array_slice;
use function array_values;
use function is_array;
use function is_int;
use function is_string;
use function preg_replace;
use function strlen;
use function substr;

/**
 * A payment card statement: issuer, last four digits of the card (the full card number is never kept), holder,
 * currency, period, previous and new balance, amount due, payment due date and the movements. Canonical document of
 * the `card_statement` type.
 */
final readonly class CardStatement
{
    /** Most movements kept. */
    public const MAX_MOVEMENTS = 5000;

    /** @var list<CardMovement> */
    public array $movements;

    /**
     * @param string|null $cardLastFour exactly four digits
     * @param list<CardMovement> $movements
     */
    public function __construct(
        public ?string $issuer = null,
        public ?string $cardLastFour = null,
        public ?string $holderName = null,
        public ?string $currency = null,
        public ?string $periodStart = null,
        public ?string $periodEnd = null,
        public ?Decimal $previousBalance = null,
        public ?Decimal $newBalance = null,
        public ?Decimal $amountDue = null,
        public ?string $paymentDueDate = null,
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
            Coerce::text($data['issuer'] ?? null, 120),
            self::lastFour($data['card_last_four'] ?? null),
            Coerce::text($data['holder_name'] ?? null, 200),
            Coerce::currency($data['currency'] ?? null),
            Coerce::date($data['period_start'] ?? null),
            Coerce::date($data['period_end'] ?? null),
            Coerce::decimal($data['previous_balance'] ?? null),
            Coerce::decimal($data['new_balance'] ?? null),
            Coerce::decimal($data['amount_due'] ?? null),
            Coerce::date($data['payment_due_date'] ?? null),
            array_map(CardMovement::fromArray(...), $movements),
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
            'issuer'           => $this->issuer,
            'card_last_four'   => $this->cardLastFour,
            'holder_name'      => $this->holderName,
            'currency'         => $this->currency,
            'period_start'     => $this->periodStart,
            'period_end'       => $this->periodEnd,
            'previous_balance' => $this->previousBalance?->format(2),
            'new_balance'      => $this->newBalance?->format(2),
            'amount_due'       => $this->amountDue?->format(2),
            'payment_due_date' => $this->paymentDueDate,
            'movements'        => array_map(static fn (CardMovement $m): array => $m->toArray(), $this->movements),
        ];
    }

    /**
     * The last four digits of whatever digits the value holds (a masked or full card number), or null when it holds
     * fewer than four.
     */
    private static function lastFour(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $digits = (string) preg_replace('/\D+/', '', (string) $value);

        return strlen($digits) < 4 ? null : substr($digits, -4);
    }
}
