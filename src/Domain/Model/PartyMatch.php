<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use InvalidArgumentException;

use function is_float;
use function is_int;
use function is_string;
use function preg_match;
use function round;

/**
 * A candidate host record for a document party, as suggested by the host's party resolver: the record, a confidence
 * 0..1 (3 decimals) and why it matched. No label is stored: the review page asks the host for the label at view time
 * (and hides records the viewer may not see), so a renamed or erased record never lingers in the extraction.
 */
final readonly class PartyMatch
{
    /** The tax id is the same (normalised). */
    public const TAX_ID_EXACT = 'tax_id_exact';

    /** The IBAN is the same. */
    public const IBAN_EXACT = 'iban_exact';

    /** The e-mail address is the same. */
    public const EMAIL_EXACT = 'email_exact';

    /** The name is similar. */
    public const NAME_SIMILAR = 'name_similar';

    /** Most candidates kept per party. */
    public const MAX_PER_PARTY = 5;

    /** Rounded confidence. */
    public float $confidence;

    /**
     * @param string $reason a constant of this class or a host code, `[a-z][a-z0-9_]{0,31}`
     *
     * @throws InvalidArgumentException
     */
    public function __construct(public SubjectRef $subject, float $confidence, public string $reason)
    {
        if ($confidence < 0.0 || $confidence > 1.0) {
            throw new InvalidArgumentException('A match confidence is between 0 and 1.');
        }
        if (preg_match('/\A[a-z][a-z0-9_]{0,31}\z/D', $reason) !== 1) {
            throw new InvalidArgumentException('Invalid match reason.');
        }
        $this->confidence = round($confidence, 3);
    }

    /**
     * The stored form.
     *
     * @return array{subject_type: string, subject_id: string, confidence: float, reason: string}
     */
    public function toArray(): array
    {
        return ['subject_type' => $this->subject->type, 'subject_id' => $this->subject->id, 'confidence' => $this->confidence, 'reason' => $this->reason];
    }

    /**
     * The match of a stored form, or null when it is malformed.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $type       = $data['subject_type'] ?? null;
        $id         = $data['subject_id'] ?? null;
        $confidence = $data['confidence'] ?? null;
        $reason     = $data['reason'] ?? null;
        if (!is_string($type) || !is_string($id) || !is_float($confidence) && !is_int($confidence) || !is_string($reason)) {
            return null;
        }
        try {
            return new self(new SubjectRef($type, $id), (float) $confidence, $reason);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
