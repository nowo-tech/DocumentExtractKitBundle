<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;
use stdClass;

use function array_key_exists;
use function is_array;
use function is_scalar;
use function is_string;
use function trim;

/**
 * A small document type for application tests. Payload: `total` (required: missing or null is an error
 * `TOTAL_MISSING`), `number`, `vendor` (a party) and `lines` (list of `{amount}`). Normalising trims strings. Field
 * confidence: the engine's per field, else the default, for every top-level scalar field. Editable: `total`,
 * `number`, `vendor.name`, `lines.*.amount`. Records what it normalised and validated.
 */
final class FakeDocumentType implements DocumentTypeInterface
{
    /** @var list<array<string, mixed>> */
    public array $normalised = [];

    /** @var list<array{array<string, mixed>, array<string, float>, float}> */
    public array $validated = [];

    /**
     * @param array<string, mixed>|null $schema JSON schema instead of the default one
     */
    public function __construct(private readonly string $name = 'fake', private readonly ?array $schema = null)
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function jsonSchema(): array
    {
        return $this->schema ?? [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => ['total'],
            'properties'           => ['total' => ['type' => ['string', 'null']], 'number' => ['type' => ['string', 'null']]],
        ];
    }

    public function instructions(): string
    {
        return 'Read the total and the number.';
    }

    public function findFields(string $text): array
    {
        return ['total' => trim($text)];
    }

    public function normalise(array $fields): array
    {
        $out = [];
        foreach ($fields as $key => $value) {
            $out[(string) $key] = is_string($value) ? trim($value) : $value;
        }
        $this->normalised[] = $out;

        return $out;
    }

    public function validate(array $payload, array $engineConfidence, float $defaultConfidence): ValidationReport
    {
        $this->validated[] = [$payload, $engineConfidence, $defaultConfidence];
        $issues            = [];
        if (!array_key_exists('total', $payload) || $payload['total'] === null) {
            $issues[] = Issue::error('TOTAL_MISSING', 'total');
        }
        $confidence = [];
        foreach ($payload as $field => $value) {
            if ($value === null || is_scalar($value)) {
                $confidence[$field] = $engineConfidence[$field] ?? $defaultConfidence;
            }
        }
        foreach ($engineConfidence as $field => $value) {
            $confidence[$field] ??= $value;
        }

        return new ValidationReport($issues, $confidence);
    }

    public function parties(array $payload): array
    {
        return isset($payload['vendor']) && is_array($payload['vendor']) ? ['vendor' => Party::fromArray($payload['vendor'])] : [];
    }

    public function csvTables(): array
    {
        return ['header' => ['document_id', 'total'], 'lines' => ['document_id', 'amount']];
    }

    public function csvRows(string $table, array $payload): array
    {
        return [['total' => is_scalar($payload['total'] ?? null) ? (string) $payload['total'] : '']];
    }

    public function editableFields(): array
    {
        return ['total', 'number', 'vendor.name', 'lines.*.amount'];
    }

    public function hydrate(array $payload): stdClass
    {
        $object = new stdClass();
        foreach ($payload as $key => $value) {
            $object->{$key} = $value;
        }

        return $object;
    }
}
