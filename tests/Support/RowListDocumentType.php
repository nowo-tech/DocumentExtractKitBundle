<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Type\AbstractDocumentType;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;
use stdClass;

use function is_array;
use function is_string;
use function trim;

/**
 * A host-like document type that opens row lists to editing with configurable lists and fields (for the edge cases of
 * the row corrections: a list without fields, a list capped at zero rows, a full list). Normalising trims strings in
 * rows; validation reports no issue and echoes the engine confidence.
 */
final class RowListDocumentType extends AbstractDocumentType
{
    /**
     * @param array<string, int> $collections
     * @param list<string> $fields
     */
    public function __construct(private readonly array $collections, private readonly array $fields)
    {
    }

    public function name(): string
    {
        return 'rows';
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function jsonSchema(): array
    {
        return [];
    }

    public function instructions(): string
    {
        return '';
    }

    public function findFields(string $text): array
    {
        return [];
    }

    public function normalise(array $fields): array
    {
        $out = [];
        foreach ($fields as $key => $value) {
            if (is_array($value)) {
                $rows = [];
                foreach ($value as $row) {
                    $clean = [];
                    foreach (is_array($row) ? $row : [] as $k => $v) {
                        $clean[(string) $k] = is_string($v) ? trim($v) : $v;
                    }
                    $rows[] = $clean;
                }
                $value = $rows;
            }
            $out[(string) $key] = $value;
        }

        return $out;
    }

    public function validate(array $payload, array $engineConfidence, float $defaultConfidence): ValidationReport
    {
        return new ValidationReport([], $engineConfidence);
    }

    public function parties(array $payload): array
    {
        return [];
    }

    public function csvTables(): array
    {
        return ['header' => []];
    }

    public function csvRows(string $table, array $payload): array
    {
        return [];
    }

    public function editableFields(): array
    {
        return $this->fields;
    }

    public function editableCollections(): array
    {
        return $this->collections;
    }

    public function hydrate(array $payload): stdClass
    {
        return new stdClass();
    }
}
