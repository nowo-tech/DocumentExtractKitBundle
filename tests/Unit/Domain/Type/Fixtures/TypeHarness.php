<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type\Fixtures;

use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use Nowo\DocumentExtractKitBundle\Domain\Type\AbstractDocumentType;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;
use stdClass;

/**
 * Exposes the protected helpers of AbstractDocumentType to the tests.
 */
final class TypeHarness extends AbstractDocumentType
{
    public function name(): string
    {
        return 'harness';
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
        return [];
    }

    public function validate(array $payload, array $engineConfidence, float $defaultConfidence): ValidationReport
    {
        return new ValidationReport([], []);
    }

    public function parties(array $payload): array
    {
        return [];
    }

    public function csvTables(): array
    {
        return [];
    }

    public function csvRows(string $table, array $payload): array
    {
        return [];
    }

    public function editableFields(): array
    {
        return [];
    }

    public function hydrate(array $payload): stdClass
    {
        return new stdClass();
    }

    /**
     * @param array<array-key, mixed> $payload
     * @param array<string, float> $engine
     *
     * @return array<string, float>
     */
    public function xBase(array $payload, array $engine, float $default): array
    {
        return $this->baseConfidence($payload, $engine, $default);
    }

    /**
     * @param array<string, float> $confidence
     * @param list<string> $fields
     *
     * @return array<string, float>
     */
    public function xConfirm(array $confidence, array $fields): array
    {
        $this->confirm($confidence, $fields);

        return $confidence;
    }

    public function xTolerance(int $terms): Decimal
    {
        return $this->tolerance($terms);
    }

    /** @param array<array-key, mixed> $data */
    public function xDecimal(array $data, string $key): ?Decimal
    {
        return $this->decimal($data, $key);
    }

    /**
     * @param array<string, float> $confidence
     *
     * @return list<Issue>
     */
    public function xCheckParty(Party $party, string $role, array &$confidence): array
    {
        return $this->checkParty($party, $role, $confidence);
    }

    public function xCell(mixed $value): ?string
    {
        return $this->cell($value);
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return array<string, string|null>
     */
    public function xPartyCells(array $payload, string $role): array
    {
        return $this->partyCells($payload, $role);
    }

    /** @return list<string> */
    public function xTaxIds(string $text): array
    {
        return $this->findTaxIds($text);
    }

    public function xIban(string $text): ?string
    {
        return $this->findIban($text);
    }

    public function xAmount(string $text, string $label): ?string
    {
        return $this->findAmountAfter($text, $label);
    }

    public function xDate(string $text, ?string $label = null): ?string
    {
        return $this->findDate($text, $label);
    }

    public function xCurrency(string $text): ?string
    {
        return $this->findCurrency($text);
    }

    /**
     * @param array<array-key, mixed> $payload
     * @param list<string> $columns
     *
     * @return list<array<string, string|null>>
     */
    public function xRows(array $payload, string $key, array $columns): array
    {
        return $this->listRows($payload, $key, $columns);
    }

    /** @param array<array-key, mixed> $items */
    public function xSum(array $items, string $key): ?Decimal
    {
        return $this->sum($items, $key);
    }

    /** @param array<array-key, mixed> $payload */
    public function xCount(array $payload, string $key): int
    {
        return $this->countOf($payload, $key);
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return list<array<array-key, mixed>>
     */
    public function xItems(array $payload, string $key): array
    {
        return $this->items($payload, $key);
    }
}
