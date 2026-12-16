<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use InvalidArgumentException;

use function mb_strlen;
use function preg_match;

/**
 * The host record a document party (issuer, recipient, merchant, account holder) was matched to by
 * {@see \Nowo\DocumentExtractKitBundle\Domain\Port\PartyResolverInterface}: the subject, a confidence between 0 and 1
 * and the label the review page shows ("matched to …", written by the host). A match is only a suggestion: nothing is
 * created or linked by the bundle.
 */
final readonly class PartyMatch
{
    /** Longest label. */
    public const MAX_LABEL = 200;

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(public SubjectRef $subject, public float $confidence, public string $label)
    {
        if ($confidence < 0.0 || $confidence > 1.0) {
            throw new InvalidArgumentException('A match confidence is between 0 and 1.');
        }
        if ($label === '' || mb_strlen($label) > self::MAX_LABEL || preg_match('/[\p{Cc}]/u', $label) === 1) {
            throw new InvalidArgumentException('Invalid match label.');
        }
    }

    /**
     * The stored form.
     *
     * @return array{subject_type: string, subject_id: string, confidence: float, label: string}
     */
    public function toArray(): array
    {
        return ['subject_type' => $this->subject->type, 'subject_id' => $this->subject->id, 'confidence' => $this->confidence, 'label' => $this->label];
    }

    /**
     * The match of a stored form, or null when it is malformed.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        try {
            $type       = $data['subject_type'] ?? null;
            $id         = $data['subject_id'] ?? null;
            $confidence = $data['confidence'] ?? null;
            $label      = $data['label'] ?? null;
            if (!\is_string($type) || !\is_string($id) || !(\is_float($confidence) || \is_int($confidence)) || !\is_string($label)) {
                return null;
            }

            return new self(new SubjectRef($type, $id), (float) $confidence, $label);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
