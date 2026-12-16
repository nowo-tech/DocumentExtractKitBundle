<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;

use function filter_var;
use function is_array;
use function is_string;
use function mb_strtolower;
use function preg_match;
use function strlen;
use function strtoupper;
use function trim;

use const FILTER_VALIDATE_EMAIL;

/**
 * A party of a document (issuer, recipient, merchant, account holder).
 */
final readonly class Party
{
    /**
     * @param string|null $taxId upper case, no separators
     * @param string|null $iban upper case, no spaces
     * @param string|null $email lower case
     * @param string|null $country ISO 3166-1 alpha-2, upper case
     */
    public function __construct(
        public ?string $name = null,
        public ?string $taxId = null,
        public ?string $iban = null,
        public ?string $email = null,
        public ?string $country = null,
    ) {
    }

    /**
     * Reads an untrusted array (`name`, `tax_id`, `iban`, `email`, `country`); unreadable values become null.
     */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data)) {
            return new self();
        }

        return new self(
            Coerce::text($data['name'] ?? null, 200),
            Coerce::identifier($data['tax_id'] ?? null, 20),
            Coerce::identifier($data['iban'] ?? null, 34),
            self::email($data['email'] ?? null),
            self::country($data['country'] ?? null),
        );
    }

    /**
     * Whether nothing is known.
     */
    public function isEmpty(): bool
    {
        return $this->name === null && $this->taxId === null && $this->iban === null && $this->email === null;
    }

    /**
     * Canonical form.
     *
     * @return array{name: string|null, tax_id: string|null, iban: string|null, email: string|null, country: string|null}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'tax_id' => $this->taxId, 'iban' => $this->iban, 'email' => $this->email, 'country' => $this->country];
    }

    /**
     * The normalised tax id, IBAN and e-mail of the party (inputs of its keyed search keys, see {@see PartyKeys};
     * never stored in clear outside the payload).
     *
     * @return list<string>
     */
    public function searchValues(): array
    {
        $values = [];
        foreach ([$this->taxId, $this->iban, $this->email] as $value) {
            if ($value !== null) {
                $values[] = self::normalise($value);
            }
        }

        return $values;
    }

    /**
     * A tax id, IBAN or e-mail as typed by an operator, normalised: lower-case e-mail, else upper-case alphanumerics.
     */
    public static function normalise(string $value): string
    {
        $value = trim($value);

        return preg_match('/@/', $value) === 1 ? mb_strtolower($value) : strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
    }

    /**
     * A lower-case e-mail address, or null.
     */
    private static function email(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = mb_strtolower(trim($value));

        return $value !== '' && strlen($value) <= 254 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? $value : null;
    }

    /**
     * An upper-case ISO 3166-1 alpha-2 code, or null.
     */
    private static function country(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = strtoupper(trim($value));

        return preg_match('/\A[A-Z]{2}\z/D', $value) === 1 ? $value : null;
    }
}
