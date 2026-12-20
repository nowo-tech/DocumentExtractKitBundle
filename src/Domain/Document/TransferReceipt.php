<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;

use function in_array;
use function is_array;

/**
 * A credit transfer receipt: ordering party, beneficiary (with its BIC), amount, currency, execution date, remittance
 * information, end-to-end id and scheme. Canonical document of the `transfer_receipt` type.
 */
final readonly class TransferReceipt
{
    /** Schemes of a transfer. */
    public const SCHEMES = ['sepa_ct', 'sepa_inst', 'other'];

    /**
     * @param string|null $beneficiaryBic upper case, no spaces
     * @param string|null $scheme one of {@see self::SCHEMES}
     */
    public function __construct(
        public Party $orderingParty = new Party(),
        public Party $beneficiary = new Party(),
        public ?string $beneficiaryBic = null,
        public ?Decimal $amount = null,
        public ?string $currency = null,
        public ?string $executionDate = null,
        public ?string $remittanceInfo = null,
        public ?string $endToEndId = null,
        public ?string $scheme = null,
    ) {
    }

    /**
     * Reads an untrusted array; the BIC is read from the `bic` key of `beneficiary`.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $beneficiary = $data['beneficiary'] ?? null;
        $scheme      = $data['scheme'] ?? null;

        return new self(
            Party::fromArray($data['ordering_party'] ?? null),
            Party::fromArray($beneficiary),
            Coerce::identifier(is_array($beneficiary) ? ($beneficiary['bic'] ?? null) : null, 11),
            Coerce::decimal($data['amount'] ?? null),
            Coerce::currency($data['currency'] ?? null),
            Coerce::date($data['execution_date'] ?? null),
            Coerce::text($data['remittance_info'] ?? null, 140),
            Coerce::text($data['end_to_end_id'] ?? null, 35),
            in_array($scheme, self::SCHEMES, true) ? $scheme : null,
        );
    }

    /**
     * Canonical form; the BIC is written into the `beneficiary` object.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'ordering_party'  => $this->orderingParty->toArray(),
            'beneficiary'     => [...$this->beneficiary->toArray(), 'bic' => $this->beneficiaryBic],
            'amount'          => $this->amount?->format(2),
            'currency'        => $this->currency,
            'execution_date'  => $this->executionDate,
            'remittance_info' => $this->remittanceInfo,
            'end_to_end_id'   => $this->endToEndId,
            'scheme'          => $this->scheme,
        ];
    }
}
