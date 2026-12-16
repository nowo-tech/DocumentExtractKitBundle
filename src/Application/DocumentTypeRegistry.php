<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

use function array_keys;
use function preg_match;
use function sprintf;

/**
 * The document types (built-in and tagged), by name.
 */
final readonly class DocumentTypeRegistry
{
    /** @var array<string, DocumentTypeInterface> */
    private array $types;

    /**
     * @param iterable<DocumentTypeInterface> $types
     *
     * @throws InvalidArgumentException on an invalid or duplicate name
     */
    public function __construct(iterable $types)
    {
        $byName = [];
        foreach ($types as $type) {
            $name = $type->name();
            if (preg_match('/\A[a-z][a-z0-9_]{0,31}\z/D', $name) !== 1 || isset($byName[$name])) {
                throw new InvalidArgumentException(sprintf('Invalid or duplicate document type name "%s".', $name));
            }
            $byName[$name] = $type;
        }
        $this->types = $byName;
    }

    /**
     * The type, or null.
     */
    public function get(string $name): ?DocumentTypeInterface
    {
        return $this->types[$name] ?? null;
    }

    /**
     * Every type name.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->types);
    }
}
