<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use SensitiveParameter;
use UnexpectedValueException;

use function hash_hmac;
use function preg_match;
use function strlen;

/**
 * Keyed search keys of party identifiers (tax id, IBAN, e-mail) for data-subject requests:
 * `HMAC-SHA256(secret, "document-extract/party-key/v1" ‖ 0x00 ‖ tenant ‖ 0x00 ‖ normalised value)`, hex. Without the
 * secret a table reader cannot test guesses (tax ids and e-mails are small, structured spaces), and keys of the same
 * person differ between tenants.
 *
 * Off when no secret is configured (no keys are written, party search is refused). The secret is env-only (at least
 * 32 bytes); `keyId` is stored with every key so a rotation can tell old rows apart, and `previous` secrets (key id =>
 * secret) keep old keys searchable until the documents are processed again or erased.
 */
final readonly class PartyKeys
{
    /** Shortest accepted secret, in bytes. */
    public const MIN_SECRET = 32;

    /** Domain separation label. */
    private const LABEL = 'document-extract/party-key/v1';

    /**
     * @param array<string, string> $previous key id => secret of earlier keys, searched but never written
     */
    public function __construct(
        #[SensitiveParameter]
        private ?string $secret = null,
        private string $keyId = 'k1',
        #[SensitiveParameter]
        private array $previous = [],
    ) {
    }

    /**
     * Whether party keys are written and searchable.
     */
    public function enabled(): bool
    {
        return $this->secret !== null && $this->secret !== '';
    }

    /**
     * The id of the key new rows are written with.
     */
    public function keyId(): string
    {
        return $this->keyId;
    }

    /**
     * The search keys of a party, for the current key (empty when disabled).
     *
     * @throws UnexpectedValueException when the configured secret is unusable
     *
     * @return list<string>
     */
    public function ofParty(TenantId $tenant, Party $party): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $keys = [];
        foreach ($party->searchValues() as $value) {
            $keys[] = $this->hash($this->current(), $tenant, $value);
        }

        return $keys;
    }

    /**
     * The keys to look for when an operator types a tax id, IBAN or e-mail (current and previous secrets).
     *
     * @throws UnexpectedValueException when party keys are off or a secret is unusable
     *
     * @return list<string>
     */
    public function lookup(TenantId $tenant, string $value): array
    {
        if (!$this->enabled()) {
            throw new UnexpectedValueException('Party keys are off: configure party_keys.secret.');
        }
        $value = Party::normalise($value);
        $keys  = [$this->hash($this->current(), $tenant, $value)];
        foreach ($this->previous as $secret) {
            $keys[] = $this->hash(self::checked($secret), $tenant, $value);
        }

        return $keys;
    }

    /**
     * The current secret, checked.
     */
    private function current(): string
    {
        return self::checked((string) $this->secret);
    }

    /**
     * Fails closed on a secret too short to key the hash, or a key id that is not a short token.
     */
    private static function checked(#[SensitiveParameter] string $secret): string
    {
        if (strlen($secret) < self::MIN_SECRET) {
            throw new UnexpectedValueException('The party key secret must be at least ' . self::MIN_SECRET . ' bytes.');
        }

        return $secret;
    }

    /**
     * One keyed hash.
     */
    private function hash(#[SensitiveParameter] string $secret, TenantId $tenant, string $value): string
    {
        if (preg_match('/\A[A-Za-z0-9_.-]{1,16}\z/D', $this->keyId) !== 1) {
            throw new UnexpectedValueException('The party key id must be 1..16 characters of [A-Za-z0-9_.-].');
        }

        return hash_hmac('sha256', self::LABEL . "\0" . $tenant->value . "\0" . $value, $secret);
    }
}
