<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use InvalidArgumentException;

use function preg_match;

/**
 * A host record an extraction is attached to (a company, a contact, a deal, an expense report…): a type
 * (`[a-z][a-z0-9_.]{0,63}`) and an id (1–128 printable ASCII bytes, exact). The bundle stores and carries it; it never
 * reads or creates the record.
 */
final readonly class SubjectRef
{
    /** Longest id. */
    public const MAX_ID = 128;

    public string $id;

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(public string $type, string $id)
    {
        if (preg_match('/\A[a-z][a-z0-9_.]{0,63}\z/D', $type) !== 1) {
            throw new InvalidArgumentException('Invalid subject type.');
        }
        $this->id = ExactText::check($id, self::MAX_ID, 'subject id');
    }

    /**
     * Both parts, or null when either is null; invalid values throw.
     *
     * @throws InvalidArgumentException
     */
    public static function fromNullable(?string $type, ?string $id): ?self
    {
        if ($type === null && $id === null) {
            return null;
        }
        if ($type === null || $id === null) {
            throw new InvalidArgumentException('A subject needs both a type and an id.');
        }

        return new self($type, $id);
    }

    /**
     * `['type' => …, 'id' => …]`.
     *
     * @return array{type: string, id: string}
     */
    public function toArray(): array
    {
        return ['type' => $this->type, 'id' => $this->id];
    }
}
