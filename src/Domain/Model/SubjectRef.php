<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use InvalidArgumentException;

use function is_array;
use function is_string;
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

    /**
     * Whether both name the same host record.
     */
    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->id === $other->id;
    }

    /**
     * The list without repeated subjects, in first-seen order.
     *
     * @param iterable<self> $subjects
     *
     * @return list<self>
     */
    public static function unique(iterable $subjects): array
    {
        $out = [];
        foreach ($subjects as $subject) {
            $out[$subject->type . "\0" . $subject->id] = $subject;
        }

        return array_values($out);
    }

    /**
     * The subjects of a stored list of `['type' => …, 'id' => …]` (malformed entries are skipped).
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<self>
     */
    public static function listFromArray(array $data): array
    {
        $out = [];
        foreach ($data as $item) {
            if (is_array($item) && is_string($item['type'] ?? null) && is_string($item['id'] ?? null)) {
                try {
                    $out[] = new self($item['type'], $item['id']);
                } catch (InvalidArgumentException) {
                    continue;
                }
            }
        }

        return self::unique($out);
    }

    /**
     * The stored form of a list.
     *
     * @param list<self> $subjects
     *
     * @return list<array{type: string, id: string}>
     */
    public static function listToArray(array $subjects): array
    {
        return array_map(static fn (self $s): array => $s->toArray(), $subjects);
    }
}
